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
	maxLease    = 5 * time.Minute
)

// MaxWriteBytes is the maximum per-operation accounting reservation.
const MaxWriteBytes = maxTransfer

var (
	ErrDenied = errors.New("proxy identity is not permitted by node policy")
	ErrBudget = errors.New("proxy quota budget exhausted")
	ErrStore  = errors.New("proxy accounting journal unavailable")
	ErrBusy   = errors.New("proxy flow capacity reached")

	labelPattern = regexp.MustCompile(`^user_([1-9][0-9]{0,9})(?:-device_([a-f0-9]{32}))?(?:-credential_([a-f0-9]{16}))?(?:-anytls)?$`)
	idPattern    = regexp.MustCompile(`^[a-f0-9]{32}$`)
	tagPattern   = regexp.MustCompile(`^[a-f0-9]{16}$`)
	domainLabel  = regexp.MustCompile(`^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$`)
)

type ratePolicy struct {
	UploadMbps   float64 `json:"upload_mbps"`
	DownloadMbps float64 `json:"download_mbps"`
	TotalMbps    float64 `json:"total_mbps"`
}

type devicePolicy struct {
	ratePolicy
	DeviceID      string `json:"device_id"`
	CredentialTag string `json:"credential_tag,omitempty"`
}

type accountPolicy struct {
	ratePolicy
	UserID          int64          `json:"user_id"`
	CredentialTag   string         `json:"credential_tag,omitempty"`
	ConnectionLimit int            `json:"connection_limit"`
	GrantID         string         `json:"grant_id"`
	GrantBytes      int64          `json:"grant_bytes"`
	ExpiresAt       int64          `json:"expires_at,omitempty"`
	Devices         []devicePolicy `json:"devices"`
}

type stateRequest struct {
	Version   int64           `json:"version"`
	ExpiresAt int64           `json:"expires_at"`
	Accounts  []accountPolicy `json:"accounts"`
}

type accountState struct {
	config    accountPolicy
	rates     buckets
	devices   map[string]*deviceState
	expiresAt time.Time
}

