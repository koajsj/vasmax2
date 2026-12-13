// SPDX-License-Identifier: MIT

package flowcore

import (
	"bufio"
	"bytes"
	"crypto/sha256"
	"encoding/hex"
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
	EndpointWrite bool   `json:"endpoint_write,omitempty"`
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
	Checksum   json.RawMessage            `json:"sha256,omitempty"`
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
	reserved      map[string]int64
	open          map[string]journalEntry
	grants        map[string]registeredGrant
	broken        bool
	grantDayFloor int64
}

// Only unsynced results from this process are eligible for in-place recovery.
type journalRecovery struct {
	settlements map[string]journalEntry
	closures    map[string]journalEntry
}

// JournalWatermark describes a quiesced WAL without exposing connection records.
type JournalWatermark struct {
	Protocol      int    `json:"flowcore_protocol"`
	JournalID     string `json:"journal_id"`
	LastSequence  int64  `json:"last_sequence"`
	Acknowledged  int64  `json:"acknowledged"`
	PolicyVersion int64  `json:"policy_version"`
	PendingBytes  int64  `json:"pending_bytes"`
	OpenFlows     int    `json:"open_flows"`
	PartialTail   bool   `json:"partial_tail"`
}

// InspectJournal reuses startup replay validation but neither repairs nor writes the WAL.
// Callers must stop the writer before inspecting or taking a backup.
func InspectJournal(path string) (JournalWatermark, error) {
	lock, err := openPrivateFile(path+".lock", syscall.O_RDONLY)
	if err == nil {
		defer lock.Close()
		if err := syscall.Flock(int(lock.Fd()), syscall.LOCK_SH|syscall.LOCK_NB); err != nil {
			return JournalWatermark{}, ErrStore
		}
	} else if !errors.Is(err, os.ErrNotExist) {
		return JournalWatermark{}, err
	}
	file, err := openPrivateFile(path, syscall.O_RDONLY)
	if err != nil {
		return JournalWatermark{}, err
	}
	defer file.Close()
	before, err := file.Stat()
	if err != nil {
		return JournalWatermark{}, err
	}
	j := newJournal(file, nil, path)
	partial, err := j.replay()
	if err != nil {
		return JournalWatermark{}, err
	}
	// Inspection cannot initialize an identity. A lost first checkpoint
	// must never look like an empty ledger eligible for backup or rollback.
	if j.id == "" {
		return JournalWatermark{}, ErrStore
	}
	after, err := os.Lstat(path)
	if err != nil || !os.SameFile(before, after) || before.Size() != after.Size() || before.ModTime() != after.ModTime() {
		return JournalWatermark{}, ErrStore
	}
	var pendingBytes int64
	for _, intent := range j.intents {
		pendingBytes += intent.Entry.Bytes
	}
	return JournalWatermark{
		Protocol:  ProtocolVersion,
		JournalID: j.id, LastSequence: j.next - 1, Acknowledged: j.acked, PolicyVersion: j.version,
		PendingBytes: pendingBytes, OpenFlows: len(j.open), PartialTail: partial,
	}, nil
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
	// Only first initialization may create a WAL. A retained lock with no
	// ledger cannot establish the policy version or the accounting watermark.
	lock, err := openPrivateFile(path+".lock", syscall.O_CREAT|syscall.O_EXCL|syscall.O_RDWR)
	first := err == nil
	if errors.Is(err, os.ErrExist) {
		lock, err = openPrivateFile(path+".lock", syscall.O_RDWR)
	}
	if err != nil {
		return nil, err
	}
	if err = syscall.Flock(int(lock.Fd()), syscall.LOCK_EX|syscall.LOCK_NB); err != nil {
		lock.Close()
		return nil, err
	}
	// A missing lock does not make a pre-existing empty WAL a fresh store.
	// Only initialize when this process actually created both files.
	file, err := openPrivateFile(path, syscall.O_RDWR)
	created := first && errors.Is(err, os.ErrNotExist)
	if created {
		file, err = openPrivateFile(path, syscall.O_CREAT|syscall.O_EXCL|syscall.O_RDWR)
	}
	if err != nil {
		lock.Close()
		return nil, err
	}
	if !created {
		if info, err := file.Stat(); err != nil || info.Size() == 0 {
			file.Close()
			lock.Close()
			return nil, ErrStore
		}
	}
	j := newJournal(file, lock, path)
	if err := j.recover(nil, journalRecovery{}); err != nil {
		j.close()
		return nil, err
	}
	return j, nil
}

