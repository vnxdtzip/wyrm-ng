package tunnel

import (
	"bufio"
	"context"
	"io"
	"log/slog"
	"net"
	"net/netip"
	"testing"
	"time"
)

func testLogger() *slog.Logger {
	return slog.New(slog.NewTextHandler(io.Discard, nil))
}

func TestFrameRoundTrip(t *testing.T) {
	frames := []Frame{
		{Type: FrameAuth, Stream: 0, Payload: []byte(`{"device_uid":"x"}`)},
		{Type: FrameData, Stream: 42, Payload: []byte("hello world")},
		{Type: FrameWindow, Stream: 7, Payload: uint32Payload(4096)},
		{Type: FrameOpenFail, Stream: 9, Payload: []byte{OpenFailForbidden}},
		{Type: FramePing, Stream: 0, Payload: nil},
		{Type: FrameData, Stream: 1, Payload: make([]byte, MaxPayload)},
	}
	c1, c2 := net.Pipe()
	defer c1.Close()
	defer c2.Close()
	go func() {
		for _, f := range frames {
			buf, err := AppendFrame(nil, f)
			if err != nil {
				t.Errorf("AppendFrame: %v", err)
				return
			}
			c1.Write(buf)
		}
	}()
	r := bufio.NewReader(c2)
	for i, want := range frames {
		got, err := ReadFrame(r)
		if err != nil {
			t.Fatalf("frame %d: ReadFrame: %v", i, err)
		}
		if got.Type != want.Type || got.Stream != want.Stream || len(got.Payload) != len(want.Payload) {
			t.Fatalf("frame %d: got {type=%#x stream=%d len=%d}, want {type=%#x stream=%d len=%d}",
				i, got.Type, got.Stream, len(got.Payload), want.Type, want.Stream, len(want.Payload))
		}
	}
}

func TestAppendFrameTooLarge(t *testing.T) {
	_, err := AppendFrame(nil, Frame{Type: FrameData, Payload: make([]byte, MaxPayload+1)})
	if err == nil {
		t.Fatal("expected error for oversized payload")
	}
}

// peerConn is the agent side of a tunnel in tests: one goroutine reads frames
// into recv, one goroutine writes frames from send. PING is answered
// automatically.
type peerConn struct {
	c    net.Conn
	recv chan Frame
	send chan Frame
	done chan struct{}
}

func newPeer(c net.Conn) *peerConn {
	p := &peerConn{c: c, recv: make(chan Frame, 32), send: make(chan Frame, 32), done: make(chan struct{})}
	go func() {
		r := bufio.NewReader(c)
		for {
			f, err := ReadFrame(r)
			if err != nil {
				close(p.recv)
				return
			}
			if f.Type == FramePing {
				p.write(Frame{Type: FramePong, Payload: f.Payload})
				continue
			}
			p.recv <- f
		}
	}()
	go func() {
		for {
			select {
			case <-p.done:
				return
			case f := <-p.send:
				buf, err := AppendFrame(nil, f)
				if err != nil {
					return
				}
				if _, err := c.Write(buf); err != nil {
					return
				}
			}
		}
	}()
	return p
}

func (p *peerConn) write(f Frame) { p.send <- f }
func (p *peerConn) close()        { close(p.done); p.c.Close() }

// connectedDevice wires a Device to a loopback TCP peer (TCP, not net.Pipe, so
// the OS buffers writes and window tests measure credit, not pipe back-pressure).
func connectedDevice(t *testing.T, sendWin, recvWin, maxStreams int) (*Device, *peerConn) {
	t.Helper()
	ln, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	defer ln.Close()
	accepted := make(chan net.Conn, 1)
	go func() {
		c, err := ln.Accept()
		if err == nil {
			accepted <- c
		}
	}()
	client, err := net.Dial("tcp", ln.Addr().String())
	if err != nil {
		t.Fatal(err)
	}
	peerConnRaw := <-accepted

	d := newDevice(client, testLogger(), sendWin, recvWin, maxStreams)
	d.ID = 1
	go d.readLoop(bufio.NewReader(client), 30*time.Second)
	p := newPeer(peerConnRaw)
	t.Cleanup(func() { d.Close(); p.close() })
	return d, p
}

