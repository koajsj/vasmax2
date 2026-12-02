// SPDX-License-Identifier: MIT

package flowcore

import (
	"bufio"
	"encoding/json"
	"errors"
	"io"
	"os"
	"path/filepath"
	"syscall"
	"time"
)

const (
	compactAt = 64 << 20
	maxWAL    = 128 << 20
	maxGrants = 250000
)

type journalEntry struct {
	Sequence      int64  `json:"sequence"`
	Kind          string `json:"kind"`
	RecordedAt    int64  `json:"recorded_at"`
	ConnectionID  string `json:"connection_id"`
	UserID        int64  `json:"user_id"`
	DeviceID      string `json:"device_id,omitempty"`
	Network       string `json:"network"`
	Domain        string `json:"domain,omitempty"`
	DestinationIP string `json:"destination_ip,omitempty"`
	Direction     string `json:"direction,omitempty"`
	Bytes         int64  `json:"bytes"`
	GrantID       string `json:"grant_id,omitempty"`
}

type intentRecord struct {
	ID    string       `json:"id"`
	Entry journalEntry `json:"entry"`
}

type registeredGrant struct {
	UserID int64 `json:"user_id"`
	Day    int64 `json:"day"`
	Sealed bool  `json:"sealed,omitempty"`
}

type checkpoint struct {
	GrantDayFloor int64                      `json:"grant_day_floor,omitempty"`
	ID            string                     `json:"id"`
	Next          int64                      `json:"next"`
	Acked         int64                      `json:"acked"`
	Version       int64                      `json:"version"`
	Spent         map[string]int64           `json:"spent"`
	Pending       map[string]intentRecord    `json:"pending"`
	Open          map[string]journalEntry    `json:"open"`
	Grants        map[string]registeredGrant `json:"grants,omitempty"`
	Entries       []journalEntry             `json:"entries"`
}

type record struct {
	Checkpoint *checkpoint                `json:"checkpoint,omitempty"`
	Intent     *intentRecord              `json:"intent,omitempty"`
	SettleID   string                     `json:"settle_id,omitempty"`
	Entry      *journalEntry              `json:"entry,omitempty"`
	Ack        *int64                     `json:"ack,omitempty"`
	Version    *int64                     `json:"version,omitempty"`
	Grants     map[string]registeredGrant `json:"grants,omitempty"`
}

type journal struct {
	file          *os.File
	lock          *os.File
	path          string
	size          int64
	id            string
	next          int64
	acked         int64
	version       int64
	entries       []journalEntry
	intents       map[string]intentRecord
	spent         map[string]int64
	open          map[string]journalEntry
	grants        map[string]registeredGrant
	broken        bool
	grantDayFloor int64
}

func openPrivateFile(path string, flags int) (*os.File, error) {
	fd, err := syscall.Open(path, flags|syscall.O_NOFOLLOW|syscall.O_CLOEXEC|syscall.O_NONBLOCK, 0600)
	if err != nil {
		return nil, err
	}
	f := os.NewFile(uintptr(fd), path)
	info, err := f.Stat()
	if err != nil || !info.Mode().IsRegular() || info.Mode().Perm() != 0600 || !ownedByService(info) {
		f.Close()
		return nil, ErrStore
	}
	return f, nil
}

func ownedByService(info os.FileInfo) bool {
	stat, ok := info.Sys().(*syscall.Stat_t)
	return ok && int(stat.Uid) == os.Geteuid()
}

func openJournal(path string) (*journal, error) {
	lock, err := openPrivateFile(path+".lock", syscall.O_CREAT|syscall.O_RDWR)
	if err != nil {
		return nil, err
	}
	if err = syscall.Flock(int(lock.Fd()), syscall.LOCK_EX|syscall.LOCK_NB); err != nil {
		lock.Close()
		return nil, err
	}
	file, err := openPrivateFile(path, syscall.O_CREAT|syscall.O_RDWR)
	if err != nil {
		lock.Close()
		return nil, err
	}
	j := &journal{
		file: file, lock: lock, path: path, next: 1,
		intents: make(map[string]intentRecord), spent: make(map[string]int64), open: make(map[string]journalEntry),
		grants: make(map[string]registeredGrant),
	}
	if err := j.recover(); err != nil {
		j.close()
		return nil, err
	}
	return j, nil
}

func (j *journal) close() {
	_ = j.file.Close()
	_ = j.lock.Close()
}