func newJournal(file, lock *os.File, path string) *journal {
	return &journal{
		file: file, lock: lock, path: path, next: 1,
		intents: make(map[string]intentRecord), spent: make(map[string]int64), open: make(map[string]journalEntry),
		grants: make(map[string]registeredGrant), reserved: make(map[string]int64),
	}
}

func (j *journal) close() {
	_ = j.file.Close()
	_ = j.lock.Close()
}

func (j *journal) replay() (partial bool, err error) {
	info, err := j.file.Stat()
	if err != nil || info.Size() > maxWAL {
		return false, ErrStore
	}
	r := bufio.NewReader(io.LimitReader(j.file, maxWAL+1))
	for {
		line, err := r.ReadBytes('\n')
		if j.size+int64(len(line)) > maxWAL {
			return false, ErrStore
		}
		if errors.Is(err, io.EOF) {
			return len(line) != 0, nil
		}
		if err != nil {
			return false, ErrStore
		}
		rec, err := decodeRecord(line)
		if err != nil || j.apply(rec) != nil {
			return false, ErrStore
		}
		j.size += int64(len(line))
	}
}

// reopen replays under the existing exclusive lock after all writers have
// stopped. A failed write or sync may already have reached the file.
func (j *journal) reopen(results journalRecovery) (*journal, error) {
	file, err := openPrivateFile(j.path, syscall.O_RDWR)
	if err != nil {
		return nil, err
	}
	replayed := newJournal(file, j.lock, j.path)
	if err := replayed.recover(j, results); err != nil {
		_ = replayed.file.Close()
		return nil, err
	}
	_ = j.file.Close()
	return replayed, nil
}

