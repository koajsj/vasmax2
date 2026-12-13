// SPDX-License-Identifier: MIT

package flowcore

import (
	"context"
	"crypto/sha256"
	"encoding/json"
	"errors"
	"io"
	"log"
	"math"
	"net"
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"sort"
	"strconv"
	"sync"
	"syscall"
	"time"
)

const maxAccountPolicies = 20000
const maxDevicePolicies = 80000

// ProtocolVersion is the local node-to-core control contract advertised by health.
const ProtocolVersion = 1

var connectionIDPattern = regexp.MustCompile(`^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$`)

var instance struct {
	sync.Mutex
	engine *Engine
}

type control struct {
	engine *Engine
	closer chan struct{}
	hash   [32]byte
}

func privateParent(path string) error {
	if !filepath.IsAbs(path) || filepath.Clean(path) != path {
		return errors.New("flow control paths must be clean absolute paths")
	}
	dir := filepath.Dir(path)
	info, err := os.Lstat(dir)
	if err != nil || !info.IsDir() || info.Mode().Perm() != 0700 || !ownedByService(info) {
		return errors.New("flow control directories must be owned by the core with mode 0700")
	}
	return nil
}

// FromEnvironment starts the optional managed core once per process. An
// explicitly configured but broken control plane prevents proxy core startup.
func FromEnvironment(coreType string) (*Engine, error) {
	socket, wal := os.Getenv("VASMAX_FLOW_SOCKET"), os.Getenv("VASMAX_FLOW_WAL")
	if socket == "" && wal == "" {
		return nil, nil
	}
	instance.Lock()
	defer instance.Unlock()
	if instance.engine != nil {
		e := instance.engine
		e.mu.Lock()
		defer e.mu.Unlock()
		if e.coreType != coreType || e.journal.path != wal {
			return nil, errors.New("flow control was already initialized for a different core")
		}
		return instance.engine, nil
	}
	if (coreType != "xray" && coreType != "sing-box") || socket == wal {
		return nil, errors.New("invalid flow control core configuration")
	}
	if err := privateParent(socket); err != nil {
		return nil, err
	}
	if err := privateParent(wal); err != nil {
		return nil, err
	}
	j, err := openJournal(wal)
	if err != nil {
		return nil, err
	}
	listener, err := listenControl(socket)
	if err != nil {
		j.close()
		return nil, err
	}
	e := &Engine{
		coreType: coreType, journal: j, flows: make(map[string]*Flow),
		users: make(map[int64]map[string]*Flow), devices: make(map[string]map[string]*Flow),
		inFlight: make(chan struct{}, maxInFlight),
	}
	api := &control{engine: e, closer: make(chan struct{}, 1)}
	mux := http.NewServeMux()
	mux.HandleFunc("GET /health", api.health)
	mux.HandleFunc("GET /connections", api.connections)
	mux.HandleFunc("POST /close", api.closeFlows)
	mux.HandleFunc("POST /state", api.state)
	mux.HandleFunc("GET /journal", api.journalPage)
	mux.HandleFunc("POST /journal/ack", api.acknowledge)
	server := &http.Server{
		Handler: mux, ReadHeaderTimeout: 2 * time.Second, ReadTimeout: 4 * time.Second,
		WriteTimeout: 8 * time.Second, IdleTimeout: 15 * time.Second, MaxHeaderBytes: 8 << 10,
	}
	instance.engine = e
	go e.sweep()
	go func() {
		_ = server.Serve(listener)
		e.mu.Lock()
		e.expiresAt = time.Time{}
		e.mu.Unlock()
	}()
	return e, nil
}

func listenControl(path string) (net.Listener, error) {
	info, err := os.Lstat(path)
	if err == nil {
		if info.Mode()&os.ModeSocket == 0 || !ownedByService(info) {
			return nil, errors.New("flow control socket path is already occupied")
		}
		conn, dialErr := net.DialTimeout("unix", path, time.Second)
		if conn != nil {
			conn.Close()
		}
		if !errors.Is(dialErr, syscall.ECONNREFUSED) {
			return nil, errors.New("flow control socket is already in use")
		}
		if err := os.Remove(path); err != nil {
			return nil, err
		}
	} else if !errors.Is(err, os.ErrNotExist) {
		return nil, err
	}
	listener, err := net.Listen("unix", path)
	if err != nil {
		return nil, err
	}
	if err := os.Chmod(path, 0600); err != nil {
		listener.Close()
		return nil, err
	}
	return listener, nil
}

