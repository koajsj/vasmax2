// SPDX-License-Identifier: MIT

// Package flowcore enforces node policy at authenticated proxy stream boundaries.
package flowcore

import (
	"context"
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"log"
	"net/netip"
	"regexp"
	"strconv"
	"strings"
	"sync"
	"time"
)

const (
	maxTransfer = 64 << 10
	maxInFlight = 128
	maxFlows    = 2048
	maxPending  = 8192
	maxLease    = 25 * time.Second
)

// MaxWriteBytes is the maximum per-operation accounting reservation.
const MaxWriteBytes = maxTransfer

var (
	ErrDenied = errors.New("proxy identity is not permitted by node policy")
	ErrBudget = errors.New("proxy quota budget exhausted")
	ErrStore  = errors.New("proxy accounting journal unavailable")
	ErrBusy   = errors.New("proxy flow capacity reached")

	// ErrWriteOutcomeUnknown marks an error from a writer that cannot report
	// how many bytes it accepted. Charge its bound without claiming observed bytes.
	ErrWriteOutcomeUnknown = errors.New("proxy write outcome unknown")

	labelPattern   = regexp.MustCompile(`^user_([1-9][0-9]{0,9})(?:-device_([a-f0-9]{32}))?(?:-credential_([a-f0-9]{16}))?(?:-anytls)?$`)
	idPattern      = regexp.MustCompile(`^[a-f0-9]{32}$`)
	tagPattern     = regexp.MustCompile(`^[a-f0-9]{16}$`)
	versionPattern = regexp.MustCompile(`^[a-f0-9]{64}$`)
	domainLabel    = regexp.MustCompile(`^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$`)
)

type ratePolicy struct {
	UploadMbps   float64 `json:"upload_mbps"`
	DownloadMbps float64 `json:"download_mbps"`
	TotalMbps    float64 `json:"total_mbps"`
}

type devicePolicy struct {
	ratePolicy
	DeviceID          string `json:"device_id"`
	CredentialTag     string `json:"credential_tag"`
	CredentialVersion int    `json:"credential_version"`
}

type accountPolicy struct {
	ratePolicy
	UserID            int64          `json:"user_id"`
	CredentialTag     string         `json:"credential_tag"`
	CredentialVersion string         `json:"credential_version"`
	ConnectionLimit   int            `json:"connection_limit"`
	GrantID           string         `json:"grant_id"`
	GrantBytes        int64          `json:"grant_bytes"`
	ExpiresAt         int64          `json:"expires_at,omitempty"`
	Devices           []devicePolicy `json:"devices"`
}

type stateRequest struct {
	NodeID    int64           `json:"node_id"`
	Core      string          `json:"core"`
	JournalID string          `json:"journal_id"`
	LeaseID   string          `json:"lease_id"`
	IssuedAt  int64           `json:"issued_at"`
	Version   int64           `json:"version"`
	ExpiresAt int64           `json:"expires_at"`
	Accounts  []accountPolicy `json:"accounts"`
}

type accountState struct {
	config    accountPolicy
	rates     *buckets
	devices   map[string]*deviceState
	expiresAt time.Time
}

type deviceState struct {
	config devicePolicy
	rates  *buckets
}

type buckets struct {
	upload   bucket
	download bucket
	total    bucket
}

type bucket struct {
	bytesPerSecond float64
	credits        float64
	last           time.Time
}

func (b *bucket) update(mbps float64, now time.Time) {
	b.refill(now)
	b.bytesPerSecond = mbps * 125000
	b.last = now
}

func (b *bucket) refill(now time.Time) {
	if !b.last.IsZero() {
		b.credits = min(maxTransfer, b.credits+b.bytesPerSecond*now.Sub(b.last).Seconds())
		b.last = now
	}
}

func (b *buckets) update(r ratePolicy, now time.Time) {
	b.upload.update(r.UploadMbps, now)
	b.download.update(r.DownloadMbps, now)
	b.total.update(r.TotalMbps, now)
}

