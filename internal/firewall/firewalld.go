package firewall

import (
	"os/exec"
)

// firewalldBackend implements FirewallBackend using firewalld.
type firewalldBackend struct{}

func newFirewalld() *firewalldBackend { return &firewalldBackend{} }

func (f *firewalldBackend) IsActive() bool {
	if !commandExists("firewall-cmd") {
		return false
	}
	err := exec.Command("firewall-cmd", "--state").Run()
	return err == nil
}

func (f *firewalldBackend) AddPort(int, string) error {
	return unmanagedFirewallError("firewalld")
}

func (f *firewalldBackend) RemovePort(int, string) error {
	return unmanagedFirewallError("firewalld")
}

func (f *firewalldBackend) AddPortRange(int, int, string) error {
	return unmanagedFirewallError("firewalld")
}

func (f *firewalldBackend) RemovePortRange(int, int, string) error {
	return unmanagedFirewallError("firewalld")
}

func (f *firewalldBackend) AddPortForward(int, int, int, string) error {
	return unmanagedFirewallError("firewalld")
}

func (f *firewalldBackend) RemovePortForward(int, int, int, string) error {
	return unmanagedFirewallError("firewalld")
}
