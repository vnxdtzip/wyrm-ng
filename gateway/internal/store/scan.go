package store

import "fmt"

// boolish scans a boolean column whether the driver returns a real bool
// (PostgreSQL) or an integer 0/1 (SQLite), so the gateway reads the same on
// both databases.
type boolish bool

func (b *boolish) Scan(v any) error {
	switch t := v.(type) {
	case nil:
		*b = false
	case bool:
		*b = boolish(t)
	case int64:
		*b = t != 0
	case []byte:
		*b = len(t) == 1 && t[0] != '0'
	case string:
		*b = t == "1" || t == "true" || t == "t"
	default:
		return fmt.Errorf("store: cannot scan %T into bool", v)
	}
	return nil
}