func (b *buckets) forDirection(upload bool) [2]*bucket {
	if upload {
		return [2]*bucket{&b.upload, &b.total}
	}
	return [2]*bucket{&b.download, &b.total}
}

type connectionInfo struct {
	ID               string `json:"connection_id"`
	UserID           int64  `json:"user_id"`
	DeviceID         string `json:"device_id,omitempty"`
	CoreType         string `json:"core_type"`
	Network          string `json:"network"`
	Destination      string `json:"destination,omitempty"`
	DestinationIP    string `json:"destination_ip,omitempty"`
	PeerIP           string `json:"peer_ip,omitempty"`
	StartTime        int64  `json:"start_time"`
	LastSeen         int64  `json:"last_seen"`
	ConnectionStatus string `json:"connection_status"`
	UploadBytes      int64  `json:"upload_bytes"`
	DownloadBytes    int64  `json:"download_bytes"`
}

// Engine owns admission and accounts for bytes reported by one core adapter.
// All shared quota, limit and lifecycle state is protected by mu.
type Engine struct {
	mu        sync.Mutex
	coreType  string
	journal   *journal
	accounts  map[int64]*accountState
	expiresAt time.Time
	flows     map[string]*Flow
	users     map[int64]map[string]*Flow
	devices   map[string]map[string]*Flow
	inFlight  chan struct{}
	waiting   map[string]chan struct{}
	recovery  journalRecovery
}

// Flow owns a single routed TCP stream or UDP association.
type Flow struct {
	engine        *Engine
	info          connectionInfo
	credentialTag string
	ctx           context.Context
	cancel        context.CancelFunc
	abort         func()
	abortStarted  bool
	abortPending  bool
	done          chan struct{}
	closing       bool
	pending       int
}

func randomID() string {
	var id [16]byte
	_, _ = rand.Read(id[:])
	id[6] = (id[6] & 0x0f) | 0x40
	id[8] = (id[8] & 0x3f) | 0x80
	raw := hex.EncodeToString(id[:])
	return raw[:8] + "-" + raw[8:12] + "-" + raw[12:16] + "-" + raw[16:20] + "-" + raw[20:]
}

// CredentialLabel attaches the exact authenticated credential's version tag
// without changing a client-visible username. Only the trusted core can
// construct this label after its ordinary credential authentication.
func CredentialLabel(label, credential string) string {
	parts := labelPattern.FindStringSubmatch(label)
	if parts == nil {
		return label
	}
	base := strings.TrimSuffix(label, "-anytls")
	suffix := strings.TrimPrefix(label, base)
	if parts[3] != "" {
		base = strings.TrimSuffix(base, "-credential_"+parts[3])
	}
	sum := sha256.Sum256([]byte(credential))
	return base + "-credential_" + hex.EncodeToString(sum[:8]) + suffix
}

func cleanDomain(domain string) string {
	domain = strings.ToLower(strings.TrimSuffix(domain, "."))
	if domain == "" || len(domain) > 253 || !strings.Contains(domain, ".") {
		return ""
	}
	if _, err := netip.ParseAddr(domain); err == nil {
		return ""
	}
	for _, label := range strings.Split(domain, ".") {
		if !domainLabel.MatchString(label) {
			return ""
		}
	}
	return domain
}

// A lease must still be live on both clocks. Wall time can jump during
// suspend or time correction; monotonic time must never be extended by it.
func leaseLive(deadline, now time.Time) bool {
	remaining := deadline.Sub(now)
	wall := deadline.Round(0).Sub(now)
	drift := wall - remaining
	return remaining > 0 && wall > 0 && drift > -time.Second && drift < time.Second
}

