// Package control subscribes to the backend's Redis control channel and
// applies account and session changes to the running proxy manager
// (docs/PROXY-ACCOUNTS.md §5). Redis Pub/Sub does not retain messages, so on
// every (re)connect the manager's cache is dropped; the short cache TTL caps
// how long a missed message can matter.
package control

import (
	"context"
	"encoding/json"
	"log/slog"
	"time"

	"github.com/redis/go-redis/v9"
)

// Channel is the control channel name (no key prefix).
const Channel = "rg:gateway:control"

// Applier is the subset of the proxy manager the listener drives.
type Applier interface {
	InvalidateAccounts(usernames []string, terminate bool, reason string)
	TerminateSession(sessionID, reason string)
	DropAllCache()
}

type message struct {
	Type              string   `json:"type"`
	AccountID         int64    `json:"account_id"`
	Action            string   `json:"action"`
	Status            string   `json:"status"`
	Usernames         []string `json:"usernames"`
	TerminateSessions bool     `json:"terminate_sessions"`
	SessionID         string   `json:"session_id"`
	Reason            string   `json:"reason"`
}

// Listener consumes the control channel.
type Listener struct {
	rdb *redis.Client
	app Applier
	log *slog.Logger
}

func New(rdb *redis.Client, app Applier, log *slog.Logger) *Listener {
	return &Listener{rdb: rdb, app: app, log: log}
}

// Run subscribes and dispatches until ctx is cancelled. It reconnects on
// failure, dropping the cache each time it (re)subscribes.
func (l *Listener) Run(ctx context.Context) {
	for ctx.Err() == nil {
		if err := l.subscribeLoop(ctx); err != nil && ctx.Err() == nil {
			l.log.Warn("control channel dropped; reconnecting", "err", err)
			select {
			case <-ctx.Done():
			case <-time.After(time.Second):
			}
		}
	}
}

func (l *Listener) subscribeLoop(ctx context.Context) error {
	sub := l.rdb.Subscribe(ctx, Channel)
	defer sub.Close()
	if _, err := sub.Receive(ctx); err != nil { // confirm the subscription
		return err
	}
	// Fresh subscription: a missed message during the gap may have changed
	// anything, so start from a clean cache.
	l.app.DropAllCache()
	l.log.Info("control channel subscribed", "channel", Channel)

	ch := sub.Channel()
	for {
		select {
		case <-ctx.Done():
			return ctx.Err()
		case msg, ok := <-ch:
			if !ok {
				return nil
			}
			l.dispatch(msg.Payload)
		}
	}
}

func (l *Listener) dispatch(payload string) {
	var m message
	if err := json.Unmarshal([]byte(payload), &m); err != nil {
		l.log.Warn("bad control message", "err", err)
		return
	}
	switch m.Type {
	case "account.changed":
		reason := m.Action
		if reason == "" {
			reason = "ADMIN"
		}
		l.app.InvalidateAccounts(m.Usernames, m.TerminateSessions, reason)
	case "session.terminate":
		reason := m.Reason
		if reason == "" {
			reason = "ADMIN"
		}
		l.app.TerminateSession(m.SessionID, reason)
	default:
		l.log.Debug("ignoring control message", "type", m.Type)
	}
}
