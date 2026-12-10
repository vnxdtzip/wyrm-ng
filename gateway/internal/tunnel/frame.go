// Package tunnel implements the gateway side of the agent tunnel
// (docs/TUNNEL.md): ESP32 agents dial in, authenticate with their device
// credential and carry many proxied TCP streams over that one connection.
package tunnel

import (
	"encoding/binary"
	"errors"
	"fmt"
	"io"
)

// Frame types. The wire format is documented in docs/TUNNEL.md.
const (
	FrameAuth     byte = 0x01 // agent → gateway, stream 0, JSON credentials
	FrameAuthOK   byte = 0x02 // gateway → agent, stream 0, JSON settings
	FrameAuthFail byte = 0x03 // gateway → agent, stream 0, reason text; then close
	FrameOpen     byte = 0x10 // gateway → agent: connect to IPv4 + port
	FrameOpenOK   byte = 0x11 // agent → gateway
	FrameOpenFail byte = 0x12 // agent → gateway, 1-byte reason
	FrameData     byte = 0x20 // both ways, counts against the receiver's window
	FrameWindow   byte = 0x21 // both ways, uint32 credit increment
	FrameFin      byte = 0x30 // both ways: sender will send no more data (half-close)
	FrameRst      byte = 0x31 // both ways: abort the stream
	FramePing     byte = 0x40 // both ways, stream 0, opaque payload echoed in PONG
	FramePong     byte = 0x41
)

// OPEN_FAIL reasons.
const (
	OpenFailRefused   byte = 1 // connection refused / reset by the destination
	OpenFailTimeout   byte = 2 // destination did not answer
	OpenFailForbidden byte = 3 // private, local or otherwise forbidden destination
	OpenFailCapacity  byte = 4 // agent has no free stream slot or memory
	OpenFailError     byte = 5 // anything else
)

const (
	HeaderSize = 7    // type(1) + stream(4) + length(2)
	MaxPayload = 4096 // largest payload a frame may carry
)

var ErrFrameTooLarge = errors.New("tunnel: frame payload too large")

type Frame struct {
	Type    byte
	Stream  uint32
	Payload []byte
}

// ReadFrame reads one frame. The payload is freshly allocated.
func ReadFrame(r io.Reader) (Frame, error) {
	var hdr [HeaderSize]byte
	if _, err := io.ReadFull(r, hdr[:]); err != nil {
		return Frame{}, err
	}
	n := int(binary.BigEndian.Uint16(hdr[5:7]))
	if n > MaxPayload {
		return Frame{}, fmt.Errorf("%w: %d bytes", ErrFrameTooLarge, n)
	}
	f := Frame{Type: hdr[0], Stream: binary.BigEndian.Uint32(hdr[1:5])}
	if n > 0 {
		f.Payload = make([]byte, n)
		if _, err := io.ReadFull(r, f.Payload); err != nil {
			return Frame{}, err
		}
	}
	return f, nil
}

// AppendFrame encodes f after dst.
func AppendFrame(dst []byte, f Frame) ([]byte, error) {
	if len(f.Payload) > MaxPayload {
		return dst, ErrFrameTooLarge
	}
	dst = append(dst, f.Type, 0, 0, 0, 0, 0, 0)
	binary.BigEndian.PutUint32(dst[len(dst)-6:], f.Stream)
	binary.BigEndian.PutUint16(dst[len(dst)-2:], uint16(len(f.Payload)))
	return append(dst, f.Payload...), nil
}

func uint32Payload(v uint32) []byte {
	var b [4]byte
	binary.BigEndian.PutUint32(b[:], v)
	return b[:]
}