func jsonResponse(w http.ResponseWriter, value any) {
	w.Header().Set("Content-Type", "application/json")
	w.Header().Set("Cache-Control", "no-store")
	_ = json.NewEncoder(w).Encode(value)
}

func parseBody(w http.ResponseWriter, r *http.Request, limit int64, value any) ([]byte, bool) {
	data, err := io.ReadAll(http.MaxBytesReader(w, r.Body, limit))
	if err != nil || json.Unmarshal(data, value) != nil {
		http.Error(w, "invalid request", http.StatusBadRequest)
		return nil, false
	}
	return data, true
}

func (c *control) health(w http.ResponseWriter, _ *http.Request) {
	e := c.engine
	e.mu.Lock()
	broken, id := e.journal.broken, e.journal.id
	var version int64
	if leaseLive(e.expiresAt, time.Now()) {
		version = e.journal.version
	}
	e.mu.Unlock()
	if broken {
		http.Error(w, "journal unavailable", http.StatusServiceUnavailable)
		return
	}
	jsonResponse(w, map[string]any{
		"protocol": ProtocolVersion, "core_type": e.coreType, "journal_id": id,
		"policy_version": version, "journal_bound_ack": true, "bound_lease": true,
	})
}

func (c *control) connections(w http.ResponseWriter, _ *http.Request) {
	e := c.engine
	e.mu.Lock()
	if e.journal.broken {
		e.mu.Unlock()
		http.Error(w, "connection inventory unavailable while recovering the journal", http.StatusServiceUnavailable)
		return
	}
	items := make([]connectionInfo, 0, len(e.flows))
	for _, flow := range e.flows {
		item := flow.info
		if flow.ctx.Err() != nil {
			item.ConnectionStatus = "closing"
		}
		items = append(items, item)
	}
	e.mu.Unlock()
	sort.Slice(items, func(i, j int) bool { return items[i].ID < items[j].ID })
	jsonResponse(w, map[string]any{"items": items})
}

type disconnectRequest struct {
	Scope        string `json:"scope"`
	ConnectionID string `json:"connection_id"`
	UserID       int64  `json:"user_id"`
	DeviceID     string `json:"device_id"`
}

func (c *control) closeFlows(w http.ResponseWriter, r *http.Request) {
	var request disconnectRequest
	if _, ok := parseBody(w, r, 4096, &request); !ok {
		return
	}
	valid := false
	switch request.Scope {
	case "connection":
		valid = connectionIDPattern.MatchString(request.ConnectionID) &&
			(request.DeviceID == "" || idPattern.MatchString(request.DeviceID))
	case "device":
		valid = idPattern.MatchString(request.DeviceID) && request.ConnectionID == ""
	case "account":
		valid = request.DeviceID == "" && request.ConnectionID == ""
	}
	if !valid || request.UserID <= 0 {
		http.Error(w, "invalid disconnect scope", http.StatusBadRequest)
		return
	}
	select {
	case c.closer <- struct{}{}:
		defer func() { <-c.closer }()
	default:
		http.Error(w, "another disconnect is in progress", http.StatusTooManyRequests)
		return
	}
	e := c.engine
	e.mu.Lock()
	if e.journal.broken {
		e.mu.Unlock()
		http.Error(w, "journal unavailable", http.StatusServiceUnavailable)
		return
	}
	targets := e.match(request)
	for _, flow := range targets {
		e.terminate(flow)
	}
	e.mu.Unlock()
	wait, cancel := context.WithTimeout(r.Context(), 3*time.Second)
	defer cancel()
	for _, flow := range targets {
		select {
		case <-flow.done:
		case <-wait.Done():
		}
	}
	confirmed := 0
	for _, flow := range targets {
		select {
		case <-flow.done:
			confirmed++
		default:
		}
	}
	e.mu.Lock()
	remaining := len(e.match(request))
	broken := e.journal.broken
	e.mu.Unlock()
	if broken {
		http.Error(w, "disconnect journal confirmation pending", http.StatusServiceUnavailable)
		return
	}
	jsonResponse(w, map[string]int{"matched": len(targets), "confirmed": confirmed, "remaining": remaining})
}