func (e *Engine) authorized(f *Flow, now time.Time) (*accountState, *deviceState, error) {
	if e.journal.broken {
		return nil, nil, ErrStore
	}
	account := e.accounts[f.info.UserID]
	if !leaseLive(e.expiresAt, now) || account == nil || (!account.expiresAt.IsZero() && !leaseLive(account.expiresAt, now)) {
		return nil, nil, ErrDenied
	}
	if account.config.GrantBytes > 0 {
		grant := e.journal.grants[account.config.GrantID]
		if grant.Sealed || grant.Day < e.journal.grantDayFloor || grant.Day != now.Unix()/86400 || grant.UserID != f.info.UserID {
			return nil, nil, ErrBudget
		}
	}
	if f.info.DeviceID != "" {
		device := account.devices[f.info.DeviceID]
		if device == nil || device.config.CredentialTag != f.credentialTag {
			return nil, nil, ErrDenied
		}
		return account, device, nil
	}
	if account.config.CredentialTag != f.credentialTag {
		return nil, nil, ErrDenied
	}
	return account, nil, nil
}

func (e *Engine) room() bool {
	// Reserve one journal event for every live flow's close and one for every
	// outstanding intent. This prevents a full spool from losing lifecycle data.
	return len(e.journal.entries)+len(e.journal.intents)+len(e.flows) < maxPending-2
}

// Open admits an authenticated upstream flow and records its start durably.
// The abort callback must close the core's actual connection handles and must
// be safe to invoke concurrently with the upstream's own cleanup.
func (e *Engine) Open(ctx context.Context, label, network, domain, destinationIP, peerIP string, abort func()) (*Flow, error) {
	parts := labelPattern.FindStringSubmatch(label)
	if parts == nil || abort == nil || (network != "tcp" && network != "udp") {
		return nil, ErrDenied
	}
	uid, err := strconv.ParseInt(parts[1], 10, 64)
	if err != nil {
		return nil, ErrDenied
	}
	call, cancel := context.WithCancel(ctx)
	if parts[2] == "" {
		peerIP = ""
	}
	f := &Flow{
		engine: e, ctx: call, cancel: cancel, abort: abort, done: make(chan struct{}),
		credentialTag: parts[3],
		info: connectionInfo{
			ID: randomID(), UserID: uid, DeviceID: parts[2], CoreType: e.coreType, Network: network,
			Destination: cleanDomain(domain), DestinationIP: cleanIP(destinationIP), PeerIP: cleanIP(peerIP),
			ConnectionStatus: "active",
		},
	}
	e.mu.Lock()
	defer e.mu.Unlock()
	now := time.Now()
	f.info.StartTime, f.info.LastSeen = now.Unix(), now.Unix()
	account, _, err := e.authorized(f, now)
	if err == nil {
		switch {
		case call.Err() != nil:
			err = call.Err()
		case !e.room() || len(e.flows) >= maxFlows:
			err = ErrBusy
		case account.config.ConnectionLimit > 0 && len(e.users[uid]) >= account.config.ConnectionLimit:
			err = ErrBusy
		case e.exhausted(account):
			err = ErrBudget
		}
	}
	if err == nil {
		err = e.journal.event(f.entry("opened", "", "", 0, now))
	}
	if err != nil {
		cancel()
		return nil, err
	}
	e.flows[f.info.ID] = f
	indexAdd(e.users, uid, f)
	if f.info.DeviceID != "" {
		indexAdd(e.devices, f.info.DeviceID, f)
	}
	// Syncing the opening event can outlast the lease. Pair it with a
	// close before returning so the adapter never receives a stale flow.
	if _, _, err = e.authorized(f, time.Now()); err == nil {
		err = call.Err()
	}
	if err != nil {
		cancel()
		f.closing = true
		e.finish(f)
		return nil, err
	}
	return f, nil
}

func indexAdd[K comparable](index map[K]map[string]*Flow, key K, f *Flow) {
	group := index[key]
	if group == nil {
		group = make(map[string]*Flow)
		index[key] = group
	}
	group[f.info.ID] = f
}

func indexRemove[K comparable](index map[K]map[string]*Flow, key K, f *Flow) {
	group := index[key]
	delete(group, f.info.ID)
	if len(group) == 0 {
		delete(index, key)
	}
}

