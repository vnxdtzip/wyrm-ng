package tunnel

import (
	"bytes"
	"errors"
	"io"
	"net"
	"sync"
	"time"
)

var (
	// ErrStreamReset means the agent aborted the stream (or the tunnel dropped).
	ErrStreamReset = errors.New("tunnel: stream reset")
	errProtocol    = errors.New("tunnel: protocol violation")
)

type openResult struct {
	ok     bool
	reason byte
}

// Stream is one proxied TCP connection carried over a device tunnel. It is
// an io.ReadWriteCloser with CloseWrite (half-close), safe for one reader and
// one writer goroutine at a time.
//
// Flow control: the gateway may send at most `credit` bytes the agent has not
// acknowledged with WINDOW (the agent's buffer is small), and grants the agent
// a window of its own, replenished as the proxy consumes the data.
type Stream struct {
	dev *Device
	id  uint32

	opened chan openResult

	mu         sync.Mutex
	cond       *sync.Cond
	in         bytes.Buffer // data from the agent not read yet
	credit     int          // bytes we may still send to the agent
	consumed   int          // bytes read since the last WINDOW we sent
	remoteFin  bool
	localFin   bool
	reset      bool
	closed     bool
	readDL     time.Time
	removeOnce sync.Once
}

func newStream(d *Device, id uint32, credit int) *Stream {
	s := &Stream{dev: d, id: id, opened: make(chan openResult, 1), credit: credit}
	s.cond = sync.NewCond(&s.mu)
	return s
}

func (s *Stream) ID() uint32 { return s.id }

// Read returns data sent by the destination (through the agent).
func (s *Stream) Read(p []byte) (int, error) {
	s.mu.Lock()
	for s.in.Len() == 0 && !s.remoteFin && !s.reset && !s.closed {
		if !s.readDL.IsZero() && time.Now().After(s.readDL) {
			s.mu.Unlock()
			return 0, errTimeout
		}
		s.cond.Wait()
	}
	if s.in.Len() > 0 {
		n, _ := s.in.Read(p)
		s.consumed += n
		grant := 0
		// Replenish the agent's window once a quarter of it was consumed.
		if s.consumed >= s.dev.recvWindow/4 && !s.reset && !s.closed {
			grant = s.consumed
			s.consumed = 0
		}
		s.mu.Unlock()
		if grant > 0 {
			_ = s.dev.send(Frame{Type: FrameWindow, Stream: s.id, Payload: uint32Payload(uint32(grant))})
		}
		return n, nil
	}
	defer s.mu.Unlock()
	switch {
	case s.closed:
		return 0, net.ErrClosed
	case s.reset:
		return 0, ErrStreamReset
	default:
		return 0, io.EOF
	}
}

// Write sends data to the destination (through the agent), waiting for
// window credit when the agent's buffer is full.
func (s *Stream) Write(p []byte) (int, error) {
	written := 0
	for len(p) > 0 {
		s.mu.Lock()
		for s.credit == 0 && !s.reset && !s.closed && !s.localFin {
			s.cond.Wait()
		}
		switch {
		case s.closed:
			s.mu.Unlock()
			return written, net.ErrClosed
		case s.reset:
			s.mu.Unlock()
			return written, ErrStreamReset
		case s.localFin:
			s.mu.Unlock()
			return written, errors.New("tunnel: write after CloseWrite")
		}
		n := min(len(p), s.credit, MaxPayload)
		s.credit -= n
		s.mu.Unlock()

		if err := s.dev.send(Frame{Type: FrameData, Stream: s.id, Payload: p[:n]}); err != nil {
			return written, err
		}
		written += n
		p = p[n:]
	}
	return written, nil
}

// CloseWrite tells the destination no more data will come (TCP half-close).
func (s *Stream) CloseWrite() error {
	s.mu.Lock()
	if s.localFin || s.reset || s.closed {
		s.mu.Unlock()
		return nil
	}
	s.localFin = true
	done := s.remoteFin
	s.cond.Broadcast()
	s.mu.Unlock()
	err := s.dev.send(Frame{Type: FrameFin, Stream: s.id})
	if done {
		s.remove()
	}
	return err
}

// Close releases the stream. If the exchange did not finish cleanly in both
// directions, the agent is told to abort the destination connection.
func (s *Stream) Close() error {
	s.mu.Lock()
	if s.closed {
		s.mu.Unlock()
		return nil
	}
	s.closed = true
	abort := !s.reset && !(s.localFin && s.remoteFin)
	s.cond.Broadcast()
	s.mu.Unlock()
	if abort {
		_ = s.dev.send(Frame{Type: FrameRst, Stream: s.id})
	}
	s.remove()
	return nil
}

// SetReadDeadline bounds the next Read (zero = no deadline).
func (s *Stream) SetReadDeadline(t time.Time) {
	s.mu.Lock()
	s.readDL = t
	s.mu.Unlock()
	if !t.IsZero() {
		time.AfterFunc(time.Until(t)+time.Millisecond, func() {
			s.mu.Lock()
			s.cond.Broadcast()
			s.mu.Unlock()
		})
	}
}

// --- called by the device read loop ------------------------------------------

func (s *Stream) deliverOpen(r openResult) {
	select {
	case s.opened <- r:
	default:
	}
}

func (s *Stream) pushData(p []byte) error {
	s.mu.Lock()
	defer s.mu.Unlock()
	if s.closed || s.reset {
		return nil // late data for a stream we already dropped
	}
	if s.remoteFin {
		return errProtocol
	}
	// The agent must stay within the window we granted.
	if s.in.Len()+len(p) > s.dev.recvWindow {
		return errProtocol
	}
	s.in.Write(p)
	s.cond.Broadcast()
	return nil
}

func (s *Stream) addCredit(n uint32) {
	s.mu.Lock()
	s.credit += int(n)
	s.cond.Broadcast()
	s.mu.Unlock()
}

func (s *Stream) markRemoteFin() {
	s.mu.Lock()
	s.remoteFin = true
	done := s.localFin
	s.cond.Broadcast()
	s.mu.Unlock()
	if done {
		s.remove()
	}
}

func (s *Stream) markReset() {
	s.mu.Lock()
	s.reset = true
	s.cond.Broadcast()
	s.mu.Unlock()
	s.deliverOpen(openResult{ok: false, reason: OpenFailError})
	s.remove()
}

func (s *Stream) remove() {
	s.removeOnce.Do(func() { s.dev.removeStream(s.id) })
}

type timeoutError struct{}

func (timeoutError) Error() string   { return "tunnel: read timeout" }
func (timeoutError) Timeout() bool   { return true }
func (timeoutError) Temporary() bool { return true }

var errTimeout net.Error = timeoutError{}