func (e *Engine) match(request disconnectRequest) []*Flow {
	var out []*Flow
	switch request.Scope {
	case "connection":
		f := e.flows[request.ConnectionID]
		if f != nil && f.info.UserID == request.UserID && f.info.DeviceID == request.DeviceID {
			out = append(out, f)
		}
	case "device":
		for _, f := range e.devices[request.DeviceID] {
			if f.info.UserID == request.UserID {
				out = append(out, f)
			}
		}
	case "account":
		for _, f := range e.users[request.UserID] {
			out = append(out, f)
		}
	}
	return out
}

func validRate(policy ratePolicy) bool {
	for _, value := range []float64{policy.UploadMbps, policy.DownloadMbps, policy.TotalMbps} {
		if math.IsNaN(value) || math.IsInf(value, 0) || value < 0 || value > 100000 || (value > 0 && value < 0.00001) {
			return false
		}
	}
	return true
}

func makeAccounts(request stateRequest) (map[int64]*accountState, error) {
	if request.Accounts == nil || len(request.Accounts) > maxAccountPolicies {
		return nil, ErrDenied
	}
	accounts := make(map[int64]*accountState, len(request.Accounts))
	seenDevices := make(map[string]struct{})
	seenGrants := make(map[string]struct{})
	for _, a := range request.Accounts {
		if accounts[a.UserID] != nil || a.UserID <= 0 || a.UserID > 9999999999 ||
			!versionPattern.MatchString(a.CredentialVersion) || a.CredentialVersion[:16] != a.CredentialTag ||
			!validRate(a.ratePolicy) || a.ConnectionLimit < 0 || a.ExpiresAt < 0 || a.ExpiresAt > request.ExpiresAt ||
			a.GrantBytes < -1 || a.GrantBytes > 9007199254740991 {
			return nil, ErrDenied
		}
		if a.GrantBytes > 0 {
			if _, seen := seenGrants[a.GrantID]; seen || !idPattern.MatchString(a.GrantID) {
				return nil, ErrDenied
			}
			seenGrants[a.GrantID] = struct{}{}
		} else if a.GrantID != "" {
			return nil, ErrDenied
		}
		account := &accountState{config: a, devices: make(map[string]*deviceState, len(a.Devices))}
		for _, d := range a.Devices {
			if _, seen := seenDevices[d.DeviceID]; seen || !idPattern.MatchString(d.DeviceID) ||
				d.CredentialVersion <= 0 || !tagPattern.MatchString(d.CredentialTag) || !validRate(d.ratePolicy) || len(seenDevices) >= maxDevicePolicies {
				return nil, ErrDenied
			}
			seenDevices[d.DeviceID] = struct{}{}
			account.devices[d.DeviceID] = &deviceState{config: d}
		}
		accounts[a.UserID] = account
	}
	return accounts, nil
}