func (j *journal) recover(previous *journal, results journalRecovery) error {
	partial, err := j.replay()
	if err != nil {
		return err
	}
	if previous != nil && (j.id != previous.id || j.next < previous.next ||
		j.acked < previous.acked || j.version < previous.version) {
		return ErrStore
	}
	// A damaged first checkpoint must not be truncated into a new identity.
	if partial && j.size == 0 {
		return ErrStore
	}
	// All successfully synced records have a newline. An incomplete last line
	// cannot authorize a transfer or advertise an event.
	if partial {
		if err := j.file.Truncate(j.size); err != nil {
			return ErrStore
		}
	}
	if partial || previous != nil {
		if err := j.file.Sync(); err != nil {
			return ErrStore
		}
	}
	if previous != nil {
		dir, err := os.Open(filepath.Dir(j.path))
		if err != nil {
			return ErrStore
		}
		if err := errors.Join(dir.Sync(), dir.Close()); err != nil {
			return ErrStore
		}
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
		entry, known := results.settlements[id]
		if !known {
			entry = intent.Entry
		}
		if err := j.commit(id, entry); err != nil {
			return err
		}
	}
	for id, entry := range j.open {
		if closed, ok := results.closures[id]; ok {
			entry = closed
		} else {
			entry.Kind = "lost"
			entry.RecordedAt = max(entry.RecordedAt, time.Now().Unix())
		}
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

// Store the checksum as an optional last field. Older binaries ignore it, and
// newer binaries can still replay journals from before it was introduced.
const checksumPrefix = `,"sha256":"`
const checksumSuffix = "\"}\n"

func encodeRecord(rec record) ([]byte, error) {
	data, err := json.Marshal(rec)
	if err != nil {
		return nil, err
	}
	data = data[:len(data)-1]
	digest := sha256.Sum256(data)
	data = append(data, checksumPrefix...)
	data = hex.AppendEncode(data, digest[:])
	return append(data, checksumSuffix...), nil
}

func decodeRecord(line []byte) (record, error) {
	var rec record
	if err := json.Unmarshal(line, &rec); err != nil {
		return record{}, err
	}
	if rec.Checksum != nil {
		end := len(line) - len(checksumPrefix) - sha256.Size*2 - len(checksumSuffix)
		if end < 0 || !bytes.HasPrefix(line[end:], []byte(checksumPrefix)) ||
			!bytes.HasSuffix(line, []byte(checksumSuffix)) || len(rec.Checksum) != sha256.Size*2+2 {
			return record{}, ErrStore
		}
		digest := sha256.Sum256(line[:end])
		var checksum [sha256.Size * 2]byte
		hex.Encode(checksum[:], digest[:])
		if !bytes.Equal(rec.Checksum[1:len(rec.Checksum)-1], checksum[:]) {
			return record{}, ErrStore
		}
	}
	return rec, nil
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
	data, err := encodeRecord(record{Checkpoint: &view})
	if err == nil && len(data) > maxWAL {
		err = ErrStore
	}
	if err == nil {
		_, err = temp.Write(data)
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
	j.file, j.size = temp, int64(len(data))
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
	data, err := encodeRecord(rec)
	if err == nil && j.size+int64(len(data)) > maxWAL {
		err = ErrStore
	}
	if err == nil {
		_, err = j.file.Write(data)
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
	j.size += int64(len(data))
	return nil
}

func (j *journal) apply(rec record) error {
	switch {
	case rec.Checkpoint != nil:
		c := rec.Checkpoint
		if j.id != "" || !connectionIDPattern.MatchString(c.ID) || c.Acked < 0 || c.Next <= c.Acked || c.Version < 0 ||
			c.Spent == nil || c.Pending == nil || c.Open == nil || c.GrantDayFloor < 0 ||
			len(c.Open) > maxFlows || len(c.Pending) > maxInFlight || len(c.Grants) > maxGrants || len(c.Spent) > maxGrants ||
			len(c.Entries)+len(c.Pending)+len(c.Open) > maxPending || int64(len(c.Entries)) != c.Next-c.Acked-1 {
			return ErrStore
		}
		j.id, j.next, j.acked, j.version = c.ID, c.Next, c.Acked, c.Version
		for i, entry := range c.Entries {
			if entry.Sequence != c.Acked+int64(i)+1 {
				return ErrStore
			}
		}
		for id, spent := range c.Spent {
			if !idPattern.MatchString(id) || spent < 0 {
				return ErrStore
			}
		}
		for id, intent := range c.Pending {
			if !connectionIDPattern.MatchString(id) || id != intent.ID || intent.Entry.Kind != "uncertain" ||
				intent.Entry.Bytes < 0 || intent.Entry.Bytes > maxTransfer {
				return ErrStore
			}
			grant := intent.Entry.GrantID
			if grant != "" {
				j.reserved[grant] += intent.Entry.Bytes
				if j.reserved[grant] > c.Spent[grant] || !idPattern.MatchString(grant) {
					return ErrStore
				}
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
		if !connectionIDPattern.MatchString(pending.ID) || pending.Entry.Kind != "uncertain" ||
			pending.Entry.Bytes < 0 || pending.Entry.Bytes > maxTransfer || len(j.intents) >= maxInFlight ||
			(pending.Entry.GrantID != "" && !idPattern.MatchString(pending.Entry.GrantID)) {
			return ErrStore
		}
		if _, exists := j.intents[pending.ID]; exists {
			return ErrStore
		}
		j.intents[pending.ID] = pending
		if pending.Entry.GrantID != "" {
			j.reserved[pending.Entry.GrantID] += pending.Entry.Bytes
			j.spent[pending.Entry.GrantID] += pending.Entry.Bytes
		}
	case rec.Entry != nil:
		entry := *rec.Entry
		if entry.Sequence != j.next {
			return ErrStore
		}
		if rec.SettleID != "" {
			intent, exists := j.intents[rec.SettleID]
			expected := intent.Entry
			expected.Sequence, expected.Kind, expected.Bytes = entry.Sequence, entry.Kind, entry.Bytes
			if !exists || entry != expected || entry.Bytes < 0 || entry.Bytes > intent.Entry.Bytes ||
				(entry.Kind != "transfer" && (entry.Kind != "uncertain" || entry.Bytes != intent.Entry.Bytes)) {
				return ErrStore
			}
			if entry.GrantID != "" {
				j.spent[entry.GrantID] -= intent.Entry.Bytes - entry.Bytes
				j.reserved[entry.GrantID] -= intent.Entry.Bytes
				if j.reserved[entry.GrantID] == 0 {
					delete(j.reserved, entry.GrantID)
				}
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