type deviceState struct {
	config devicePolicy
	rates  buckets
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

func (b *buckets) forDirection(upload bool) []*bucket {
	if upload {
		return []*bucket{&b.upload, &b.total}
	}
	return []*bucket{&b.download, &b.total}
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

// Engine owns the admission rules and accounts for actual bytes on one core.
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
}

// Flow owns a single routed TCP stream or UDP association.
type Flow struct {
	engine        *Engine
	info          connectionInfo
	credentialTag string
	ctx           context.Context
	cancel        context.CancelFunc
	abort         func()
	abortOnce     sync.Once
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

func (e *Engine) authorized(f *Flow, now time.Time) (*accountState, *deviceState, error) {
	if e.journal.broken {
		return nil, nil, ErrStore
	}
	account := e.accounts[f.info.UserID]
	if !now.Before(e.expiresAt) || account == nil || (!account.expiresAt.IsZero() && !now.Before(account.expiresAt)) {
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
		if device == nil || (device.config.CredentialTag != "" && device.config.CredentialTag != f.credentialTag) {
			return nil, nil, ErrDenied
		}
		return account, device, nil
	}
	if account.config.CredentialTag != "" && account.config.CredentialTag != f.credentialTag {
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
	now := time.Now()
	f := &Flow{
		engine: e, ctx: call, cancel: cancel, abort: abort, done: make(chan struct{}),
		credentialTag: parts[3],
		info: connectionInfo{
			ID: randomID(), UserID: uid, DeviceID: parts[2], CoreType: e.coreType, Network: network,
			Destination: cleanDomain(domain), DestinationIP: cleanIP(destinationIP), PeerIP: cleanIP(peerIP),
			StartTime: now.Unix(), LastSeen: now.Unix(), ConnectionStatus: "active",
		},
	}
	e.mu.Lock()
	defer e.mu.Unlock()
	account, _, err := e.authorized(f, now)
	if err == nil {
		switch {
		case call.Err() != nil:
			err = call.Err()
		case !e.room() || len(e.flows) >= maxFlows:
			err = ErrBusy
		case account.config.ConnectionLimit > 0 && len(e.users[uid]) >= account.config.ConnectionLimit:
			err = ErrBusy
		case account.config.GrantBytes >= 0 && e.journal.spent[account.config.GrantID] >= account.config.GrantBytes:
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
	if !f.closing || f.pending != 0 {
		return
	}
	if e.flows[f.info.ID] == nil {
		return
	}
	_ = e.journal.event(f.entry("closed", "", "", 0, time.Now()))
	delete(e.flows, f.info.ID)
	indexRemove(e.users, f.info.UserID, f)
	if f.info.DeviceID != "" {
		indexRemove(e.devices, f.info.DeviceID, f)
	}
	close(f.done)
}

func (f *Flow) terminate() {
	f.cancel()
	f.abortOnce.Do(f.abort)
}

// Transfer persists an intent before calling send. The intent fences
// concurrent writes against the same quota. The settlement charges only the
// bytes accepted by the core's destination writer.
func (f *Flow) Transfer(ctx context.Context, upload bool, requested int, send func() (int, error)) (int, error) {
	return f.transfer(ctx, upload, requested, f.info.Destination, f.info.DestinationIP, send)
}

// TransferTo records a trusted per-write destination. Variable-target UDP
// associations must leave ambiguous domains empty.
func (f *Flow) TransferTo(ctx context.Context, upload bool, requested int, domain, ip string, send func() (int, error)) (int, error) {
	return f.transfer(ctx, upload, requested, cleanDomain(domain), cleanIP(ip), send)
}

func cleanIP(ip string) string {
	address, err := netip.ParseAddr(ip)
	if err != nil || address.Zone() != "" {
		return ""
	}
	return address.Unmap().String()
}

func (f *Flow) transfer(ctx context.Context, upload bool, requested int, domain, ip string, send func() (int, error)) (int, error) {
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
		intent, wait, err := e.reserve(f, upload, requested, domain, ip)
		if err != nil || wait != 0 {
			<-e.inFlight
			if err != nil {
				return 0, err
			}
			timer := time.NewTimer(wait)
			select {
			case <-ctx.Done():
				timer.Stop()
				return 0, ctx.Err()
			case <-f.ctx.Done():
				timer.Stop()
				return 0, f.ctx.Err()
			case <-timer.C:
			}
			continue
		}
		var n int
		sendErr := ctx.Err()
		if sendErr == nil {
			sendErr = f.ctx.Err()
		}
		if sendErr == nil {
			n, sendErr = send()
		}
		e.mu.Lock()
		f.pending--
		entry := intent.Entry
		if n < 0 || n > requested {
			n = 0
			entry.Kind = "uncertain"
			err = errors.New("core writer reported an invalid length")
		} else {
			entry.Kind = "transfer"
			entry.Bytes = int64(n)
		}
		if settleErr := e.journal.commit(intent.ID, entry); settleErr != nil {
			err = settleErr
		} else if entry.Kind == "transfer" && n > 0 {
			f.info.LastSeen = time.Now().Unix()
			if upload {
				f.info.UploadBytes += int64(n)
			} else {
				f.info.DownloadBytes += int64(n)
			}
		}
		e.finish(f)
		e.mu.Unlock()
		<-e.inFlight
		if err != nil {
			f.terminate()
			return n, err
		}
		return n, sendErr
	}
}

func (e *Engine) reserve(f *Flow, upload bool, requested int, domain, ip string) (intentRecord, time.Duration, error) {
	e.mu.Lock()
	defer e.mu.Unlock()
	if f.ctx.Err() != nil || f.closing {
		return intentRecord{}, 0, ErrDenied
	}
	now := time.Now()
	account, device, err := e.authorized(f, now)
	if err != nil {
		return intentRecord{}, 0, err
	}
	if !e.room() {
		return intentRecord{}, 0, ErrBusy
	}
	grant := account.config.GrantID
	if account.config.GrantBytes >= 0 && int64(requested) > account.config.GrantBytes-e.journal.spent[grant] {
		return intentRecord{}, 0, ErrBudget
	}
	rates := account.rates.forDirection(upload)
	if device != nil {
		rates = append(rates, device.rates.forDirection(upload)...)
	}
	var wait time.Duration
	for _, rate := range rates {
		rate.refill(now)
		if rate.bytesPerSecond > 0 && rate.credits < float64(requested) {
			seconds := (float64(requested) - rate.credits) / rate.bytesPerSecond
			wait = max(wait, time.Duration(min(seconds, 1)*float64(time.Second))+time.Millisecond)
		}
	}
	if wait > 0 {
		return intentRecord{}, wait, nil
	}
	for _, rate := range rates {
		if rate.bytesPerSecond > 0 {
			rate.credits -= float64(requested)
		}
	}
	direction := "download"
	if upload {
		direction = "upload"
	}
	entry := f.entry("uncertain", direction, grant, int64(requested), now)
	entry.Domain, entry.DestinationIP = domain, ip
	intent, err := e.journal.reserve(entry)
	if err == nil {
		f.pending++
	}
	return intent, 0, err
}