func (c *control) state(w http.ResponseWriter, r *http.Request) {
	var request stateRequest
	data, ok := parseBody(w, r, 16<<20, &request)
	if !ok {
		return
	}
	accounts, err := makeAccounts(request)
	if err != nil {
		http.Error(w, "invalid policy", http.StatusUnprocessableEntity)
		return
	}
	e := c.engine
	e.mu.Lock()
	now := time.Now()
	hash := sha256.Sum256(data)
	// The daemon authenticated this exact bundle. Bind it again to the live
	// core and WAL under the same lock as the durable version fence.
	ttl := time.Unix(request.ExpiresAt, 0).Sub(now)
	if e.journal.broken || request.NodeID <= 0 || request.Core != e.coreType || request.JournalID != e.journal.id ||
		!idPattern.MatchString(request.LeaseID) || request.IssuedAt < now.Unix()-3 || request.IssuedAt > now.Unix()+3 ||
		request.ExpiresAt <= request.IssuedAt || request.ExpiresAt > request.IssuedAt+int64(maxLease/time.Second) ||
		request.Version <= 0 || ttl <= 0 ||
		request.Version < e.journal.version ||
		(request.Version == e.journal.version && (!leaseLive(e.expiresAt, now) || c.hash != hash)) {
		e.mu.Unlock()
		http.Error(w, "policy is expired, superseded or unavailable", http.StatusConflict)
		return
	}
	if request.Version == e.journal.version {
		denied := e.denied(now)
		for _, flow := range denied {
			e.terminate(flow)
		}
		e.mu.Unlock()
		jsonResponse(w, map[string]int64{"version": request.Version, "pending_closures": int64(len(denied))})
		return
	}
	grants := make(map[string]registeredGrant)
	grantDay := time.Unix(request.ExpiresAt, 0).Unix() / 86400
	for id, account := range accounts {
		if account.config.GrantBytes <= 0 {
			continue
		}
		if grantDay != now.Unix()/86400 || grantDay < e.journal.grantDayFloor {
			e.mu.Unlock()
			http.Error(w, "policy references an expired grant period", http.StatusConflict)
			return
		}
		published := registeredGrant{UserID: id, Day: grantDay}
		if previous, exists := e.journal.grants[account.config.GrantID]; exists {
			if previous != published {
				e.mu.Unlock()
				http.Error(w, "policy references a sealed or invalid grant", http.StatusConflict)
				return
			}
		} else {
			grants[account.config.GrantID] = published
		}
	}
	if len(e.journal.grants)+len(grants) > maxGrants {
		e.mu.Unlock()
		http.Error(w, "grant journal capacity exceeded", http.StatusServiceUnavailable)
		return
	}
	if err := e.journal.write(record{Version: &request.Version, Grants: grants}); err != nil {
		e.mu.Unlock()
		http.Error(w, "journal unavailable", http.StatusServiceUnavailable)
		return
	}
	for id, account := range accounts {
		prev := e.accounts[id]
		if account.config.ExpiresAt != 0 {
			account.expiresAt = now.Add(time.Unix(account.config.ExpiresAt, 0).Sub(now))
		}
		if prev != nil {
			account.rates = prev.rates
		} else {
			account.rates = new(buckets)
		}
		account.rates.update(account.config.ratePolicy, now)
		for deviceID, device := range account.devices {
			if prev != nil && prev.devices[deviceID] != nil {
				device.rates = prev.devices[deviceID].rates
			} else {
				device.rates = new(buckets)
			}
			device.rates.update(device.config.ratePolicy, now)
		}
	}
	// A renewal arriving between expiry and the next sweep must not revive old flows.
	applied := time.Now()
	for _, flow := range e.flows {
		previous := e.accounts[flow.info.UserID]
		if !leaseLive(e.expiresAt, applied) || previous == nil ||
			(!previous.expiresAt.IsZero() && !leaseLive(previous.expiresAt, applied)) {
			e.terminate(flow)
			continue
		}
		next := accounts[flow.info.UserID]
		if next == nil {
			continue // denied() handles removal and credential tag changes below.
		}
		if id := flow.info.DeviceID; id != "" {
			oldDevice, newDevice := previous.devices[id], next.devices[id]
			if oldDevice != nil && newDevice != nil && oldDevice.config.CredentialVersion != newDevice.config.CredentialVersion {
				e.terminate(flow)
			}
		} else if previous.config.CredentialVersion != next.config.CredentialVersion {
			e.terminate(flow)
		}
	}
	e.accounts = accounts
	e.expiresAt = now.Add(min(ttl, maxLease))
	for grant := range e.waiting {
		e.signalBudget(grant)
	}
	c.hash = hash
	denied := e.denied(time.Now())
	for _, flow := range denied {
		e.terminate(flow)
	}
	e.mu.Unlock()
	jsonResponse(w, map[string]int64{"version": request.Version, "pending_closures": int64(len(denied))})
}

func (e *Engine) denied(now time.Time) []*Flow {
	var denied []*Flow
	// Oldest connections win when an administrator lowers the count limit.
	for _, group := range e.users {
		var permitted []*Flow
		limit := 0
		for _, flow := range group {
			account, _, err := e.authorized(flow, now)
			if err != nil || e.exhausted(account) || flow.ctx.Err() != nil {
				denied = append(denied, flow)
			} else if n := account.config.ConnectionLimit; n > 0 && len(group) > n {
				limit = n
				permitted = append(permitted, flow)
			}
		}
		if limit > 0 && len(permitted) > limit {
			sort.Slice(permitted, func(i, j int) bool {
				a, b := permitted[i].info, permitted[j].info
				if a.StartTime != b.StartTime {
					return a.StartTime < b.StartTime
				}
				return a.ID < b.ID
			})
			denied = append(denied, permitted[limit:]...)
		}
	}
	return denied
}

