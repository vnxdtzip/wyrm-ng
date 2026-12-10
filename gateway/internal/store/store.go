// Package store is the gateway's read/write access to the shared database.
// The backend owns the schema; the gateway only reads proxy accounts and
// devices and writes sessions and usage (docs/PROXY-ACCOUNTS.md §6).
//
// The same code runs on PostgreSQL in production and on SQLite in tests, so
// queries use "?" placeholders (rebound to $N for PostgreSQL) and never rely
// on database-specific SQL such as date_trunc or now(); timestamps are passed
// from Go.
package store

import (
	"context"
	"database/sql"
	"fmt"
	"strconv"
	"strings"
	"time"

	_ "github.com/jackc/pgx/v5/stdlib"
	_ "modernc.org/sqlite"
)

// Dialect is the SQL flavour of the open database.
type Dialect int

const (
	SQLite Dialect = iota
	Postgres
)

// Store wraps a database handle and remembers its dialect.
type Store struct {
	db      *sql.DB
	dialect Dialect
}

// Open connects using a driver URL. Supported:
//
//	sqlite:/path/to/file.sqlite   (or sqlite::memory:)
//	postgres://user:pass@host/db  (also postgresql://)
func Open(ctx context.Context, url string) (*Store, error) {
	switch {
	case strings.HasPrefix(url, "sqlite:"):
		dsn := strings.TrimPrefix(url, "sqlite:")
		db, err := sql.Open("sqlite", dsn)
		if err != nil {
			return nil, err
		}
		db.SetMaxOpenConns(1) // SQLite: one writer; avoids "database is locked"
		if err := ping(ctx, db); err != nil {
			return nil, err
		}
		// WAL lets the gateway write sessions while the backend writes
		// heartbeats without "database is locked"; busy_timeout covers the rest.
		for _, pragma := range []string{"PRAGMA busy_timeout=5000", "PRAGMA journal_mode=WAL"} {
			if _, err := db.ExecContext(ctx, pragma); err != nil {
				return nil, err
			}
		}
		return &Store{db: db, dialect: SQLite}, nil
	case strings.HasPrefix(url, "postgres://"), strings.HasPrefix(url, "postgresql://"):
		db, err := sql.Open("pgx", url)
		if err != nil {
			return nil, err
		}
		db.SetMaxOpenConns(10)
		db.SetMaxIdleConns(4)
		db.SetConnMaxLifetime(time.Hour)
		if err := ping(ctx, db); err != nil {
			return nil, err
		}
		return &Store{db: db, dialect: Postgres}, nil
	default:
		return nil, fmt.Errorf("store: unsupported database url %q", url)
	}
}

// NewFromDB wraps an existing handle (used by tests).
func NewFromDB(db *sql.DB, d Dialect) *Store { return &Store{db: db, dialect: d} }

func ping(ctx context.Context, db *sql.DB) error {
	c, cancel := context.WithTimeout(ctx, 5*time.Second)
	defer cancel()
	return db.PingContext(c)
}

func (s *Store) Close() error { return s.db.Close() }

// DB returns the underlying handle. It is meant for tests and one-off tooling
// that need direct SQL; normal callers use the typed methods.
func DB(s *Store) *sql.DB { return s.db }

// rebind turns "?" placeholders into "$1, $2, …" for PostgreSQL and leaves
// them alone for SQLite. "?" never appears inside the query text otherwise.
func (s *Store) rebind(query string) string {
	if s.dialect != Postgres {
		return query
	}
	var b strings.Builder
	b.Grow(len(query) + 8)
	n := 0
	for i := 0; i < len(query); i++ {
		if query[i] == '?' {
			n++
			b.WriteByte('$')
			b.WriteString(strconv.Itoa(n))
		} else {
			b.WriteByte(query[i])
		}
	}
	return b.String()
}

func (s *Store) exec(ctx context.Context, query string, args ...any) (sql.Result, error) {
	return s.db.ExecContext(ctx, s.rebind(query), args...)
}

func (s *Store) query(ctx context.Context, query string, args ...any) (*sql.Rows, error) {
	return s.db.QueryContext(ctx, s.rebind(query), args...)
}

func (s *Store) queryRow(ctx context.Context, query string, args ...any) *sql.Row {
	return s.db.QueryRowContext(ctx, s.rebind(query), args...)
}
