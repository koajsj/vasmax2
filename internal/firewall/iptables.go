package firewall

import (
	"errors"
	"fmt"
	"os"
	"os/exec"
	"strings"
)

// iptablesBackend implements FirewallBackend using iptables.
type iptablesBackend struct{}

func newIptables() *iptablesBackend { return &iptablesBackend{} }

func (i *iptablesBackend) IsActive() bool {
	return commandExists("iptables")
}

func (i *iptablesBackend) AddPort(port int, protocol string) error {
	return addIptablesRule("", "INPUT", "-I", "-p", protocol, "--dport",
		fmt.Sprintf("%d", port), "-j", "ACCEPT")
}

func (i *iptablesBackend) RemovePort(port int, protocol string) error {
	return removeIptablesRules("", "INPUT", "-p", protocol, "--dport",
		fmt.Sprintf("%d", port), "-j", "ACCEPT")
}

func (i *iptablesBackend) AddPortRange(start, end int, protocol string) error {
	return addIptablesRule("", "INPUT", "-I", "-p", protocol, "--dport",
		fmt.Sprintf("%d:%d", start, end), "-j", "ACCEPT")
}

func (i *iptablesBackend) RemovePortRange(start, end int, protocol string) error {
	return removeIptablesRules("", "INPUT", "-p", protocol, "--dport",
		fmt.Sprintf("%d:%d", start, end), "-j", "ACCEPT")
}

func (i *iptablesBackend) AddPortForward(srcStart, srcEnd, dstPort int, protocol string) error {
	return addIptablesForward(srcStart, srcEnd, dstPort, protocol)
}

func (i *iptablesBackend) RemovePortForward(srcStart, srcEnd, dstPort int, protocol string) error {
	return removeIptablesForward(srcStart, srcEnd, dstPort, protocol)
}

// addIptablesForward adds iptables NAT PREROUTING rules for port forwarding.
func addIptablesForward(srcStart, srcEnd, dstPort int, protocol string) error {
	srcRange := fmt.Sprintf("%d:%d", srcStart, srcEnd)
	dst := fmt.Sprintf("%d", dstPort)

	return addIptablesRule("nat", "PREROUTING", "-A",
		"-p", protocol, "--dport", srcRange,
		"-j", "REDIRECT", "--to-port", dst)
}

// removeIptablesForward removes iptables NAT PREROUTING rules for port forwarding.
func removeIptablesForward(srcStart, srcEnd, dstPort int, protocol string) error {
	return removeIptablesRules("nat", "PREROUTING",
		"-p", protocol, "--dport", fmt.Sprintf("%d:%d", srcStart, srcEnd),
		"-j", "REDIRECT", "--to-port", fmt.Sprintf("%d", dstPort))
}

func ownedRule(rule []string) []string {
	return append([]string{"-m", "comment", "--comment", "vasmax-managed"}, rule...)
}

func addIptablesRule(table, chain, op string, rule ...string) error {
	managed := ownedRule(rule)
	exists, err := iptablesRuleExists(table, chain, managed...)
	if err != nil {
		return err
	}
	if exists {
		return fmt.Errorf("项目防火墙规则已存在，已保留；请核对当前配置后手动管理")
	}
	exists, err = iptablesRuleExists(table, chain, rule...)
	if err != nil {
		return err
	}
	if exists {
		return fmt.Errorf("发现同等的非 VasmaX 防火墙规则，已保留；请由管理员手动管理")
	}
	args := iptablesBaseArgs(table)
	args = append(args, op, chain)
	args = append(args, managed...)
	return runCmd("iptables", args...)
}

func removeIptablesRules(table, chain string, rule ...string) error {
	exists, err := iptablesRuleExists(table, chain, rule...)
	if err != nil {
		return err
	}
	if exists {
		return fmt.Errorf("发现同等的非 VasmaX 防火墙规则，已保留；请由管理员手动管理")
	}
	managed := ownedRule(rule)
	for {
		exists, err = iptablesRuleExists(table, chain, managed...)
		if err != nil {
			return err
		}
		if !exists {
			return nil
		}
		args := iptablesBaseArgs(table)
		args = append(args, "-D", chain)
		args = append(args, managed...)
		if err := runCmd("iptables", args...); err != nil {
			return err
		}
	}
}

func iptablesRuleExists(table, chain string, rule ...string) (bool, error) {
	args := iptablesBaseArgs(table)
	args = append(args, "-C", chain)
	args = append(args, rule...)
	cmd := exec.Command("iptables", args...)
	cmd.Env = append(os.Environ(), "LC_ALL=C")
	output, err := cmd.CombinedOutput()
	if err == nil {
		return true, nil
	}
	var exitErr *exec.ExitError
	if errors.As(err, &exitErr) && exitErr.ExitCode() == 1 && strings.HasSuffix(strings.TrimSpace(string(output)), "Bad rule (does a matching rule exist in that chain?).") {
		return false, nil
	}
	return false, fmt.Errorf("iptables 规则检查失败: %s: %w", strings.TrimSpace(string(output)), err)
}

func iptablesBaseArgs(table string) []string {
	if table == "" {
		return []string{"-w", "3"}
	}
	return []string{"-w", "3", "-t", table}
}

// runCmd executes a command with arguments and returns any error.
func runCmd(name string, args ...string) error {
	cmd := exec.Command(name, args...)
	output, err := cmd.CombinedOutput()
	if err != nil {
		return fmt.Errorf("%s %s failed: %s: %w", name, strings.Join(args, " "), string(output), err)
	}
	return nil
}