func (e *Engine) sweep() {
	ticker := time.NewTicker(time.Second)
	defer ticker.Stop()
	var nextSeal time.Time
	var nextRecovery time.Time
	for range ticker.C {
		e.mu.Lock()
		now := time.Now()
		if e.journal.broken {
			for _, flow := range e.flows {
				e.terminate(flow)
			}
			if len(e.flows) == 0 && !now.Before(nextRecovery) {
				nextRecovery = now.Add(30 * time.Second)
				// Stop accepting the old lease until the node applies policy again.
				e.expiresAt = time.Time{}
				previous, results := e.journal, e.recovery
				e.mu.Unlock()
				replayed, err := previous.reopen(results)
				if err != nil {
					log.Printf("flowcore %s: journal recovery still pending", e.coreType)
					continue
				}
				e.mu.Lock()
				e.journal = replayed
				e.recovery = journalRecovery{}
				log.Printf("flowcore %s: journal recovered; waiting for a new policy", e.coreType)
			}
			e.mu.Unlock()
			continue
		}
		if !leaseLive(e.expiresAt, now) {
			e.expiresAt = time.Time{}
		}
		if !e.expiresAt.IsZero() && !now.Before(nextSeal) {
			room := maxPending - 2 - len(e.journal.entries) - len(e.journal.intents) - len(e.flows)
			e.journal.sealPastGrants(now, min(128, room))
			nextSeal = now.Add(10 * time.Second)
		}
		targets := e.denied(now)
		for _, flow := range targets {
			e.terminate(flow)
		}
		e.mu.Unlock()
	}
}

func (c *control) journalPage(w http.ResponseWriter, r *http.Request) {
	query := r.URL.Query()
	after, err := strconv.ParseInt(query.Get("after"), 10, 64)
	if err != nil || after < 0 {
		http.Error(w, "invalid sequence", http.StatusBadRequest)
		return
	}
	e := c.engine
	e.mu.Lock()
	j := e.journal
	if j.broken {
		e.mu.Unlock()
		http.Error(w, "journal unavailable", http.StatusServiceUnavailable)
		return
	}
	first := sort.Search(len(j.entries), func(i int) bool { return j.entries[i].Sequence > after })
	page := j.entries[first:min(first+128, len(j.entries))]
	if lacksEndpointSupport(page, query.Get("endpoint_write") == "1", query.Get("endpoint_download") == "1") {
		e.mu.Unlock()
		http.Error(w, "journal requires endpoint write support", http.StatusConflict)
		return
	}
	items := make([]journalEntry, len(page))
	copy(items, page)
	id, acked := j.id, j.acked
	e.mu.Unlock()
	jsonResponse(w, map[string]any{"journal_id": id, "items": items, "acknowledged": acked})
}

func lacksEndpointSupport(entries []journalEntry, endpoint, download bool) bool {
	if endpoint && download {
		return false
	}
	for _, entry := range entries {
		if entry.EndpointWrite && (!endpoint || entry.Direction == "download") {
			return true
		}
	}
	return false
}

func (c *control) acknowledge(w http.ResponseWriter, r *http.Request) {
	var request struct {
		JournalID string `json:"journal_id"`
		Sequence  int64  `json:"sequence"`
	}
	if _, ok := parseBody(w, r, 1024, &request); !ok {
		return
	}
	e := c.engine
	e.mu.Lock()
	j := e.journal
	if j.broken {
		e.mu.Unlock()
		http.Error(w, "journal unavailable", http.StatusServiceUnavailable)
		return
	}
	if request.JournalID != j.id || request.Sequence < 0 || request.Sequence >= j.next {
		e.mu.Unlock()
		http.Error(w, "invalid acknowledgement", http.StatusConflict)
		return
	}
	if request.Sequence > j.acked {
		query := r.URL.Query()
		end := sort.Search(len(j.entries), func(i int) bool { return j.entries[i].Sequence > request.Sequence })
		if lacksEndpointSupport(j.entries[:end], query.Get("endpoint_write") == "1", query.Get("endpoint_download") == "1") {
			e.mu.Unlock()
			http.Error(w, "journal requires endpoint write support", http.StatusConflict)
			return
		}
		if err := j.write(record{Ack: &request.Sequence}); err != nil {
			e.mu.Unlock()
			http.Error(w, "journal unavailable", http.StatusServiceUnavailable)
			return
		}
	}
	id, acked := j.id, j.acked
	e.mu.Unlock()
	jsonResponse(w, map[string]any{"journal_id": id, "sequence": acked})
}