func (f *Flow) Context() context.Context { return f.ctx }

func (f *Flow) entry(kind, direction, grant string, bytes int64, now time.Time) journalEntry {
	return journalEntry{
		Kind: kind, RecordedAt: now.Unix(), ConnectionID: f.info.ID, UserID: f.info.UserID,
		DeviceID: f.info.DeviceID, Network: f.info.Network, Domain: f.info.Destination,
		DestinationIP: f.info.DestinationIP, Direction: direction, Bytes: bytes, GrantID: grant,
	}
}

func (f *Flow) Close() {
	f.cancel()
	e := f.engine
	e.mu.Lock()
	defer e.mu.Unlock()
	if f.closing {
		return
	}
	f.closing = true
	f.info.ConnectionStatus = "closing"
	e.finish(f)
}

// finish runs under Engine.mu. Keep the flow tracked until all initiated
// writes have settled, even when the inbound has already closed.
func (e *Engine) finish(f *Flow) {
	if !f.closing || f.pending != 0 || f.abortPending {
		return
	}
	if e.flows[f.info.ID] == nil {
		return
	}
	closedAt := time.Unix(max(time.Now().Unix(), f.info.LastSeen), 0)
	entry := f.entry("closed", "", "", 0, closedAt)
	if err := e.journal.event(entry); err != nil {
		if e.recovery.closures == nil {
			log.Printf("flowcore %s: connection closure could not be saved; journal recovery pending", e.coreType)
			e.recovery.closures = make(map[string]journalEntry)
		}
		e.recovery.closures[f.info.ID] = entry
	}
	delete(e.flows, f.info.ID)
	indexRemove(e.users, f.info.UserID, f)
	if f.info.DeviceID != "" {
		indexRemove(e.devices, f.info.DeviceID, f)
	}
	close(f.done)
}

// terminate prevents further writes before requesting the adapter's native
// cleanup. The caller holds Engine.mu. Confirmation waits for that cleanup.
func (e *Engine) terminate(f *Flow) {
	if f.abortStarted || e.flows[f.info.ID] != f {
		return
	}
	f.abortStarted = true
	f.abortPending = true
	f.cancel()
	go func() {
		f.abort()
		e.mu.Lock()
		f.abortPending = false
		e.finish(f)
		e.mu.Unlock()
	}()
}

// Transfer persists an intent before calling send. The intent fences
// concurrent writes against the same quota. The settlement charges only the
// bytes reported by the adapter's writer. Each adapter defines its accounting
// boundary. An Xray pipe acceptance can precede the downstream write.
func (f *Flow) Transfer(ctx context.Context, upload bool, requested int, send func() (int, error)) (int, error) {
	return f.transferPacket(ctx, upload, requested, f.info.Destination, f.info.DestinationIP, send)
}

// TransferTo records a trusted per-write destination. Variable-target UDP
// associations must leave ambiguous domains empty.
func (f *Flow) TransferTo(ctx context.Context, upload bool, requested int, domain, ip string, send func() (int, error)) (int, error) {
	return f.transferPacket(ctx, upload, requested, cleanDomain(domain), cleanIP(ip), send)
}

func (f *Flow) transferPacket(ctx context.Context, upload bool, requested int, domain, ip string, send func() (int, error)) (int, error) {
	if send == nil {
		return 0, errors.New("missing data-plane writer")
	}
	return f.transfer(ctx, upload, requested, domain, ip, false, false, func(int) (int, error) {
		return send()
	})
}

// TransferStream reserves up to requested bytes. The writer must send at most
// the supplied length, and the caller may retry the suffix not yet accepted.
func (f *Flow) TransferStream(ctx context.Context, upload bool, requested int, send func(int) (int, error)) (int, error) {
	return f.transfer(ctx, upload, requested, f.info.Destination, f.info.DestinationIP, true, false, send)
}

