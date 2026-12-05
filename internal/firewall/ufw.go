package firewall

import (
	"os"
	"os/exec"
	"strings"
)

// ufwBackend implements FirewallBackend using ufw.
type ufwBackend struct{}

func newUFW() *ufwBackend { return &ufwBackend{} }

func (u *ufwBackend) IsActive() bool {
	if !commandExists("ufw") {
		return false
	}
	cmd := exec.Command("ufw", "status")
	cmd.Env = append(os.Environ(), "LC_ALL=C")
	out, err := cmd.CombinedOutput()
	if err != nil {
		return false
	}
	return len(out) > 0 && strings.Contains(string(out), "Status: active")
}

func (u *ufwBackend) AddPort(int, string) error {
	return unmanagedFirewallError("UFW")
}

func (u *ufwBackend) RemovePort(int, string) error {
	return unmanagedFirewallError("UFW")
}

func (u *ufwBackend) AddPortRange(int, int, string) error {
	return unmanagedFirewallError("UFW")
}

func (u *ufwBackend) RemovePortRange(int, int, string) error {
	return unmanagedFirewallError("UFW")
}

func (u *ufwBackend) AddPortForward(int, int, int, string) error {
	return unmanagedFirewallError("UFW")
}

func (u *ufwBackend) RemovePortForward(int, int, int, string) error {
	return unmanagedFirewallError("UFW")
}
