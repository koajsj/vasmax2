package flowcontrol

import (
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
}
type appliedPolicy struct {
	expires    int64
	observed   int64
	identities map[string]string
}
type Gate struct {
	mu       sync.RWMutex
	expected map[string]bool
	policies map[string]appliedPolicy
}

func NewGate(cores []string) *Gate {
	g := &Gate{expected: map[string]bool{}, policies: map[string]appliedPolicy{}}
	for _, c := range cores {
		g.expected[c] = true
	}
	return g
}
func identityKey(uid int64, device string) string { return fmt.Sprintf("%d/%s", uid, device) }
func (g *Gate) Applied(core string, expires int64, identities []Identity, pending int64) {
	g.mu.Lock()
	defer g.mu.Unlock()
	if pending != 0 {
		delete(g.policies, core)
		return
	}
	values := make(map[string]string, len(identities))
	for _, i := range identities {
		values[identityKey(i.UserID, i.DeviceID)] = i.CredentialTag
	}
	g.policies[core] = appliedPolicy{expires: expires, observed: time.Now().Unix(), identities: values}
}
func (g *Gate) Invalidate(core string) { g.mu.Lock(); defer g.mu.Unlock(); delete(g.policies, core) }
func (g *Gate) Confirms(users []api.User) bool {
	g.mu.RLock()
	defer g.mu.RUnlock()
	if len(g.expected) == 0 {
		return false
	}
	desired := map[string]string{}
	for _, u := range users {
		sum := sha256.Sum256([]byte(u.UUID))
		desired[identityKey(int64(u.ID), u.DeviceID)] = hex.EncodeToString(sum[:8])
	}
	now := time.Now().Unix()
	for core := range g.expected {
		p, ok := g.policies[core]
		if !ok || p.expires <= now || p.observed < now-10 {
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
	return true
}