// TransferEndpointStream records an Xray TCP payload write to the local endpoint interface.
// The callback returns the actual payload length accepted, including a partial write.
func (f *Flow) TransferEndpointStream(ctx context.Context, upload bool, requested int, send func(int) (int, error)) (int, error) {
	return f.transfer(ctx, upload, requested, f.info.Destination, f.info.DestinationIP, true, true, send)
}

// TransferEndpointDatagram reserves the whole packet for a direct UDP write.
// A variable target uses request metadata captured before address rewriting.
func (f *Flow) TransferEndpointDatagram(ctx context.Context, requested int, targetDomain, targetIP string, send func() (int, error)) (int, error) {
	return f.transfer(ctx, true, requested, cleanDomain(targetDomain), cleanIP(targetIP), false, true, func(int) (int, error) {
		return send()
	})
}

func cleanIP(ip string) string {
	address, err := netip.ParseAddr(ip)
	if err != nil || address.Zone() != "" {
		return ""
	}
	return address.Unmap().String()
}

func (f *Flow) transfer(ctx context.Context, upload bool, requested int, domain, ip string, stream, endpointWrite bool, send func(int) (int, error)) (int, error) {
	if requested < 0 || requested > maxTransfer || send == nil {
		return 0, fmt.Errorf("unsupported data-plane write size: %d", requested)
	}
	e := f.engine
	for {
		select {
		case <-ctx.Done():
			return 0, ctx.Err()
		case <-f.ctx.Done():
			return 0, f.ctx.Err()
		case e.inFlight <- struct{}{}:
		}
		reservation, wait, err := e.reserve(f, upload, requested, domain, ip, stream, endpointWrite)
		if err != nil || wait != 0 || reservation.budgetChanged != nil {
			<-e.inFlight
			if err != nil {
				return 0, err
			}
			var elapsed <-chan time.Time
			if wait > 0 {
				elapsed = time.After(wait)
			}
			select {
			case <-ctx.Done():
				return 0, ctx.Err()
			case <-f.ctx.Done():
				return 0, f.ctx.Err()
			case <-elapsed:
			case <-reservation.budgetChanged:
			}
			continue
		}
		var n int
		sendErr := ctx.Err()
		if sendErr == nil {
			sendErr = f.ctx.Err()
		}
		if sendErr == nil {
			now := time.Now()
			if !leaseLive(reservation.expiresAt, now) ||
				(reservation.Entry.GrantID != "" && now.Unix()/86400 != reservation.Entry.RecordedAt/86400) {
				sendErr = ErrDenied
			}
		}
		if sendErr == nil {
			n, sendErr = send(int(reservation.Entry.Bytes))
		}
		e.mu.Lock()
		f.pending--
		entry := reservation.Entry
		switch {
		case n < 0 || int64(n) > entry.Bytes:
			n = 0
			err = errors.New("core writer reported an invalid length")
		case errors.Is(sendErr, ErrWriteOutcomeUnknown):
			// The adapter has no accepted length to report.
			n = 0
		default:
			entry.Kind = "transfer"
			entry.Bytes = int64(n)
		}
		if settleErr := e.journal.commit(reservation.ID, entry); settleErr != nil {
			if entry.Kind == "transfer" {
				if e.recovery.settlements == nil {
					e.recovery.settlements = make(map[string]journalEntry)
				}
				e.recovery.settlements[reservation.ID] = entry
			}
			err = settleErr
		} else if entry.Kind == "transfer" {
			now := time.Now()
			refund := reservation.Entry.Bytes - entry.Bytes
			for _, rate := range reservation.rates {
				if rate != nil && refund > 0 {
					rate.refill(now)
					rate.credits = min(maxTransfer, rate.credits+float64(refund))
				}
			}
			if n > 0 {
				f.info.LastSeen = max(f.info.LastSeen, now.Unix())
				if upload {
					f.info.UploadBytes += int64(n)
				} else {
					f.info.DownloadBytes += int64(n)
				}
			}
		}
		e.signalBudget(entry.GrantID)
		if err != nil {
			e.terminate(f)
		}
		e.finish(f)
		e.mu.Unlock()
		<-e.inFlight
		if err != nil {
			return n, err
		}
		return n, sendErr
	}
}

