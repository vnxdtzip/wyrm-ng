package tunnel

import (
	"bufio"
	"context"
	"encoding/binary"
	"errors"
	"fmt"
	"log/slog"
	"net"
	"net/netip"
	"sync"
	"sync/atomic"
	"time"
)

var ErrDeviceGone = errors.New("tunnel: device disconnected")

// OpenError is returned by Device.Open when the agent refuses or cannot
// reach the destination.
type OpenError struct{ Reason byte }

func (e *OpenError) Error() string {
	switch e.Reason {
	case OpenFailRefused:
		return "destination refused the connection"
	case OpenFailTimeout:
		return "destination did not answer"
	case OpenFailForbidden:
		return "destination forbidden by the agent"
	case OpenFailCapacity:
		return "agent has no free stream slot"
	default:
		return fmt.Sprintf("agent could not open the stream (reason %d)", e.Reason)
	}
}

// Device is one authenticated agent connection.
type Device struct {
	ID       int64
	UID      string
	Firmware string
	RemoteIP string

	conn       net.Conn
	log        *slog.Logger
	sendWindow int // initial credit per stream: the agent's receive buffer
	recvWindow int // window we grant the agent per stream
	maxStreams int // streams the agent accepts at once

	wmu    sync.Mutex
	wbuf   []byte
	mu     sync.Mutex
	stream map[uint32]*Stream
	nextID uint32

	closed    chan struct{}
	closeOnce sync.Once
	lastRecv  atomic.Int64 // unix nanos of the last frame received
}

func newDevice(conn net.Conn, log *slog.Logger, sendWindow, recvWindow, maxStreams int) *Device {
	d := &Device{
		conn:       conn,
		log:        log,
		sendWindow: sendWindow,
		recvWindow: recvWindow,
		maxStreams: maxStreams,
		stream:     make(map[uint32]*Stream),
		nextID:     1,
		closed:     make(chan struct{}),
	}
	d.lastRecv.Store(time.Now().UnixNano())
	if addr, ok := conn.RemoteAddr().(*net.TCPAddr); ok {
		d.RemoteIP = addr.IP.String()
	}
	return d
}

// Done is closed when the tunnel is gone.
func (d *Device) Done() <-chan struct{} { return d.closed }

// ActiveStreams is the number of open streams on this tunnel.
func (d *Device) ActiveStreams() int {
	d.mu.Lock()
	defer d.mu.Unlock()
	return len(d.stream)
}

// Open asks the agent to connect to ip:port and waits for the answer.
func (d *Device) Open(ctx context.Context, ip netip.Addr, port uint16) (*Stream, error) {
	if !ip.Is4() {
		return nil, &OpenError{Reason: OpenFailForbidden}
	}
	d.mu.Lock()
	select {
	case <-d.closed:
		d.mu.Unlock()
		return nil, ErrDeviceGone
	default:
	}
	if len(d.stream) >= d.maxStreams {
		d.mu.Unlock()
		return nil, &OpenError{Reason: OpenFailCapacity}
	}
	id := d.nextID
	d.nextID++
	if d.nextID == 0 {
		d.nextID = 1
	}
	s := newStream(d, id, d.sendWindow)
	d.stream[id] = s
	d.mu.Unlock()

	payload := make([]byte, 0, 7)
	payload = append(payload, 4) // address family: IPv4
	a4 := ip.As4()
	payload = append(payload, a4[:]...)
	payload = binary.BigEndian.AppendUint16(payload, port)
	if err := d.send(Frame{Type: FrameOpen, Stream: id, Payload: payload}); err != nil {
		s.remove()
		return nil, err
	}

	select {
	case r := <-s.opened:
		if r.ok {
			return s, nil
		}
		s.remove()
		return nil, &OpenError{Reason: r.reason}
	case <-ctx.Done():
		_ = s.Close()
		return nil, ctx.Err()
	case <-d.closed:
		s.remove()
		return nil, ErrDeviceGone
	}
}

// Close drops the tunnel; every open stream is reset.
func (d *Device) Close() {
	d.closeOnce.Do(func() {
		close(d.closed)
		_ = d.conn.Close()
		d.mu.Lock()
		streams := make([]*Stream, 0, len(d.stream))
		for _, s := range d.stream {
			streams = append(streams, s)
		}
		d.mu.Unlock()
		for _, s := range streams {
			s.markReset()
		}
	})
}

func (d *Device) send(f Frame) error {
	d.wmu.Lock()
	defer d.wmu.Unlock()
	select {
	case <-d.closed:
		return ErrDeviceGone
	default:
	}
	var err error
	d.wbuf, err = AppendFrame(d.wbuf[:0], f)
	if err != nil {
		return err
	}
	_ = d.conn.SetWriteDeadline(time.Now().Add(30 * time.Second))
	if _, err := d.conn.Write(d.wbuf); err != nil {
		go d.Close()
		return ErrDeviceGone
	}
	return nil
}

func (d *Device) removeStream(id uint32) {
	d.mu.Lock()
	delete(d.stream, id)
	d.mu.Unlock()
}

func (d *Device) lookup(id uint32) *Stream {
	d.mu.Lock()
	defer d.mu.Unlock()
	return d.stream[id]
}

// readLoop handles frames until the connection fails or stays silent for
// idleTimeout (the gateway pings well before that).
func (d *Device) readLoop(r *bufio.Reader, idleTimeout time.Duration) error {
	for {
		_ = d.conn.SetReadDeadline(time.Now().Add(idleTimeout))
		f, err := ReadFrame(r)
		if err != nil {
			return err
		}
		d.lastRecv.Store(time.Now().UnixNano())

		switch f.Type {
		case FramePing:
			_ = d.send(Frame{Type: FramePong, Payload: f.Payload})
		case FramePong:
		case FrameOpenOK, FrameOpenFail:
			if s := d.lookup(f.Stream); s != nil {
				reason := OpenFailError
				if len(f.Payload) > 0 {
					reason = f.Payload[0]
				}
				s.deliverOpen(openResult{ok: f.Type == FrameOpenOK, reason: reason})
			}
		case FrameData:
			if s := d.lookup(f.Stream); s != nil {
				if err := s.pushData(f.Payload); err != nil {
					d.log.Warn("agent overran its window; resetting stream", "stream", f.Stream)
					_ = d.send(Frame{Type: FrameRst, Stream: f.Stream})
					s.markReset()
				}
			}
		case FrameWindow:
			if s := d.lookup(f.Stream); s != nil && len(f.Payload) == 4 {
				s.addCredit(binary.BigEndian.Uint32(f.Payload))
			}
		case FrameFin:
			if s := d.lookup(f.Stream); s != nil {
				s.markRemoteFin()
			}
		case FrameRst:
			if s := d.lookup(f.Stream); s != nil {
				s.markReset()
			}
		default:
			return fmt.Errorf("tunnel: unexpected frame type 0x%02x", f.Type)
		}
	}
}

func (d *Device) pingLoop(interval time.Duration) {
	t := time.NewTicker(interval)
	defer t.Stop()
	for {
		select {
		case <-d.closed:
			return
		case now := <-t.C:
			if err := d.send(Frame{Type: FramePing, Payload: binary.BigEndian.AppendUint64(nil, uint64(now.UnixNano()))}); err != nil {
				return
			}
		}
	}
}
