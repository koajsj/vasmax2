package traffic

import (
	"context"
	"crypto/rand"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"maps"
	"os"
	"path/filepath"
	"regexp"
	"slices"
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

type deferredSample struct {
	At         int64               `json:"at"`
	Counters   map[string][2]int64 `json:"counters"`
	ResetSplit bool                `json:"reset_split,omitempty"`
}

type reporterState struct {
	Version                   int                        `json:"version"`
	Scope                     string                     `json:"scope"`
	Epochs                    map[string]string          `json:"epochs,omitempty"`
	Initialized               map[string]bool            `json:"initialized"`
	Counters                  map[string]counterSnapshot `json:"counters"`
	Pending                   []trafficBatch             `json:"pending"`
	Deferred                  map[string]deferredSample  `json:"deferred,omitempty"`
	LastSequence              int64                      `json:"last_sequence,omitempty"`
	LegacyAckedPayload        []byte                     `json:"legacy_acked_payload,omitempty"`
	LegacyAcknowledgedThrough int64                      `json:"legacy_acknowledged_through,omitempty"`
}

// Reporter persists non-resetting Stats snapshots and outgoing event IDs together.
// A retry always sends the original batch identifier and events.
type Reporter struct {
	mu       sync.Mutex
	path     string
	state    reporterState
	unsynced *reporterState
	send     func(context.Context, []byte) ([]byte, error)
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
	return state != nil && (len(state.Pending) != 0 || len(state.Deferred) != 0), err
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
	r.unsynced = &state
	return r.syncPendingWrite()
}

func (r *Reporter) syncPendingWrite() error {
	if r.unsynced == nil {
		return nil
	}
	if err := syncDirectory(filepath.Dir(r.path)); err != nil {
		// Rename succeeded; retry syncing this exact write before creating or
		// transmitting another batch with the same sequence.
		return err
	}
	r.state = *r.unsynced
	r.unsynced = nil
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

func (r *Reporter) copyState() reporterState {
	state := r.state
	state.Epochs = maps.Clone(state.Epochs)
	state.Initialized = maps.Clone(state.Initialized)
	state.Counters = maps.Clone(state.Counters)
	state.Deferred = maps.Clone(state.Deferred)
	for core, sample := range state.Deferred {
		sample.Counters = maps.Clone(sample.Counters)
		state.Deferred[core] = sample
	}
	// Existing batches and receipt bytes are immutable. Appended batches must
	// get separate storage until the state is durable.
	state.Pending = slices.Clip(state.Pending)
	return state
}

// Capture records a snapshot from one core. First capture establishes a baseline
// to avoid recounting bytes previously sent over the legacy protocol.
func (r *Reporter) Capture(core, epoch string, stats map[string][2]int64) ([]int, error) {
	if core != "xray" && core != "singbox" {
		return nil, errors.New("invalid traffic core")
	}
	r.mu.Lock()
	defer r.mu.Unlock()
	if err := r.syncPendingWrite(); err != nil {
		return nil, err
	}
	if epoch == "" {
		return nil, errors.New("missing traffic core invocation")
	}
	if _, exists := r.state.Deferred[core]; exists {
		return nil, errors.New("上一采样仍在待发队列，新的累计值尚未采集")
	}
	if len(stats) == 0 && r.state.Initialized[core] && r.state.Epochs[core] == epoch {
		// No counter was observed, so no sampling boundary or watermark moved.
		return nil, nil
	}
	state := r.copyState()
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
	sample := deferredSample{At: time.Now().Unix(), Counters: make(map[string][2]int64)}
	for name, values := range stats {
		if !trafficIdentityPattern.MatchString(name) {
			continue
		}
		if values[0] < 0 || values[1] < 0 {
			return nil, errors.New("invalid negative traffic counter")
		}
		if !state.Initialized[core] {
			state.Counters[core+"/"+name] = counterSnapshot{Values: values, At: sample.At}
		} else {
			sample.Counters[name] = values
		}
	}
	state.Initialized[core] = true
	if len(sample.Counters) > 0 {
		if state.Deferred == nil {
			state.Deferred = make(map[string]deferredSample)
		}
		state.Deferred[core] = sample
	}
	activeUsers, err := stageDeferred(&state, core)
	if err != nil {
		return nil, err
	}
	if err := r.persist(state); err != nil {
		return nil, err
	}
	return activeUsers, nil
}

// stageDeferred fills available slots without moving a watermark past bytes
// stored in the same state transaction. Remaining bytes retain their original
// sampling endpoint across retries and core restarts.
func stageDeferred(state *reporterState, core string) ([]int, error) {
	sample, ok := state.Deferred[core]
	if !ok {
		return nil, nil
	}
	slots := maxPendingTrafficEvents
	for _, batch := range state.Pending {
		slots -= len(batch.Events)
	}
	names := make([]string, 0, len(sample.Counters))
	for name := range sample.Counters {
		names = append(names, name)
	}
	sort.Strings(names)
	var events []TrafficEvent
	var activeUsers []int
	for _, name := range names {
		key := core + "/" + name
		values := sample.Counters[name]
		previous, exists := state.Counters[key]
		if !exists {
			previous.At = sample.At
		}
		base := previous.Values
		status := "measured"
		if !exists || sample.ResetSplit {
			status = "counter_reset"
		}
		for i := range base {
			if values[i] < base[i] {
				base[i] = 0
				status = "counter_reset"
			}
		}
		delta := [2]int64{values[0] - base[0], values[1] - base[1]}
		matches := trafficIdentityPattern.FindStringSubmatch(name)
		if matches == nil {
			return nil, errors.New("invalid identity in persisted traffic sample")
		}
		uid, err := strconv.Atoi(matches[1])
		if err != nil || uid < 1 {
			return nil, errors.New("invalid user in persisted traffic sample")
		}
		var deviceID *string
		if matches[2] != "" {
			deviceID = &matches[2]
		}
		const maxEventBytes int64 = 9000000000000
		used := len(events)
		for slots > 0 && (delta[0] > 0 || delta[1] > 0) {
			id, err := randomHex(32)
			if err != nil {
				return nil, err
			}
			upload := min(delta[0], maxEventBytes)
			download := min(delta[1], maxEventBytes)
			events = append(events, TrafficEvent{EventID: id, UserID: uid, DeviceID: deviceID, Core: core,
				UploadBytes: upload, DownloadBytes: download, SampleStart: previous.At,
				CollectedAt: sample.At, MeasurementStatus: status})
			delta[0] -= upload
			delta[1] -= download
			slots--
		}
		if len(events) != used {
			activeUsers = append(activeUsers, uid)
		}
		if delta[0] != 0 || delta[1] != 0 {
			if len(events) != used {
				state.Counters[key] = counterSnapshot{Values: [2]int64{values[0] - delta[0], values[1] - delta[1]}, At: previous.At}
				sample.ResetSplit = status == "counter_reset"
			}
			break
		}
		state.Counters[key] = counterSnapshot{Values: values, At: sample.At}
		delete(sample.Counters, name)
		sample.ResetSplit = false
	}
	if len(sample.Counters) == 0 {
		delete(state.Deferred, core)
	} else {
		state.Deferred[core] = sample
	}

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
	return activeUsers, nil
}

func (r *Reporter) Flush(ctx context.Context) error {
	r.mu.Lock()
	defer r.mu.Unlock()
	if err := r.syncPendingWrite(); err != nil {
		return err
	}
	for len(r.state.Pending) > 0 || len(r.state.Deferred) > 0 {
		if len(r.state.Pending) == 0 {
			state := r.copyState()
			for _, core := range []string{"xray", "singbox"} {
				if _, err := stageDeferred(&state, core); err != nil {
					return err
				}
			}
			if err := r.persist(state); err != nil {
				return err
			}
			continue
		}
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
		state := r.state
		state.Pending = state.Pending[1:]
		if batch.Version == 2 {
			// Retain the exact authenticated receipt preimage for controlled cutover.
			state.LegacyAckedPayload = body
			for _, event := range batch.Events {
				state.LegacyAcknowledgedThrough = max(state.LegacyAcknowledgedThrough, event.CollectedAt)
			}
		}
		if err := r.persist(state); err != nil {
			return err
		}
	}
	return nil
}
