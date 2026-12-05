// Package route provides routing rule management for Xray-core and sing-box.
package route

import (
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"sync"
	"vasmax/internal/security"

	"github.com/sirupsen/logrus"
)

// RouteRule represents a routing rule.
type RouteRule struct {
	Type     string   `json:"type"` // warp_ipv4/warp_ipv6/ipv6/socks5/dns/sni/block
	Domains  []string `json:"domains,omitempty"`
	IPs      []string `json:"ips,omitempty"`
	Outbound string   `json:"outbound"`
	Inbound  string   `json:"inbound,omitempty"`
	Protocol []string `json:"protocol,omitempty"`
}

// Manager manages routing rules for Xray-core and sing-box.
type Manager struct {
	xrayConfDir    string
	singboxConfDir string
	logger         *logrus.Logger
	mu             sync.Mutex
}

type fileSnapshot struct {
	path   string
	exists bool
	data   []byte
	mode   os.FileMode
}

// NewManager creates a new route manager.
func NewManager(xrayConfDir, singboxConfDir string, logger *logrus.Logger) *Manager {
	return &Manager{
		xrayConfDir:    xrayConfDir,
		singboxConfDir: singboxConfDir,
		logger:         logger,
	}
}

// xrayRoutePath returns the path to the Xray routing config file.
func (m *Manager) xrayRoutePath() string {
	return filepath.Join(m.xrayConfDir, "04_routing.json")
}

// singboxRoutePath returns the path to the sing-box route config file.
func (m *Manager) singboxRoutePath() string {
	return filepath.Join(m.singboxConfDir, "route.json")
}

// ListRules returns all custom routing rules.
func (m *Manager) ListRules() ([]RouteRule, error) {
	m.mu.Lock()
	defer m.mu.Unlock()

	return m.loadCustomRules()
}

// customRulesPath returns the path to the custom rules file.
func (m *Manager) customRulesPath() string {
	return filepath.Join(m.xrayConfDir, "..", "custom_routes.json")
}

// loadCustomRules loads custom rules from the persistent file.
func (m *Manager) loadCustomRules() ([]RouteRule, error) {
	data, err := os.ReadFile(m.customRulesPath())
	if err != nil {
		if os.IsNotExist(err) {
			return nil, nil
		}
		return nil, err
	}
	var rules []RouteRule
	if err := json.Unmarshal(data, &rules); err != nil {
		return nil, err
	}
	return rules, nil
}

// saveCustomRules persists custom rules to file.
func (m *Manager) saveCustomRules(rules []RouteRule) error {
	return security.AtomicWriteJSON(m.customRulesPath(), rules, 0644)
}

func (m *Manager) snapshotRoutingFiles(extraPaths ...string) ([]fileSnapshot, error) {
	paths := []string{m.xrayRoutePath(), m.singboxRoutePath(), m.customRulesPath()}
	paths = append(paths, extraPaths...)
	return snapshotFiles(paths...)
}

func snapshotFiles(paths ...string) ([]fileSnapshot, error) {
	seen := make(map[string]struct{}, len(paths))
	snapshots := make([]fileSnapshot, 0, len(paths))
	for _, p := range paths {
		if p == "" {
			continue
		}
		clean := filepath.Clean(p)
		if _, ok := seen[clean]; ok {
			continue
		}
		seen[clean] = struct{}{}

		info, err := os.Lstat(clean)
		if err != nil {
			if os.IsNotExist(err) {
				snapshots = append(snapshots, fileSnapshot{path: clean})
				continue
			}
			return nil, fmt.Errorf("snapshot %s: %w", clean, err)
		}
		if !info.Mode().IsRegular() {
			return nil, fmt.Errorf("管理的路由文件必须是普通文件: %s", clean)
		}
		data, err := os.ReadFile(clean)
		if err != nil {
			return nil, fmt.Errorf("snapshot %s: %w", clean, err)
		}
		snapshots = append(snapshots, fileSnapshot{
			path:   clean,
			exists: true,
			data:   data,
			mode:   info.Mode().Perm(),
		})
	}
	return snapshots, nil
}

func restoreFileSnapshots(snapshots []fileSnapshot) error {
	var errs []error
	for i := len(snapshots) - 1; i >= 0; i-- {
		s := snapshots[i]
		if !s.exists {
			if err := os.Remove(s.path); err != nil && !os.IsNotExist(err) {
				errs = append(errs, fmt.Errorf("remove new file %s: %w", s.path, err))
			}
			continue
		}
		if err := os.MkdirAll(filepath.Dir(s.path), 0755); err != nil {
			errs = append(errs, fmt.Errorf("restore mkdir %s: %w", s.path, err))
			continue
		}
		if err := security.AtomicWrite(s.path, s.data, s.mode); err != nil {
			errs = append(errs, fmt.Errorf("restore %s: %w", s.path, err))
		}
	}
	return errors.Join(errs...)
}

// addXrayRule adds a rule to the Xray routing config.
func (m *Manager) addXrayRule(rule *RouteRule) error {
	routePath := m.xrayRoutePath()
	wrapper, cfg, err := m.loadXrayRouting(routePath)
	if err != nil {
		return err
	}

	current := withoutXrayRule(cfg["rules"], rule.Type)
	cfg["rules"] = append(current, buildXrayRule(rule))

	rules, err := m.loadCustomRules()
	if err != nil {
		return err
	}

	if err := security.AtomicWriteJSON(routePath, wrapper, 0644); err != nil {
		return err
	}

	// Persist to custom rules.
	rules = appendCustomRule(rules, rule)
	return m.saveCustomRules(rules)
}

