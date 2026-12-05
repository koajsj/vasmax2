// Package firewall provides firewall management with auto-detection of ufw/firewalld/iptables.
package firewall

import (
	"fmt"
	"os/exec"

	"github.com/sirupsen/logrus"
)

// FirewallBackend defines the interface for firewall operations.
type FirewallBackend interface {
	AddPort(port int, protocol string) error
	RemovePort(port int, protocol string) error
	AddPortRange(start, end int, protocol string) error
	RemovePortRange(start, end int, protocol string) error
	AddPortForward(srcStart, srcEnd, dstPort int, protocol string) error
	RemovePortForward(srcStart, srcEnd, dstPort int, protocol string) error
	IsActive() bool
}

func unmanagedFirewallError(backend string) error {
	return fmt.Errorf("%s 规则无法安全确认归属；已保留现有规则，请由管理员手动配置并核对防火墙", backend)
}

func missingFirewallError() error {
	return fmt.Errorf("未检测到可用防火墙；请由管理员手动配置并核对防火墙")
}

// Manager manages firewall rules using the detected backend.
type Manager struct {
	backend FirewallBackend
	logger  *logrus.Logger
}

// NewManager creates a firewall manager with auto-detected backend.
func NewManager(logger *logrus.Logger) *Manager {
	backend := Detect(logger)
	return &Manager{backend: backend, logger: logger}
}

// Detect auto-detects the active firewall backend.
// Priority: ufw > firewalld > iptables. Returns nil if none found.
func Detect(logger *logrus.Logger) FirewallBackend {
	if b := newUFW(); b.IsActive() {
		if logger != nil {
			logger.Info("detected firewall: ufw")
		}
		return b
	}
	if b := newFirewalld(); b.IsActive() {
		if logger != nil {
			logger.Info("detected firewall: firewalld")
		}
		return b
	}
	if b := newIptables(); b.IsActive() {
		if logger != nil {
			logger.Info("detected firewall: iptables")
		}
		return b
	}
	if logger != nil {
		logger.Warn("no active firewall detected, firewall operations will be skipped")
	}
	return nil
}

// Backend returns the detected firewall backend (may be nil).
func (m *Manager) Backend() FirewallBackend {
	if m == nil {
		return nil
	}
	return m.backend
}

// AddPort adds a port rule when a supported backend is available.
func (m *Manager) AddPort(port int, protocol string) error {
	if m == nil || m.backend == nil {
		return missingFirewallError()
	}
	return m.backend.AddPort(port, protocol)
}

// RemovePort removes a port rule.
func (m *Manager) RemovePort(port int, protocol string) error {
	if m == nil || m.backend == nil {
		return missingFirewallError()
	}
	return m.backend.RemovePort(port, protocol)
}

// AddPortRange adds a port range rule.
func (m *Manager) AddPortRange(start, end int, protocol string) error {
	if m == nil || m.backend == nil {
		return missingFirewallError()
	}
	return m.backend.AddPortRange(start, end, protocol)
}

// RemovePortRange removes a port range rule.
func (m *Manager) RemovePortRange(start, end int, protocol string) error {
	if m == nil || m.backend == nil {
		return missingFirewallError()
	}
	return m.backend.RemovePortRange(start, end, protocol)
}

// commandExists checks if a command is available in PATH.
func commandExists(name string) bool {
	_, err := exec.LookPath(name)
	return err == nil
}
