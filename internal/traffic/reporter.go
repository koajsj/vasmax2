package traffic

import (
	"context"
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"time"

	"vasmax/internal/security"
)

const (
	maxPendingTrafficEvents = 10000
	maxReporterStateBytes   = 16 << 20
)

var trafficIdentityPattern = regexp.MustCompile(`^user_([1-9][0-9]{0,9})(?:-device_([0-9a-f]{32}))?(?:-credential_[0-9a-f]{16})?(?:-anytls)?$`)

type TrafficEvent struct {
	EventID           string  `json:"event_id"`
	UserID            int     `json:"user_id"`
	DeviceID          *string `json:"device_id"`
	Core              string  `json:"core"`
	Sequence          int     `json:"sequence"`
	UploadBytes       int64   `json:"upload_bytes"`
	DownloadBytes     int64   `json:"download_bytes"`
	SampleStart       int64   `json:"sample_start"`
	CollectedAt       int64   `json:"collected_at"`
	MeasurementStatus string  `json:"measurement_status"`
}

type trafficBatch struct {
	Version       int            `json:"version"`
	BatchID       string         `json:"batch_id"`
	BatchSequence int64          `json:"batch_sequence,omitempty"`
	Events        []TrafficEvent `json:"events"`
}

type counterSnapshot struct {
	Values [2]int64 `json:"values"`
	At     int64    `json:"at"`
}

type reporterState struct {
	Version      int                        `json:"version"`
	Scope        string                     `json:"scope"`
	Epochs       map[string]string          `json:"epochs,omitempty"`
	Initialized  map[string]bool            `json:"initialized"`
	Counters     map[string]counterSnapshot `json:"counters"`
	Pending      []trafficBatch             `json:"pending"`
	LastSequence int64                      `json:"last_sequence,omitempty"`
}

// Reporter persists non-resetting Stats snapshots and outgoing event IDs together.
// A retry always sends the original batch identifier and events.
type Reporter struct {
	mu    sync.Mutex
	path  string
	state reporterState
	send  func(context.Context, []byte) ([]byte, error)
}

func OpenReporter(dir, scope string, send func(context.Context, []byte) ([]byte, error)) (*Reporter, error) {
	return openReporter(dir, scope, 1, send)
}

func OpenLegacyReporter(dir, scope string, send func(context.Context, []byte) ([]byte, error)) (*Reporter, error) {
	return openReporter(dir, scope, 2, send)
}

func openReporter(dir, scope string, version int, send func(context.Context, []byte) ([]byte, error)) (*Reporter, error) {
	if scope == "" || send == nil || !filepath.IsAbs(dir) {
		return nil, errors.New("invalid traffic reporter configuration")
	}
	if err := os.MkdirAll(dir, 0700); err != nil {
		return nil, err
	}
	if err := syncDirectory(filepath.Dir(dir)); err != nil {
		return nil, err
	}
	r := &Reporter{path: filepath.Join(dir, "traffic-ledger.json"), send: send}
	state, err := readReporterState(r.path)
	if err == nil && state == nil {
		r.state = reporterState{Version: version, Scope: scope, Initialized: map[string]bool{}, Counters: map[string]counterSnapshot{}}
		return r, nil
	}
	if err != nil {
		return nil, err
	}
	if state.Version != version || state.Scope != scope {
		return nil, errors.New("traffic ledger state is invalid or belongs to another node")
	}
	r.state = *state
	return r, nil
}

// HasPendingReports checks a different report mode's outbox without opening it
// for writes. Changing modes must not strand batches already on disk.
func HasPendingReports(dir string) (bool, error) {
	state, err := readReporterState(filepath.Join(dir, "traffic-ledger.json"))
	return state != nil && len(state.Pending) != 0, err
}