// removeXrayRule removes a rule from the Xray routing config.
func (m *Manager) removeXrayRule(ruleType string) error {
	routePath := m.xrayRoutePath()
	wrapper, cfg, err := m.loadXrayRouting(routePath)
	if err != nil {
		return err
	}

	cfg["rules"] = withoutXrayRule(cfg["rules"], ruleType)

	rules, err := m.loadCustomRules()
	if err != nil {
		return err
	}

	if err := security.AtomicWriteJSON(routePath, wrapper, 0644); err != nil {
		return err
	}

	rules = removeCustomRule(rules, ruleType)
	return m.saveCustomRules(rules)
}

// Earlier releases wrote an unsupported tag on sing-box route rules.
const singboxBlacklistTag = "custom_domain_blacklist"

func (m *Manager) writeSingboxBlacklist(domains []string) error {
	path := m.singboxRoutePath()
	wrapper, cfg, err := m.loadSingboxRoute(path)
	if err != nil {
		return err
	}
	rules, _ := cfg["rules"].([]any)
	sets, _ := cfg["rule_set"].([]any)
	keptRules := make([]any, 0, len(rules)+1)
	keptSets := make([]any, 0, len(sets)+1)

	for _, rule := range rules {
		entry, _ := rule.(map[string]any)
		if entry["tag"] == singboxBlacklistTag || (entry["rule_set"] == singboxBlacklistTag && entry["action"] == "reject" && len(entry) == 2) {
			continue
		}
		keptRules = append(keptRules, rule)
	}
	for _, set := range sets {
		entry, _ := set.(map[string]any)
		if entry["tag"] == singboxBlacklistTag && entry["type"] == "inline" {
			continue
		}
		keptSets = append(keptSets, set)
	}
	if len(domains) > 0 {
		keptRules = append(keptRules, map[string]any{
			"rule_set": singboxBlacklistTag, "action": "reject",
		})
		keptSets = append(keptSets, map[string]any{
			"type":  "inline",
			"tag":   singboxBlacklistTag,
			"rules": []map[string]any{{"domain_suffix": domains}},
		})
	}
	cfg["rules"] = keptRules
	cfg["rule_set"] = keptSets
	return security.AtomicWriteJSON(path, wrapper, 0644)
}

// loadRouteConfig preserves existing routing data when it cannot be read or parsed.
func loadRouteConfig(path, key string, defaults map[string]interface{}) (map[string]any, map[string]any, error) {
	data, err := os.ReadFile(path)
	if os.IsNotExist(err) {
		return map[string]any{key: defaults}, defaults, nil
	}
	if err != nil {
		return nil, nil, fmt.Errorf("read routing configuration %s: %w", path, err)
	}
	var wrapper map[string]interface{}
	if err := json.Unmarshal(data, &wrapper); err != nil {
		return nil, nil, fmt.Errorf("parse routing configuration %s: %w", path, err)
	}
	cfg, ok := wrapper[key].(map[string]interface{})
	if !ok {
		return nil, nil, fmt.Errorf("routing configuration %s has no %s object", path, key)
	}
	for _, field := range []string{"rules", "rule_set"} {
		if value := cfg[field]; value != nil {
			if _, ok := value.([]any); !ok {
				return nil, nil, fmt.Errorf("routing configuration %s has an invalid %s list", path, field)
			}
		}
	}
	return wrapper, cfg, nil
}

func (m *Manager) loadXrayRouting(path string) (map[string]any, map[string]any, error) {
	return loadRouteConfig(path, "routing", map[string]interface{}{"domainStrategy": "AsIs", "rules": []interface{}{}})
}

func (m *Manager) loadSingboxRoute(path string) (map[string]any, map[string]any, error) {
	return loadRouteConfig(path, "route", map[string]interface{}{"rules": []interface{}{}})
}

// buildXrayRule converts a RouteRule to an Xray routing rule map.
func buildXrayRule(rule *RouteRule) map[string]interface{} {
	r := map[string]interface{}{
		"type":        "field",
		"outboundTag": rule.Outbound,
		"ruleTag":     "custom_" + rule.Type,
	}
	if len(rule.Domains) > 0 {
		r["domain"] = rule.Domains
	}
	if len(rule.IPs) > 0 {
		r["ip"] = rule.IPs
	}
	if len(rule.Protocol) > 0 {
		r["protocol"] = rule.Protocol
	}
	if rule.Inbound != "" {
		r["inboundTag"] = []string{rule.Inbound}
	}
	return r
}

// Match the current tag and the tag spelling emitted by earlier versions.
func withoutXrayRule(raw any, ruleType string) []any {
	rules, _ := raw.([]any)
	kept := make([]any, 0, len(rules))
	tag := "custom_" + ruleType
	for _, rule := range rules {
		entry, _ := rule.(map[string]any)
		if entry["ruleTag"] == tag || entry["tag"] == tag {
			continue
		}
		kept = append(kept, rule)
	}
	return kept
}

// appendCustomRule adds a rule to the custom rules list, replacing if same type exists.
func appendCustomRule(rules []RouteRule, rule *RouteRule) []RouteRule {
	var result []RouteRule
	for _, r := range rules {
		if r.Type != rule.Type {
			result = append(result, r)
		}
	}
	return append(result, *rule)
}

// removeCustomRule removes a rule by type from the custom rules list.
func removeCustomRule(rules []RouteRule, ruleType string) []RouteRule {
	var result []RouteRule
	for _, r := range rules {
		if r.Type != ruleType {
			result = append(result, r)
		}
	}
	return result
}