func (j *journal) recover() error {
	info, err := j.file.Stat()
	if err != nil || info.Size() > maxWAL {
		return ErrStore
	}
	r := bufio.NewReader(j.file)
	for {
		line, err := r.ReadBytes('\n')
		if errors.Is(err, io.EOF) {
			// All successfully synced records have a newline. An incomplete
			// last line cannot authorize a transfer or advertise an event.
			if len(line) != 0 && j.file.Truncate(j.size) != nil {
				return ErrStore
			}
			break
		}
		if err != nil {
			return ErrStore
		}
		var rec record
		if json.Unmarshal(line, &rec) != nil || j.apply(rec) != nil {
			return ErrStore
		}
		j.size += int64(len(line))
	}
	if _, err := j.file.Seek(j.size, io.SeekStart); err != nil {
		return err
	}
	if j.id == "" {
		j.id = randomID()
		if err := j.compact(); err != nil {
			return err
		}
	}
	for id, intent := range j.intents {
		if err := j.commit(id, intent.Entry); err != nil {
			return err
		}
	}
	for _, entry := range j.open {
		entry.Kind = "lost"
		entry.RecordedAt = time.Now().Unix()
		if err := j.event(entry); err != nil {
			return err
		}
	}
	return nil
}

func (j *journal) view() checkpoint {
	return checkpoint{
		ID: j.id, Next: j.next, Acked: j.acked, Version: j.version, GrantDayFloor: j.grantDayFloor,
		Spent: j.spent, Pending: j.intents, Open: j.open, Entries: j.entries, Grants: j.grants,
	}
}

func (j *journal) compact() error {
	dir := filepath.Dir(j.path)
	temp, err := os.CreateTemp(dir, ".flow-wal-")
	if err != nil {
		j.broken = true
		return ErrStore
	}
	defer os.Remove(temp.Name())
	view := j.view()
	data, err := json.Marshal(record{Checkpoint: &view})
	if err == nil && len(data)+1 > maxWAL {
		err = ErrStore
	}
	if err == nil {
		_, err = temp.Write(append(data, '\n'))
	}
	if err == nil {
		err = temp.Sync()
	}
	if err == nil {
		err = os.Rename(temp.Name(), j.path)
	}
	if err == nil {
		var directory *os.File
		directory, err = os.Open(dir)
		if err == nil {
			err = directory.Sync()
			_ = directory.Close()
		}
	}
	if err != nil {
		_ = temp.Close()
		j.broken = true
		return ErrStore
	}
	_ = j.file.Close()
	j.file, j.size = temp, int64(len(data)+1)
	return nil
}

func (j *journal) write(rec record) error {
	if j.broken {
		return ErrStore
	}
	if j.size >= compactAt {
		if err := j.compact(); err != nil {
			return err
		}
	}
	data, err := json.Marshal(rec)
	if err == nil && j.size+int64(len(data)+1) > maxWAL {
		err = ErrStore
	}
	if err == nil {
		_, err = j.file.Write(append(data, '\n'))
	}
	if err == nil {
		err = j.file.Sync()
	}
	if err == nil {
		err = j.apply(rec)
	}
	if err != nil {
		j.broken = true
		return ErrStore
	}
	j.size += int64(len(data) + 1)
	return nil
}