func readReporterState(path string) (*reporterState, error) {
	parent, err := os.Lstat(filepath.Dir(path))
	if errors.Is(err, os.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	if !parent.IsDir() || !privateReporterFile(parent) {
		return nil, errors.New("traffic ledger directory must be private to the node service")
	}
	file, err := os.OpenFile(path, os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
	if errors.Is(err, os.ErrNotExist) {
		return nil, nil
	}
	if err != nil {
		return nil, err
	}
	defer file.Close()
	info, err := file.Stat()
	if err != nil {
		return nil, err
	}
	if !info.Mode().IsRegular() || !privateReporterFile(info) {
		return nil, errors.New("traffic ledger must be a private regular file")
	}
	data, err := io.ReadAll(io.LimitReader(file, maxReporterStateBytes+1))
	var state reporterState
	if err != nil || len(data) > maxReporterStateBytes || json.Unmarshal(data, &state) != nil ||
		state.Initialized == nil || state.Counters == nil || state.LastSequence < 0 {
		return nil, errors.New("invalid traffic ledger file")
	}
	return &state, nil
}

func privateReporterFile(info os.FileInfo) bool {
	owner, ok := info.Sys().(*syscall.Stat_t)
	return ok && int(owner.Uid) == os.Geteuid() && info.Mode().Perm()&0077 == 0
}

func randomHex(n int) (string, error) {
	b := make([]byte, n)
	if _, err := rand.Read(b); err != nil {
		return "", err
	}
	return hex.EncodeToString(b), nil
}

func (r *Reporter) persist(state reporterState) error {
	data, err := json.Marshal(state)
	if err != nil {
		return err
	}
	if len(data) > maxReporterStateBytes {
		return errors.New("traffic ledger exceeds the persistent state limit")
	}
	if err := security.AtomicWrite(r.path, data, 0600); err != nil {
		return err
	}
	if err := syncDirectory(filepath.Dir(r.path)); err != nil {
		return err
	}
	r.state = state
	return nil
}

func syncDirectory(path string) error {
	dir, err := os.Open(path)
	if err != nil {
		return err
	}
	defer dir.Close()
	return dir.Sync()
}

func (r *Reporter) copyState() (reporterState, error) {
	data, err := json.Marshal(r.state)
	if err != nil {
		return reporterState{}, err
	}
	var result reporterState
	err = json.Unmarshal(data, &result)
	return result, err
}

// Capture records a snapshot from one core. First capture establishes a baseline
// to avoid recounting bytes previously sent over the legacy protocol.
func (r *Reporter) Capture(core, epoch string, stats map[string][2]int64) ([]int, error) {
	if core != "xray" && core != "singbox" {
		return nil, errors.New("invalid traffic core")
	}
	r.mu.Lock()
	defer r.mu.Unlock()
	state, err := r.copyState()
	if err != nil {
		return nil, err
	}
	if epoch == "" {
		return nil, errors.New("missing traffic core invocation")
	}
	if state.Epochs == nil {
		state.Epochs = map[string]string{}
	}
	if previous := state.Epochs[core]; previous != "" && previous != epoch {
		for key := range state.Counters {
			if strings.HasPrefix(key, core+"/") {
				delete(state.Counters, key)
			}
		}
	}
	state.Epochs[core] = epoch
	pending := 0
	for _, batch := range state.Pending {
		pending += len(batch.Events)
	}
	now := time.Now().Unix()
	names := make([]string, 0, len(stats))
	for name := range stats {
		names = append(names, name)
	}
	sort.Strings(names)
	var events []TrafficEvent
	var activeUsers []int
	for _, name := range names {
		matches := trafficIdentityPattern.FindStringSubmatch(name)
		if matches == nil {
			continue
		}
		uid, err := strconv.Atoi(matches[1])
		if err != nil || uid < 1 {
			continue
		}
		values := stats[name]
		if values[0] < 0 || values[1] < 0 {
			return nil, errors.New("invalid negative traffic counter")
		}
		key := core + "/" + name
		previous, exists := state.Counters[key]
		state.Counters[key] = counterSnapshot{Values: values, At: now}
		if !state.Initialized[core] {
			continue
		}
		status := "measured"
		if !exists {
			previous = counterSnapshot{At: now}
			status = "counter_reset"
		}
		delta := [2]int64{}
		for i := range delta {
			if values[i] < previous.Values[i] {
				delta[i] = values[i]
				status = "counter_reset"
			} else {
				delta[i] = values[i] - previous.Values[i]
			}
		}
		if delta[0] == 0 && delta[1] == 0 {
			continue
		}
		activeUsers = append(activeUsers, uid)
		var deviceID *string
		if matches[2] != "" {
			value := matches[2]
			deviceID = &value
		}
		// The panel bounds each directional event at nine trillion bytes.
		// Split large offline intervals without changing their attribution.
		const maxEventBytes int64 = 9000000000000
		for delta[0] > 0 || delta[1] > 0 {
			if pending+len(events) >= maxPendingTrafficEvents {
				return nil, errors.New("traffic outbox full; cumulative counters remain available for retry")
			}
			id, err := randomHex(32)
			if err != nil {
				return nil, err
			}
			upload := min(delta[0], maxEventBytes)
			download := min(delta[1], maxEventBytes)
			events = append(events, TrafficEvent{EventID: id, UserID: uid, DeviceID: deviceID, Core: core,
				UploadBytes: upload, DownloadBytes: download, SampleStart: previous.At,
				CollectedAt: now, MeasurementStatus: status})
			delta[0] -= upload
			delta[1] -= download
		}
	}
	if pending+len(events) > maxPendingTrafficEvents {
		return nil, errors.New("traffic outbox full; cumulative counters remain available for retry")
	}
	state.Initialized[core] = true
	for len(events) > 0 {
		count := min(100, len(events))
		id, err := randomHex(16)
		if err != nil {
			return nil, err
		}
		batch := trafficBatch{Version: state.Version, BatchID: id, Events: append([]TrafficEvent(nil), events[:count]...)}
		if state.Version == 2 {
			if state.LastSequence == 1<<63-1 {
				return nil, errors.New("traffic batch sequence exhausted")
			}
			state.LastSequence++
			batch.BatchSequence = state.LastSequence
		}
		for i := range batch.Events {
			batch.Events[i].Sequence = i + 1
		}
		state.Pending = append(state.Pending, batch)
		events = events[count:]
	}
	if err := r.persist(state); err != nil {
		return nil, err
	}
	return activeUsers, nil
}

func (r *Reporter) Flush(ctx context.Context) error {
	r.mu.Lock()
	defer r.mu.Unlock()
	if len(r.state.Pending) == 0 {
		return nil
	}
	for len(r.state.Pending) > 0 {
		batch := r.state.Pending[0]
		body, err := json.Marshal(batch)
		if err != nil {
			return err
		}
		response, err := r.send(ctx, body)
		if err != nil {
			return err
		}
		var reply struct {
			Data struct {
				BatchID       string `json:"batch_id"`
				BatchSequence int64  `json:"batch_sequence"`
				Accepted      *int   `json:"accepted"`
				Duplicates    *int   `json:"duplicates"`
				Skipped       int    `json:"skipped"`
			} `json:"data"`
		}
		if json.Unmarshal(response, &reply) != nil || reply.Data.BatchID != batch.BatchID ||
			reply.Data.BatchSequence != batch.BatchSequence || reply.Data.Accepted == nil || reply.Data.Duplicates == nil {
			return fmt.Errorf("invalid traffic acknowledgment for batch %s", batch.BatchID)
		}
		accepted, duplicates, skipped := *reply.Data.Accepted, *reply.Data.Duplicates, reply.Data.Skipped
		count := len(batch.Events)
		if accepted < 0 || accepted > count || duplicates < 0 || duplicates > count || skipped < 0 || skipped > count ||
			accepted+duplicates+skipped != count || (batch.Version == 1 && skipped != 0) {
			return fmt.Errorf("incomplete traffic acknowledgment for batch %s", batch.BatchID)
		}
		state, err := r.copyState()
		if err != nil {
			return err
		}
		state.Pending = state.Pending[1:]
		if err := r.persist(state); err != nil {
			return err
		}
	}
	return nil
}
