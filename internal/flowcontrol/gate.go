package flowcontrol

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"fmt"
	"sync"
	"time"

	"vasmax/internal/api"
)

type Identity struct {
	UserID                  int64
	DeviceID, CredentialTag string
	CredentialVersion       int
}
type appliedPolicy struct {
	expires    int64
	observed   int64
	version    int64
	journalID  string
	peerPID    int32
	identities map[string]Identity
}
type Gate struct {
	mu       sync.RWMutex
	expected map[string]*Client
	policies map[string]appliedPolicy
	revision uint64
}

func NewGate(cores []string) *Gate {
	g := &Gate{expected: map[string]*Client{}, policies: map[string]appliedPolicy{}}
	for _, c := range cores {
		name := c
		if name == "sing-box" {
			name = "singbox"
		}
		g.expected[c], _ = New(name)
	}
	return g
}
func identityKey(uid int64, device string) string { return fmt.Sprintf("%d/%s", uid, device) }
func (g *Gate) Applied(core string, health Health, expires int64, identities []Identity, pending int64) {
	g.mu.Lock()
	defer g.mu.Unlock()
	g.revision++
	if pending != 0 {
		delete(g.policies, core)
		return
	}
	values := make(map[string]Identity, len(identities))
	for _, i := range identities {
		values[identityKey(i.UserID, i.DeviceID)] = i
	}
	g.policies[core] = appliedPolicy{expires: expires, observed: time.Now().Unix(), version: health.PolicyVersion,
		journalID: health.JournalID, peerPID: health.PeerPID, identities: values}
}
func (g *Gate) Invalidate(core string) {
	g.mu.Lock()
	defer g.mu.Unlock()
	delete(g.policies, core)
	g.revision++
}
func (g *Gate) Confirms(ctx context.Context, users []api.User) bool {
	if len(g.expected) == 0 {
		return false
	}
	desired := map[string]Identity{}
	for _, u := range users {
		sum := sha256.Sum256([]byte(u.UUID))
		desired[identityKey(int64(u.ID), u.DeviceID)] = Identity{UserID: int64(u.ID), DeviceID: u.DeviceID, CredentialTag: hex.EncodeToString(sum[:8]), CredentialVersion: u.CredentialVersion}
	}
	now := time.Now().Unix()
	g.mu.RLock()
	revision := g.revision
	g.mu.RUnlock()
	for core, client := range g.expected {
		g.mu.RLock()
		p, ok := g.policies[core]
		g.mu.RUnlock()
		if !ok || client == nil || p.expires <= now || p.observed < now-10 {
			return false
		}
		// The journal and its version survive a process restart, but its applied policy does not.
		health, err := client.Health(ctx)
		if err != nil || health.PeerPID != p.peerPID || health.JournalID != p.journalID || health.PolicyVersion != p.version || p.expires <= time.Now().Unix() {
			return false
		}
		// A loaded credential can be temporarily denied by a quota or rate
		// grant. Every admitted credential must still match the desired list.
		for key, value := range p.identities {
			if desired[key] != value {
				return false
			}
		}
	}
	g.mu.RLock()
	defer g.mu.RUnlock()
	return revision == g.revision
}