func (j *journal) apply(rec record) error {
	switch {
	case rec.Checkpoint != nil:
		c := rec.Checkpoint
		if j.id != "" || c.ID == "" || c.Next <= c.Acked || c.Spent == nil || c.Pending == nil || c.Open == nil ||
			c.GrantDayFloor < 0 || len(c.Pending) > maxInFlight || len(c.Grants) > maxGrants {
			return ErrStore
		}
		j.id, j.next, j.acked, j.version = c.ID, c.Next, c.Acked, c.Version
		for id, intent := range c.Pending {
			if !connectionIDPattern.MatchString(id) || id != intent.ID || intent.Entry.Bytes < 0 || intent.Entry.Bytes > maxTransfer {
				return ErrStore
			}
		}
		j.grantDayFloor = c.GrantDayFloor
		j.spent, j.intents, j.open, j.entries = c.Spent, c.Pending, c.Open, c.Entries
		if c.Grants != nil {
			j.grants = c.Grants
		}
	case j.id == "":
		return ErrStore
	case rec.Intent != nil:
		pending := *rec.Intent
		if !connectionIDPattern.MatchString(pending.ID) || pending.Entry.Bytes < 0 || pending.Entry.Bytes > maxTransfer || len(j.intents) >= maxInFlight {
			return ErrStore
		}
		if _, exists := j.intents[pending.ID]; exists {
			return ErrStore
		}
		j.intents[pending.ID] = pending
		if pending.Entry.GrantID != "" {
			j.spent[pending.Entry.GrantID] += pending.Entry.Bytes
		}
	case rec.Entry != nil:
		entry := *rec.Entry
		if entry.Sequence != j.next {
			return ErrStore
		}
		if rec.SettleID != "" {
			intent, exists := j.intents[rec.SettleID]
			if !exists || entry.GrantID != intent.Entry.GrantID || entry.Bytes < 0 || entry.Bytes > intent.Entry.Bytes {
				return ErrStore
			}
			if entry.GrantID != "" {
				j.spent[entry.GrantID] -= intent.Entry.Bytes - entry.Bytes
			}
			delete(j.intents, rec.SettleID)
		} else {
			switch entry.Kind {
			case "opened":
				j.open[entry.ConnectionID] = entry
			case "closed", "lost":
				delete(j.open, entry.ConnectionID)
			case "grant_sealed":
				grant, exists := j.grants[entry.GrantID]
				if !exists || grant.Sealed || grant.UserID != entry.UserID || entry.RecordedAt/86400 <= grant.Day {
					return ErrStore
				}
				if grant.Day < j.grantDayFloor {
					delete(j.grants, entry.GrantID)
				} else {
					grant.Sealed = true
					j.grants[entry.GrantID] = grant
				}
				delete(j.spent, entry.GrantID)
			default:
				return ErrStore
			}
		}
		j.entries = append(j.entries, entry)
		j.next++
	case rec.Ack != nil:
		if *rec.Ack < j.acked || *rec.Ack >= j.next {
			return ErrStore
		}
		j.acked = *rec.Ack
		n := 0
		for n < len(j.entries) && j.entries[n].Sequence <= j.acked {
			n++
		}
		clear(j.entries[:n])
		j.entries = j.entries[n:]
	case rec.Version != nil:
		if *rec.Version <= j.version {
			return ErrStore
		}
		j.version = *rec.Version
		for id, grant := range rec.Grants {
			if _, exists := j.grants[id]; exists || grant.Day < j.grantDayFloor {
				return ErrStore
			}
			j.grants[id] = grant
		}
	default:
		return ErrStore
	}
	return nil
}

func (j *journal) event(entry journalEntry) error {
	entry.Sequence = j.next
	return j.write(record{Entry: &entry})
}

func (j *journal) reserve(entry journalEntry) (intentRecord, error) {
	if entry.GrantID != "" {
		if _, exists := j.spent[entry.GrantID]; !exists && len(j.spent) >= maxGrants {
			return intentRecord{}, ErrStore
		}
	}
	pending := intentRecord{ID: randomID(), Entry: entry}
	return pending, j.write(record{Intent: &pending})
}

func (j *journal) commit(intentID string, entry journalEntry) error {
	entry.Sequence = j.next
	return j.write(record{SettleID: intentID, Entry: &entry})
}

func (j *journal) sealPastGrants(now time.Time, limit int) {
	if j.broken {
		return
	}
	day := now.Unix() / 86400
	// Advance the persisted floor before discarding a sealed grant. Even
	// a clock rollback cannot reopen a grant from an earlier UTC day.
	if day > j.grantDayFloor {
		j.grantDayFloor = day
		for id, grant := range j.grants {
			if grant.Sealed && grant.Day < day {
				delete(j.grants, id)
			}
		}
		// Store the floor in the checkpoint, using a format that older
		// readers can replay without dropping any unacknowledged events.
		if err := j.compact(); err != nil {
			return
		}
	}
	if limit <= 0 {
		return
	}
	busy := make(map[string]bool, len(j.intents))
	for _, intent := range j.intents {
		busy[intent.Entry.GrantID] = true
	}
	for id, grant := range j.grants {
		if grant.Sealed || grant.Day >= day || busy[id] {
			continue
		}
		entry := journalEntry{
			Kind: "grant_sealed", RecordedAt: now.Unix(), GrantID: id, UserID: grant.UserID,
			ConnectionID: "00000000-0000-0000-0000-000000000000", Network: "tcp",
		}
		if j.event(entry) != nil {
			return
		}
		limit--
		if limit == 0 {
			return
		}
	}
}
