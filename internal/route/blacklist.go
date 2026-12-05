package route

import (
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"

	"vasmax/internal/security"
)

// BlacklistManager manages domain blacklist routing rules.
type BlacklistManager struct {
	mgr           *Manager
	blacklistFile string // Persistent blacklist file path.
}

// NewBlacklistManager creates a new domain blacklist manager.
func NewBlacklistManager(mgr *Manager) *BlacklistManager {
	blFile := filepath.Join(filepath.Dir(mgr.xrayConfDir), "blacklist.json")
	return &BlacklistManager{mgr: mgr, blacklistFile: blFile}
}

// List returns the current blacklisted domains.
func (b *BlacklistManager) List() ([]string, error) {
	return b.loadBlacklist()
}

// Add adds domains to the blacklist and updates routing rules.
func (b *BlacklistManager) Add(domains ...string) error {
	b.mgr.mu.Lock()
	defer b.mgr.mu.Unlock()

	snapshot, err := b.mgr.snapshotRoutingFiles(b.blacklistFile)
	if err != nil {
		return err
	}
	current, err := b.loadBlacklist()
	if err != nil {
		return fmt.Errorf("failed to load blacklist: %w", err)
	}
	existing := make(map[string]bool)
	for _, d := range current {
		existing[canonicalBlacklistDomain(d)] = true
	}

	for _, d := range domains {
		d = canonicalBlacklistDomain(d)
		if d != "geosite:cn" {
			if err := security.ValidateDomain(d); err != nil {
				return fmt.Errorf("域名格式错误: %w", err)
			}
		}
		if !existing[d] {
			current = append(current, d)
			existing[d] = true
		}
	}

	if err := b.saveBlacklist(current); err != nil {
		return err
	}

	if err := b.applyBlacklist(current); err != nil {
		return errors.Join(err, restoreFileSnapshots(snapshot))
	}
	return nil
}

// Remove removes domains from the blacklist.
func (b *BlacklistManager) Remove(domains ...string) error {
	b.mgr.mu.Lock()
	defer b.mgr.mu.Unlock()

	snapshot, err := b.mgr.snapshotRoutingFiles(b.blacklistFile)
	if err != nil {
		return err
	}
	current, err := b.loadBlacklist()
	if err != nil {
		return fmt.Errorf("failed to load blacklist: %w", err)
	}
	toRemove := make(map[string]bool)
	for _, d := range domains {
		toRemove[canonicalBlacklistDomain(d)] = true
	}

	var filtered []string
	for _, d := range current {
		if !toRemove[canonicalBlacklistDomain(d)] {
			filtered = append(filtered, d)
		}
	}

	if err := b.saveBlacklist(filtered); err != nil {
		return err
	}

	if err := b.applyBlacklist(filtered); err != nil {
		return errors.Join(err, restoreFileSnapshots(snapshot))
	}
	return nil
}

// BlockChina adds geosite:cn to the blacklist for one-click China domain blocking.
func (b *BlacklistManager) BlockChina() error {
	return b.Add("geosite:cn")
}

// UnblockChina removes geosite:cn from the blacklist.
func (b *BlacklistManager) UnblockChina() error {
	return b.Remove("geosite:cn")
}

// loadBlacklist loads the blacklist from the persistent file.
func (b *BlacklistManager) loadBlacklist() ([]string, error) {
	data, err := os.ReadFile(b.blacklistFile)
	if err != nil {
		if os.IsNotExist(err) {
			return nil, nil
		}
		return nil, err
	}
	var domains []string
	if err := json.Unmarshal(data, &domains); err != nil {
		return nil, err
	}
	return domains, nil
}

// saveBlacklist persists the blacklist to file.
func (b *BlacklistManager) saveBlacklist(domains []string) error {
	return security.AtomicWriteJSON(b.blacklistFile, domains, 0644)
}

func canonicalBlacklistDomain(domain string) string {
	return strings.ToLower(strings.TrimSuffix(strings.TrimPrefix(strings.TrimSpace(domain), "*."), "."))
}

// Plain domains use suffix matching on both cores. Historical Xray selectors
// such as geosite:cn require Xray's data and do not become sing-box domain names.
func (b *BlacklistManager) applyBlacklist(domains []string) error {
	const ruleType = "domain_blacklist"
	if len(domains) == 0 {
		if err := b.mgr.removeXrayRule(ruleType); err != nil {
			return err
		}
		return b.mgr.writeSingboxBlacklist(nil)
	}

	var xrayDomains, singboxDomains []string
	for _, domain := range domains {
		match := canonicalBlacklistDomain(domain)
		if security.ValidateDomain(match) == nil {
			xrayDomains = append(xrayDomains, "domain:"+match)
			singboxDomains = append(singboxDomains, match)
		} else {
			xrayDomains = append(xrayDomains, domain)
		}
	}

	if err := b.mgr.addXrayRule(&RouteRule{Type: ruleType, Domains: xrayDomains, Outbound: "blocked"}); err != nil {
		return fmt.Errorf("failed to apply xray blacklist: %w", err)
	}
	if err := b.mgr.writeSingboxBlacklist(singboxDomains); err != nil {
		return fmt.Errorf("failed to apply sing-box blacklist: %w", err)
	}

	if b.mgr.logger != nil {
		b.mgr.logger.Infof("blacklist updated: %d domains or selectors", len(domains))
	}
	return nil
}
