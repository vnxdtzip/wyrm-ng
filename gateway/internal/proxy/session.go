package proxy

import (
	"io"
	"net"
	"sync"
	"sync/atomic"
	"time"

	"github.com/wyrm-ng/gateway/internal/tunnel"
)

// Session is one live proxied connection. The frontend hands it the client
// connection; Session pipes bytes in both directions, counts them against the
// account, and persists the result when the pipe ends.
type Session struct {
	id        string
	protocol  string
	accountID int64
	deviceID  int64
	stream    *tunnel.Stream
	mgr       *Manager
	ac        *acctCtx
	startedAt time.Time
	destHost  string
	destPort  uint16

	up, down   atomic.Int64
	reason     atomic.Value // string
	closeOnce  sync.Once
	finishOnce sync.Once
}

// ID is the session UUID (proxy_sessions.id).
func (s *Session) ID() string { return s.id }

// Stream exposes the tunnel stream (used to write a pre-read request body).
func (s *Session) Stream() *tunnel.Stream { return s.stream }

func (s *Session) bytes() (up, down int64) { return s.up.Load(), s.down.Load() }

func (s *Session) setReason(r string) {
	if s.reason.Load() == nil {
		s.reason.Store(r)
	}
}

// terminate aborts the session now, recording a reason. The pipe goroutines
// then unblock and finish() runs.
func (s *Session) terminate(reason string) {
	s.setReason(reason)
	s.closeOnce.Do(func() {
		_ = s.stream.Close()
	})
}

// Abort ends a session that never reached the pipe stage (for example when
// writing the status line to the client failed), releasing all resources.
func (s *Session) Abort(reason string) {
	s.terminate(reason)
	s.finish()
}

// Pipe moves bytes between the client and the tunnel stream until either side
// closes, then records the session. It blocks until the exchange is done.
func (s *Session) Pipe(client net.Conn) {
	defer s.finish()
	var wg sync.WaitGroup
	wg.Add(2)

	// Upload: client → destination.
	go func() {
		defer wg.Done()
		s.copy(client, s.stream, true)
		_ = s.stream.CloseWrite()
	}()
	// Download: destination → client.
	go func() {
		defer wg.Done()
		s.copy(s.stream, client, false)
		if cw, ok := client.(interface{ CloseWrite() error }); ok {
			_ = cw.CloseWrite()
		} else {
			_ = client.Close()
		}
	}()
	wg.Wait()
	s.closeOnce.Do(func() { _ = s.stream.Close() })
	_ = client.Close()
}

// copy reads from src and writes to dst, accounting the bytes as upload or
// download and enforcing the data package mid-stream.
func (s *Session) copy(src io.Reader, dst io.Writer, upload bool) {
	buf := make([]byte, 16*1024)
	for {
		n, rerr := src.Read(buf)
		if n > 0 {
			if _, werr := dst.Write(buf[:n]); werr != nil {
				s.setReason("PEER_CLOSED")
				return
			}
			if upload {
				s.up.Add(int64(n))
			} else {
				s.down.Add(int64(n))
			}
			var up, down int64
			if upload {
				up = int64(n)
			} else {
				down = int64(n)
			}
			if s.ac.account(s.deviceID, up, down, s.mgr.now()) {
				s.setReason("LIMIT_REACHED")
				go s.mgr.exhaust(s.accountID, "LIMIT_REACHED")
				return
			}
		}
		if rerr != nil {
			if rerr != io.EOF {
				s.setReason("PEER_CLOSED")
			}
			return
		}
	}
}

func (s *Session) finish() {
	s.finishOnce.Do(func() {
		reason := "CLIENT_CLOSED"
		if r, ok := s.reason.Load().(string); ok && r != "" {
			reason = r
		}
		s.mgr.endSession(s, reason)
	})
}