type reservation struct {
	intentRecord
	rates         [4]*bucket
	budgetChanged <-chan struct{}
	expiresAt     time.Time
}

func (e *Engine) waitForBudget(grant string) <-chan struct{} {
	if e.waiting == nil {
		e.waiting = make(map[string]chan struct{})
	}
	if e.waiting[grant] == nil {
		e.waiting[grant] = make(chan struct{})
	}
	return e.waiting[grant]
}

func (e *Engine) signalBudget(grant string) {
	if ch := e.waiting[grant]; ch != nil {
		close(ch)
		delete(e.waiting, grant)
	}
}

func (e *Engine) exhausted(account *accountState) bool {
	grant := account.config.GrantID
	return account.config.GrantBytes >= 0 &&
		e.journal.spent[grant]-e.journal.reserved[grant] >= account.config.GrantBytes
}

func (e *Engine) reserve(f *Flow, upload bool, requested int, domain, ip string, stream, endpointWrite bool) (reservation, time.Duration, error) {
	e.mu.Lock()
	defer e.mu.Unlock()
	if f.ctx.Err() != nil || f.closing {
		return reservation{}, 0, ErrDenied
	}
	now := time.Now()
	account, device, err := e.authorized(f, now)
	if err != nil {
		return reservation{}, 0, err
	}
	if !e.room() {
		return reservation{}, 0, ErrBusy
	}
	grant := account.config.GrantID
	if limit := account.config.GrantBytes; limit >= 0 {
		available := limit - e.journal.spent[grant]
		if int64(requested) > available {
			switch {
			case stream && available > 0:
				requested = int(available)
			case available+e.journal.reserved[grant] >= int64(requested) ||
				(stream && available+e.journal.reserved[grant] > 0):
				// Another writer may return part of its reservation on settlement.
				return reservation{budgetChanged: e.waitForBudget(grant)}, 0, nil
			default:
				return reservation{}, 0, ErrBudget
			}
		}
	}
	result := reservation{expiresAt: e.expiresAt}
	if !account.expiresAt.IsZero() && account.expiresAt.Before(result.expiresAt) {
		result.expiresAt = account.expiresAt
	}
	accountRates := account.rates.forDirection(upload)
	copy(result.rates[:2], accountRates[:])
	if device != nil {
		deviceRates := device.rates.forDirection(upload)
		copy(result.rates[2:], deviceRates[:])
	}
	for i, rate := range result.rates {
		if rate == nil || rate.bytesPerSecond == 0 {
			result.rates[i] = nil
			continue
		}
		if stream {
			// Keep a low rate from delaying the first TCP write for an entire bulk chunk.
			requested = min(requested, max(1, int(rate.bytesPerSecond/4)))
		}
	}
	var wait time.Duration
	for _, rate := range result.rates {
		if rate == nil {
			continue
		}
		rate.refill(now)
		if rate.credits < float64(requested) {
			seconds := (float64(requested) - rate.credits) / rate.bytesPerSecond
			wait = max(wait, time.Duration(min(seconds, 1)*float64(time.Second))+time.Millisecond)
		}
	}
	if wait > 0 {
		return reservation{}, wait, nil
	}
	direction := "download"
	if upload {
		direction = "upload"
	}
	entry := f.entry("uncertain", direction, grant, int64(requested), now)
	entry.Domain, entry.DestinationIP = domain, ip
	entry.EndpointWrite = endpointWrite
	result.intentRecord, err = e.journal.reserve(entry)
	if err == nil {
		for _, rate := range result.rates {
			if rate != nil {
				rate.credits -= float64(requested)
			}
		}
		f.pending++
	}
	return result, 0, err
}