func TestDeviceOpenAndEcho(t *testing.T) {
	d, p := connectedDevice(t, 16*1024, 32*1024, 4)

	// Agent driver: accept OPEN, echo DATA (replenishing our send credit),
	// mirror FIN.
	go func() {
		for f := range p.recv {
			switch f.Type {
			case FrameOpen:
				p.write(Frame{Type: FrameOpenOK, Stream: f.Stream})
			case FrameData:
				p.write(Frame{Type: FrameWindow, Stream: f.Stream, Payload: uint32Payload(uint32(len(f.Payload)))})
				p.write(Frame{Type: FrameData, Stream: f.Stream, Payload: append([]byte(nil), f.Payload...)})
			case FrameFin:
				p.write(Frame{Type: FrameFin, Stream: f.Stream})
			}
		}
	}()

	ctx, cancel := context.WithTimeout(context.Background(), 3*time.Second)
	defer cancel()
	s, err := d.Open(ctx, netip.MustParseAddr("8.8.8.8"), 443)
	if err != nil {
		t.Fatalf("Open: %v", err)
	}
	if _, err := s.Write([]byte("hello")); err != nil {
		t.Fatalf("Write: %v", err)
	}
	buf := make([]byte, 5)
	if _, err := io.ReadFull(s, buf); err != nil {
		t.Fatalf("Read: %v", err)
	}
	if string(buf) != "hello" {
		t.Fatalf("echo = %q, want hello", buf)
	}
	if err := s.CloseWrite(); err != nil {
		t.Fatalf("CloseWrite: %v", err)
	}
	s.SetReadDeadline(time.Now().Add(2 * time.Second))
	if _, err := s.Read(buf); err != io.EOF {
		t.Fatalf("after remote FIN: Read err = %v, want EOF", err)
	}
	if d.ActiveStreams() != 0 {
		t.Fatalf("ActiveStreams = %d, want 0", d.ActiveStreams())
	}
}

func TestDeviceOpenFail(t *testing.T) {
	d, p := connectedDevice(t, 16*1024, 32*1024, 4)
	go func() {
		for f := range p.recv {
			if f.Type == FrameOpen {
				p.write(Frame{Type: FrameOpenFail, Stream: f.Stream, Payload: []byte{OpenFailForbidden}})
			}
		}
	}()
	ctx, cancel := context.WithTimeout(context.Background(), 3*time.Second)
	defer cancel()
	_, err := d.Open(ctx, netip.MustParseAddr("1.1.1.1"), 443)
	oe, ok := err.(*OpenError)
	if !ok {
		t.Fatalf("Open err = %v (%T), want *OpenError", err, err)
	}
	if oe.Reason != OpenFailForbidden {
		t.Fatalf("reason = %d, want %d", oe.Reason, OpenFailForbidden)
	}
}

func TestStreamWriteBlocksOnWindow(t *testing.T) {
	const sendWin = 1024
	d, p := connectedDevice(t, sendWin, 32*1024, 4)

	var openStream uint32
	gotOpen := make(chan uint32, 1)
	go func() {
		for f := range p.recv {
			switch f.Type {
			case FrameOpen:
				p.write(Frame{Type: FrameOpenOK, Stream: f.Stream})
				gotOpen <- f.Stream
				// DATA frames are read and discarded; no WINDOW is sent, so the
				// gateway's send credit is never replenished on its own.
			}
		}
	}()

	ctx, cancel := context.WithTimeout(context.Background(), 3*time.Second)
	defer cancel()
	s, err := d.Open(ctx, netip.MustParseAddr("9.9.9.9"), 443)
	if err != nil {
		t.Fatalf("Open: %v", err)
	}
	openStream = <-gotOpen

	// Exactly one window's worth goes through without replenishment.
	if _, err := s.Write(make([]byte, sendWin)); err != nil {
		t.Fatalf("first Write: %v", err)
	}
	// The next byte must block until a WINDOW frame arrives.
	done := make(chan error, 1)
	go func() {
		_, err := s.Write([]byte("x"))
		done <- err
	}()
	select {
	case <-done:
		t.Fatal("Write returned before window credit was granted")
	case <-time.After(150 * time.Millisecond):
	}
	// Grant credit; the blocked Write should now finish.
	p.write(Frame{Type: FrameWindow, Stream: openStream, Payload: uint32Payload(10)})
	select {
	case err := <-done:
		if err != nil {
			t.Fatalf("Write after WINDOW: %v", err)
		}
	case <-time.After(2 * time.Second):
		t.Fatal("Write stayed blocked after WINDOW")
	}
}
