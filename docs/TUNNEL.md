# Agent ↔ gateway tunnel (Phase 5)

This document describes the protocol between the ESP32 firmware (the **agent**) and the
**gateway** in Go. It is the contract that both ends implement.

## 1. Connection

The tunnel is opened **by the ESP32**: an **outbound TLS** connection to
`gateway:7443`. This way the resident's router does not need any open
port. The agent reconnects on its own when the connection drops, with an increasing wait
between attempts.

The same connection carries **several streams** (one client connection = one stream),
multiplexed with the frames below.

## 2. Frame

```text
+--------+-----------+-----------+-------------------+
| type   | stream_id | length    | payload           |
| 1 byte | 4 bytes   | 2 bytes   | 0..4096 bytes     |
+--------+-----------+-----------+-------------------+
```

- Integers in **big-endian**.
- `length` is the size of the `payload` (0 to 4096).
- `stream_id` 0 is reserved for the control channel (AUTH, PING/PONG).
- Data streams use ids ≥ 1, assigned by the gateway (always the side that
  opens).

### Types

| type | name      | direction          | payload |
|------|-----------|--------------------|---------|
| 0x01 | AUTH      | agent → gateway    | credentials JSON |
| 0x02 | AUTH_OK   | gateway → agent    | parameters JSON |
| 0x03 | AUTH_FAIL | gateway → agent    | reason (text); connection closed afterward |
| 0x10 | OPEN      | gateway → agent    | family(1) + IPv4(4) + port(2) — already validated |
| 0x11 | OPEN_OK   | agent → gateway    | empty |
| 0x12 | OPEN_FAIL | agent → gateway    | reason(1) |
| 0x20 | DATA      | both               | bytes (≤ 4096) |
| 0x21 | WINDOW    | both               | credits(4): how many more bytes the sender may send |
| 0x30 | FIN       | both               | empty — half-close (no more data to send) |
| 0x31 | RST       | both               | empty — aborts the stream |
| 0x40 | PING      | both               | opaque (echoed in the PONG) |
| 0x41 | PONG      | both               | echo of the PING |

`OPEN_FAIL` reasons: `1` refused, `2` timeout, `3` forbidden destination,
`4` no capacity, `5` other error.

## 3. Handshake

1. The agent connects via TLS and sends **AUTH** (stream 0):

   ```json
   { "device_uid": "ESP32-…", "device_secret": "…", "firmware_version": "…" }
   ```

2. The gateway validates `device_secret` against `devices.secret_hash`
   (SHA-256). It refuses a removed, blocked, or credential-less device,
   responding with **AUTH_FAIL** and closing. On success it responds with **AUTH_OK**:

   ```json
   { "recv_window": 32768, "max_streams": 8, "ping_interval": 20 }
   ```

   - `recv_window`: how many bytes the agent may send per stream before
     waiting for a WINDOW. It is the size of the gateway's receive buffer per stream.
   - `max_streams`: concurrent streams (comes from `devices.max_sessions`).
   - `ping_interval`: how often the gateway sends PING.

If a device already has an active tunnel and opens another, the gateway closes the old one.

## 4. Opening a stream

When a proxy client arrives, the gateway **resolves the name and validates the IP**
(always public; never the resident's network — see `PROXY-ACCOUNTS.md` §4) and sends
**OPEN** with the IPv4 and port already prepared:

```text
payload = [0x04] [a] [b] [c] [d] [port_hi] [port_lo]
```

The agent tries to connect to that IP. It checks the IP again (the firmware refuses
local addresses on its own). It responds with **OPEN_OK** or **OPEN_FAIL**.

## 5. Flow control (credit-based window)

The ESP32-S3's RAM is small, so each side may only send what the other has
room to receive:

- In AUTH_OK the gateway reports `recv_window`. The agent starts with that credit
  per stream and **cannot** have more than that much DATA pending to the gateway.
- As the gateway consumes the bytes (delivers them to the client), it sends **WINDOW**
  returning credit.
- In the other direction, the gateway starts with its own credit per stream
  (`send_window`, default 16 KiB); the agent sends **WINDOW** as it delivers the
  bytes to the destination.
- Overrunning the other side's window is a protocol violation: the stream is aborted
  with RST.

## 6. End of the stream

- **FIN**: the sender has no more data to send, but can still receive (half-
  close, like TCP's `shutdown(WR)`). When both sides send FIN, the
  stream closes cleanly.
- **RST**: aborts immediately, in both directions (error, data limit reached, client
  gone).

## 7. Keep-alive

The gateway sends **PING** every `ping_interval` seconds; the agent responds with
**PONG**. A connection with no frame at all for too long (default 75 s) is
considered dead and closed — the agent then reconnects.
