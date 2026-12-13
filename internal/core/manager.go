package core

import (
	"archive/tar"
	"archive/zip"
	"compress/gzip"
	"context"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"runtime"
	"slices"
	"strings"
	"sync"
	"syscall"
	"time"

	"github.com/sirupsen/logrus"

	"vasmax/internal/config"
	"vasmax/internal/flowcontrol"
	"vasmax/internal/protocol"
	"vasmax/internal/security"
	"vasmax/pkg/downloader"
)

// CoreStatus 核心运行状态
type CoreStatus struct {
	Installed bool
	Running   bool
	Version   string
}

// Manager 核心管理器
type Manager struct {
	xray    *XrayCore
	singbox *SingBox
	config  *config.Config
	logger  *logrus.Logger
	mu      sync.Mutex
}

var coreCommandRun = func(name string, args ...string) error {
	return exec.Command(name, args...).Run()
}

// NewManager 创建核心管理器
func NewManager(cfg *config.Config, logger *logrus.Logger) *Manager {
	mgr := &Manager{
		xray:    NewXrayCore(),
		singbox: NewSingBox(),
		config:  cfg,
		logger:  logger,
	}
	mgr.syncConfiguredPaths()
	return mgr
}

// A reverted config alone cannot authorize replacing a previously managed
// binary. An upstream core would ignore the FlowCore systemd environment.
func (m *Manager) allowStockCore(name string) error {
	if name != "xray" && name != "singbox" {
		return fmt.Errorf("未知核心类型: %s", name)
	}
	if m.config != nil && m.config.NodeHeartbeat != nil && m.config.NodeHeartbeat.FlowControl {
		return errors.New("use install-flow-core.sh for a verified patched core")
	}
	return m.prepareFlowDirectory(name)
}

// InstallCore 安装指定核心（并发下载 + SHA256 校验）
func (m *Manager) InstallCore(ctx context.Context, coreType string) error {
	m.mu.Lock()
	defer m.mu.Unlock()
	unlock, err := lockCoreChange()
	if err != nil {
		return err
	}
	defer unlock()

	if err := m.allowStockCore(coreType); err != nil {
		return err
	}
	if coreType == "xray" {
		return m.installXray(ctx, true)
	}
	return m.installSingBox(ctx, true)
}

// UpdateCore 更新核心（备份 → 下载 → 校验 → 替换 → 重启）
func (m *Manager) UpdateCore(ctx context.Context, coreType string) error {
	m.mu.Lock()
	defer m.mu.Unlock()
	unlock, err := lockCoreChange()
	if err != nil {
		return err
	}
	defer unlock()

	if err := m.allowStockCore(coreType); err != nil {
		return err
	}
	var binary, service string
	var install func(context.Context, bool) error
	if coreType == "xray" {
		binary, service, install = m.xray.BinaryPath, m.xray.ServiceName, m.installXray
	} else {
		binary, service, install = m.singbox.BinaryPath, m.singbox.ServiceName, m.installSingBox
	}
	owned, err := managedUnit(service, binary)
	if err != nil {
		return err
	}
	if !owned {
		return fmt.Errorf("没有可验证的 VasmaX 服务: %s", service)
	}
	wasRunning, err := m.ServiceRunning(coreType)
	if err != nil {
		return err
	}
	if err := backupFile(binary); err != nil {
		return fmt.Errorf("备份 %s 二进制: %w", coreType, err)
	}
	if err := install(ctx, false); err != nil {
		return errors.Join(err, restoreFile(binary))
	}
	if !wasRunning {
		return nil
	}
	if err := m.restartAndCheck(service, coreType); err != nil {
		if restoreErr := restoreFile(binary); restoreErr != nil {
			return errors.Join(err, restoreErr)
		}
		return errors.Join(err, m.restartAndCheck(service, coreType))
	}
	return nil
}

// RollbackCore 回滚到上一版本
func (m *Manager) RollbackCore(coreType string) error {
	m.mu.Lock()
	defer m.mu.Unlock()
	unlock, err := lockCoreChange()
	if err != nil {
		return err
	}
	defer unlock()

	if err := m.allowStockCore(coreType); err != nil {
		return err
	}

	var service, binary string
	if coreType == "xray" {
		service, binary = m.xray.ServiceName, m.xray.BinaryPath
	} else {
		service, binary = m.singbox.ServiceName, m.singbox.BinaryPath
	}
	owned, err := managedUnit(service, binary)
	if err != nil {
		return err
	}
	if !owned {
		return fmt.Errorf("没有可验证的 VasmaX 服务: %s", service)
	}
	wasRunning, err := m.ServiceRunning(coreType)
	if err != nil {
		return err
	}
	if err := restoreFile(binary); err != nil {
		return fmt.Errorf("回滚 %s 二进制失败: %w", coreType, err)
	}
	if wasRunning {
		return m.restartAndCheck(service, coreType)
	}
	return nil
}

// UninstallCore 卸载指定核心（停止服务 → 删除 service → 删除二进制）
func (m *Manager) UninstallCore(coreType string) error {
	m.mu.Lock()
	defer m.mu.Unlock()
	unlock, err := lockCoreChange()
	if err != nil {
		return err
	}
	defer unlock()

	switch coreType {
	case "xray":
		return m.uninstallCore(m.xray.ServiceName, m.xray.BinaryPath)
	case "singbox":
		return m.uninstallCore(m.singbox.ServiceName, m.singbox.BinaryPath)
	default:
		return fmt.Errorf("未知核心类型: %s", coreType)
	}
}

func (m *Manager) uninstallCore(serviceName, binaryPath string) error {
	managed, err := managedUnit(serviceName, binaryPath)
	if err != nil {
		return err
	}
	if !managed {
		return nil
	}
	var errs []error
	// 1. 停止服务
	if err := systemctl("stop", serviceName); err != nil {
		return fmt.Errorf("无法停止 %s，保留现有程序: %w", serviceName, err)
	}

	// 2. 禁用服务
	if err := coreCommandRun("systemctl", "disable", serviceName); err != nil {
		return fmt.Errorf("无法禁用 %s，保留现有程序: %w", serviceName, err)
	}

	// 3. 删除 service 文件
	servicePath := "/etc/systemd/system/" + serviceName
	if err := os.Remove(servicePath); err != nil && !errors.Is(err, os.ErrNotExist) {
		return fmt.Errorf("remove service file: %w", err)
	}

	// 4. daemon-reload
	if err := systemctl("daemon-reload", ""); err != nil {
		return fmt.Errorf("daemon-reload: %w", err)
	}

	// 5. 删除二进制文件
	if err := os.Remove(binaryPath); err != nil && !errors.Is(err, os.ErrNotExist) {
		errs = append(errs, fmt.Errorf("remove binary: %w", err))
	}
	if err := os.Remove(binaryPath + ".bak"); err != nil && !errors.Is(err, os.ErrNotExist) {
		errs = append(errs, fmt.Errorf("remove backup binary: %w", err))
	}

	return errors.Join(errs...)
}

// StartAll 启动当前配置实际需要的核心，并停止不再被协议使用的核心。
func (m *Manager) StartAll() error {
	needed := m.neededCores()
	if err := m.prepareNeededRuntimes(needed); err != nil {
		return err
	}

	var errs []error
	if needed["xray"] {
		if err := m.startPreparedCore("xray"); err != nil {
			errs = append(errs, err)
		}
	}
	if needed["singbox"] {
		if err := m.startPreparedCore("singbox"); err != nil {
			errs = append(errs, err)
		}
	}
	if err := errors.Join(errs...); err != nil {
		return err
	}

	m.stopUnusedCoreServices(needed)
	return nil
}

func (m *Manager) startPreparedCore(coreType string) error {
	switch coreType {
	case "xray":
		if err := m.ensureXrayService(); err != nil {
			return fmt.Errorf("install xray service: %w", err)
		}
		if err := os.Chmod(m.xray.BinaryPath, 0755); err != nil && !errors.Is(err, os.ErrNotExist) {
			return fmt.Errorf("chmod xray: %w", err)
		}
		if err := systemctl("start", m.xray.ServiceName); err != nil {
			m.logError(err, "启动 Xray 失败")
			return fmt.Errorf("start xray: %w", err)
		}
		return nil
	case "singbox":
		if err := m.ensureSingBoxService(); err != nil {
			return fmt.Errorf("install sing-box service: %w", err)
		}
		if err := os.Chmod(m.singbox.BinaryPath, 0755); err != nil && !errors.Is(err, os.ErrNotExist) {
			return fmt.Errorf("chmod sing-box: %w", err)
		}
		if err := systemctl("start", m.singbox.ServiceName); err != nil {
			m.logError(err, "启动 sing-box 失败")
			return fmt.Errorf("start sing-box: %w", err)
		}
		return nil
	default:
		return fmt.Errorf("unknown core type: %s", coreType)
	}
}

func (m *Manager) neededCores() map[string]bool {
	needed := map[string]bool{}
	if m.config == nil {
		return needed
	}
	reg := protocol.DefaultRegistry()
	for _, protoName := range m.config.Protocols {
		if p, ok := reg.Get(protoName); ok {
			needed[p.CoreType()] = true
		}
	}
	return needed
}

// EnsureRuntimeBaseConfigs regenerates DNS/outbound base config files for the
// cores required by the current protocol set. This keeps manual config edits,
// DNS menu changes, daemon startup, and managed sync on the same path.
func (m *Manager) EnsureRuntimeBaseConfigs() error {
	m.syncConfiguredPaths()
	needed := m.neededCores()
	var errs []error

	if needed["xray"] {
		if err := os.MkdirAll(m.xray.ConfDir, 0755); err != nil {
			errs = append(errs, fmt.Errorf("create xray config dir: %w", err))
		} else if err := protocol.EnsureBaseConfigs(m.xray.ConfDir, m.config); err != nil {
			errs = append(errs, fmt.Errorf("ensure xray base configs: %w", err))
		}
	}

	if needed["singbox"] {
		if err := os.MkdirAll(m.singbox.ConfDir, 0755); err != nil {
			errs = append(errs, fmt.Errorf("create sing-box config dir: %w", err))
		} else if err := protocol.EnsureSingBoxBaseConfigs(m.singbox.ConfDir, m.config); err != nil {
			errs = append(errs, fmt.Errorf("ensure sing-box base configs: %w", err))
		}
	}

	return errors.Join(errs...)
}

func (m *Manager) prepareNeededRuntimes(needed map[string]bool) error {
	var errs []error
	if needed["xray"] {
		if err := m.prepareXrayRuntime(); err != nil {
			errs = append(errs, fmt.Errorf("prepare xray runtime: %w", err))
		}
	}
	if needed["singbox"] {
		if err := m.prepareSingBoxRuntime(); err != nil {
			errs = append(errs, fmt.Errorf("prepare sing-box runtime: %w", err))
		}
	}
	return errors.Join(errs...)
}

func (m *Manager) prepareXrayRuntime() error {
	if err := m.prepareFlowDirectory("xray"); err != nil {
		return err
	}
	if err := m.verifyFlowBinary("xray", m.xray.BinaryPath); err != nil {
		return err
	}
	m.syncConfiguredPaths()
	if err := os.MkdirAll(m.xray.ConfDir, 0755); err != nil {
		return fmt.Errorf("create xray config dir: %w", err)
	}
	if err := protectStoredInbounds(m.xray.ConfDir, "05_"); err != nil {
		return err
	}
	if err := protocol.EnsureBaseConfigs(m.xray.ConfDir, m.config); err != nil {
		return fmt.Errorf("ensure xray base configs: %w", err)
	}
	if err := os.Chmod(m.xray.BinaryPath, 0755); err != nil && !errors.Is(err, os.ErrNotExist) {
		return fmt.Errorf("chmod xray binary: %w", err)
	}
	return m.TestXrayConfig()
}

func (m *Manager) prepareSingBoxRuntime() error {
	if err := m.prepareFlowDirectory("singbox"); err != nil {
		return err
	}
	if err := m.verifyFlowBinary("singbox", m.singbox.BinaryPath); err != nil {
		return err
	}
	m.syncConfiguredPaths()
	if err := os.MkdirAll(m.singbox.ConfDir, 0755); err != nil {
		return fmt.Errorf("create sing-box config dir: %w", err)
	}
	if err := protocol.EnsureSingBoxBaseConfigs(m.singbox.ConfDir, m.config); err != nil {
		return fmt.Errorf("ensure sing-box base configs: %w", err)
	}
	if err := m.MergeSingBoxConfig(); err != nil {
		return fmt.Errorf("merge sing-box config: %w", err)
	}
	if err := os.Chmod(m.singbox.BinaryPath, 0755); err != nil && !errors.Is(err, os.ErrNotExist) {
		return fmt.Errorf("chmod sing-box binary: %w", err)
	}
	if err := m.TestSingBoxConfig(); err != nil {
		if retryErr := m.retrySingBoxWithoutStatsAPI(err); retryErr == nil {
			return nil
		}
		return err
	}
	return nil
}

func (m *Manager) retrySingBoxWithoutStatsAPI(original error) error {
	statsPath := protocol.SingBoxStatsConfigPath(m.singbox.ConfDir)
	if _, err := os.Stat(statsPath); err != nil {
		return err
	}
	if err := protocol.RemoveSingBoxStatsAPIConfig(m.singbox.ConfDir); err != nil {
		return err
	}
	if err := m.MergeSingBoxConfig(); err != nil {
		return err
	}
	if err := m.TestSingBoxConfig(); err != nil {
		return err
	}
	if m.logger != nil {
		m.logger.WithError(original).Warn("sing-box V2Ray API 统计不可用，已禁用 sing-box 托管流量统计配置")
	}
	return nil
}

// StopAll 停止所有核心
func (m *Manager) StopAll() error {
	return errors.Join(m.StopXray(), m.StopSingBox())
}

// StopXray stops only the Xray service.
func (m *Manager) StopXray() error {
	return stopManagedUnit(m.xray.ServiceName, m.xray.BinaryPath)
}

// StopSingBox stops only the sing-box service.
func (m *Manager) StopSingBox() error {
	return stopManagedUnit(m.singbox.ServiceName, m.singbox.BinaryPath)
}

// RestartAll restarts the cores required by the current protocol set, then
// stops cores no longer referenced by the active protocols. Runtime preparation
// must pass before any service is touched, so a bad config cannot stop the
// currently working core.
func (m *Manager) RestartAll() error {
	needed := m.neededCores()
	if err := m.prepareNeededRuntimes(needed); err != nil {
		return err
	}
	var errs []error
	if needed["xray"] {
		if err := m.restartXrayPrepared(); err != nil {
			errs = append(errs, fmt.Errorf("restart xray: %w", err))
		}
	}
	if needed["singbox"] {
		if err := m.restartSingBoxPrepared(); err != nil {
			errs = append(errs, fmt.Errorf("restart sing-box: %w", err))
		}
	}
	if err := errors.Join(errs...); err != nil {
		return err
	}

	m.stopUnusedCoreServices(needed)

	return nil
}

// RuntimeConfigPaths lists the additional files modified during validation and merge.
func (m *Manager) RuntimeConfigPaths() []string {
	m.syncConfiguredPaths()
	needed := m.neededCores()
	var paths []string
	if needed["xray"] {
		paths = append(paths, filepath.Join(m.xray.ConfDir, "02_outbounds.json"), filepath.Join(m.xray.ConfDir, "03_dns.json"))
	}
	if needed["singbox"] {
		for _, name := range []string{"00_outbounds.json", "01_dns.json", "02_route.json"} {
			paths = append(paths, filepath.Join(m.singbox.ConfDir, name))
		}
		paths = append(paths, m.singbox.ConfigFile, protocol.SingBoxStatsConfigPath(m.singbox.ConfDir))
	}
	return paths
}

type managedRuntime struct {
	name, unit, executable string
	restart                func() error
	unitContent            []byte
	active                 bool
}

// RestartManaged validates all configured cores before changing a running service.
// A failed rollout restores the configuration files and touched service units.
func (m *Manager) RestartManaged(restoreConfig func() error) (retErr error) {
	m.mu.Lock()
	defer m.mu.Unlock()
	needed := m.neededCores()
	var attempted []*managedRuntime
	defer func() {
		if retErr == nil {
			return
		}
		if err := restoreConfig(); err != nil {
			retErr = errors.Join(retErr, fmt.Errorf("restore managed configuration: %w", err))
			return // Do not restart using a configuration that could not be restored.
		}
		if len(attempted) > 0 {
			retErr = errors.Join(retErr, m.restoreManagedServices(attempted))
		}
	}()

	runtimes := []managedRuntime{
		{name: "xray", unit: m.xray.ServiceName, executable: m.xray.BinaryPath, restart: m.restartXrayPrepared},
		{name: "singbox", unit: m.singbox.ServiceName, executable: m.singbox.BinaryPath, restart: m.restartSingBoxPrepared},
	}
	for i := range runtimes {
		runtime := &runtimes[i]
		if !needed[runtime.name] {
			continue
		}
		owned, err := managedUnit(runtime.unit, runtime.executable)
		if err != nil {
			return err
		}
		if owned {
			runtime.unitContent, err = os.ReadFile(filepath.Join("/etc/systemd/system", runtime.unit))
			if err != nil {
				return err
			}
			runtime.active, err = m.ServiceRunning(runtime.name)
			if err != nil {
				return err
			}
		}
	}
	if err := m.prepareNeededRuntimes(needed); err != nil {
		return err
	}
	for i := range runtimes {
		runtime := &runtimes[i]
		if !needed[runtime.name] {
			continue
		}
		attempted = append(attempted, runtime)
		if err := runtime.restart(); err != nil {
			return fmt.Errorf("apply %s configuration: %w", runtime.name, err)
		}
	}
	return nil
}

func (m *Manager) restoreManagedServices(runtimes []*managedRuntime) error {
	var errs []error
	for _, runtime := range runtimes {
		unitPath := filepath.Join("/etc/systemd/system", runtime.unit)
		if runtime.unitContent != nil {
			// Never re-enable a pre-migration unit that omits the lease gate.
			if env := m.flowEnvironment(runtime.name); env != "" && !strings.Contains(string(runtime.unitContent), env) {
				runtime.active = false
				errs = append(errs, fmt.Errorf("refusing to restore %s without FlowCore settings", runtime.unit))
				continue
			}
			if err := security.AtomicWrite(unitPath, runtime.unitContent, 0644); err != nil {
				runtime.active = false
				errs = append(errs, fmt.Errorf("restore %s: %w", runtime.unit, err))
			}
			continue
		}
		// A unit created by this attempt must not survive a failed first start.
		if _, err := os.Lstat(unitPath); errors.Is(err, os.ErrNotExist) {
			continue
		}
		if err := stopManagedUnit(runtime.unit, runtime.executable); err != nil {
			errs = append(errs, err)
			continue
		}
		if err := systemctl("disable", runtime.unit); err != nil {
			errs = append(errs, err)
			continue
		}
		if err := os.Remove(unitPath); err != nil {
			errs = append(errs, err)
		}
	}
	if err := systemctl("daemon-reload", ""); err != nil {
		return errors.Join(append(errs, err)...)
	}
	for _, runtime := range runtimes {
		if runtime.unitContent == nil {
			continue
		}
		if runtime.active {
			option, path := "-confdir", m.xray.ConfDir
			if runtime.name == "singbox" {
				option, path = "-c", m.singbox.ConfigFile
			}
			if err := m.verifyFlowUnit(runtime.unit, runtime.executable, option, path, runtime.name); err != nil {
				errs = append(errs, err, stopManagedUnit(runtime.unit, runtime.executable))
				continue
			}
			errs = append(errs, m.restartAndCheck(runtime.unit, runtime.name))
		} else {
			errs = append(errs, stopManagedUnit(runtime.unit, runtime.executable))
		}
	}
	return errors.Join(errs...)
}

func (m *Manager) stopUnusedCoreServices(needed map[string]bool) {
	if !needed["xray"] {
		m.logWarnIfError(m.StopXray(), "停止未使用的 Xray 服务失败")
	}
	if !needed["singbox"] {
		m.logWarnIfError(m.StopSingBox(), "停止未使用的 sing-box 服务失败")
	}
}

func (m *Manager) logWarnIfError(err error, message string) {
	if err != nil {
		m.logWarn(err, message)
	}
}

func (m *Manager) logWarn(err error, msg string) {
	if m.logger != nil {
		m.logger.WithError(err).Warn(msg)
	}
}

func (m *Manager) logError(err error, msg string) {
	if m.logger != nil {
		m.logger.WithError(err).Error(msg)
	}
}

// RestartXray 重启 Xray-core（自动确保 service 文件存在）
func (m *Manager) RestartXray() error {
	if err := m.prepareXrayRuntime(); err != nil {
		return err
	}
	return m.restartXrayPrepared()
}

func (m *Manager) restartXrayPrepared() error {
	if err := m.ensureXrayService(); err != nil {
		return fmt.Errorf("创建 Xray service 失败: %w", err)
	}
	return m.restartAndCheck(m.xray.ServiceName, "xray")
}

// MergeSingBoxConfig 合并 sing-box 配置文件到单一 config.json
func (m *Manager) MergeSingBoxConfig() error {
	m.syncConfiguredPaths()
	if err := protectStoredInbounds(m.singbox.ConfDir, "10_"); err != nil {
		return err
	}
	return m.singbox.MergeConfig()
}

// TestXrayConfig validates the generated Xray config directory before reload
// or restart so a bad write cannot immediately replace the running service.
func (m *Manager) TestXrayConfig() error {
	assets, err := xrayGeoSelection()
	if err != nil {
		return err
	}
	return m.testXrayWithAssets(assets)
}

func (m *Manager) testXrayWithAssets(assets string) error {
	m.syncConfiguredPaths()
	if !fileExists(m.xray.BinaryPath) {
		return fmt.Errorf("xray binary not found: %s", m.xray.BinaryPath)
	}
	ctx, cancel := context.WithTimeout(context.Background(), 15*time.Second)
	defer cancel()
	command := exec.CommandContext(ctx, m.xray.BinaryPath, "test", "-confdir", m.xray.ConfDir)
	if assets != "" {
		command.Env = os.Environ()
		command.Env = slices.DeleteFunc(command.Env, func(v string) bool { return strings.HasPrefix(v, "xray.location.asset=") })
		command.Env = append(command.Env, xrayAssetEnv+assets)
	}
	if err := command.Run(); err != nil {
		return fmt.Errorf("xray config validation failed: %w", err)
	}
	return nil
}

// TestSingBoxConfig validates the merged sing-box config before restart.
func (m *Manager) TestSingBoxConfig() error {
	m.syncConfiguredPaths()
	if !fileExists(m.singbox.BinaryPath) {
		return fmt.Errorf("sing-box binary not found: %s", m.singbox.BinaryPath)
	}
	if !fileExists(m.singbox.ConfigFile) {
		return fmt.Errorf("sing-box config file not found: %s", m.singbox.ConfigFile)
	}
	ctx, cancel := context.WithTimeout(context.Background(), 15*time.Second)
	defer cancel()
	if err := exec.CommandContext(ctx, m.singbox.BinaryPath, "check", "-c", m.singbox.ConfigFile).Run(); err != nil {
		return fmt.Errorf("sing-box config validation failed: %w", err)
	}
	return nil
}

// RestartSingBox 重启 sing-box（自动确保 service 文件存在）
func (m *Manager) RestartSingBox() error {
	if err := m.prepareSingBoxRuntime(); err != nil {
		return err
	}
	return m.restartSingBoxPrepared()
}

func (m *Manager) restartSingBoxPrepared() error {
	if err := m.ensureSingBoxService(); err != nil {
		return fmt.Errorf("创建 sing-box service 失败: %w", err)
	}
	return m.restartAndCheck(m.singbox.ServiceName, "singbox")
}

func (m *Manager) syncConfiguredPaths() {
	if m.config == nil {
		return
	}
	if confDir := strings.TrimSpace(m.config.Paths.XrayConf); confDir != "" {
		m.xray.ConfDir = confDir
	}
	if confDir := strings.TrimSpace(m.config.Paths.SingBoxConf); confDir != "" {
		m.singbox.ConfDir = confDir
		m.singbox.ConfigFile = singBoxConfigFileForConfDir(confDir)
	}
}

// InstallSnapshotPaths lists the actual files and directories an install can replace.
func (m *Manager) InstallSnapshotPaths() ([]string, error) {
	m.syncConfiguredPaths()
	var paths []string
	for _, dir := range []string{m.xray.ConfDir, m.singbox.ConfDir} {
		resolved, err := filepath.EvalSymlinks(dir)
		if err == nil {
			dir = resolved
		} else if !errors.Is(err, os.ErrNotExist) {
			return nil, fmt.Errorf("resolve configuration directory %s: %w", dir, err)
		}
		paths = append(paths, dir)
	}
	// The merge replaces this file, so snapshot any symlink itself.
	return append(paths, m.singbox.ConfigFile), nil
}

// ProtectStoredInbounds also fixes modes from releases that wrote 0644, before
// a menu transaction snapshots them. Custom files outside these names are untouched.
func (m *Manager) ProtectStoredInbounds() error {
	m.syncConfiguredPaths()
	return errors.Join(protectStoredInbounds(m.xray.ConfDir, "05_"), protectStoredInbounds(m.singbox.ConfDir, "10_"))
}

func protectStoredInbounds(dir, prefix string) error {
	entries, err := os.ReadDir(dir)
	if errors.Is(err, os.ErrNotExist) {
		return nil
	}
	if err != nil {
		return err
	}
	for _, entry := range entries {
		if !strings.HasPrefix(entry.Name(), prefix) || !strings.HasSuffix(entry.Name(), "_inbounds.json") {
			continue
		}
		path := filepath.Join(dir, entry.Name())
		file, err := os.OpenFile(path, os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
		if err != nil {
			return fmt.Errorf("open managed inbound %s: %w", path, err)
		}
		info, err := file.Stat()
		if err == nil {
			switch {
			case !info.Mode().IsRegular():
				err = errors.New("managed inbound must be a regular file")
			case info.Mode().Perm() != 0600:
				if info.Sys().(*syscall.Stat_t).Nlink != 1 {
					err = errors.New("managed inbound must not have additional hard links")
				} else if err = file.Chmod(0600); err == nil {
					err = file.Sync()
				}
			}
		}
		if err := errors.Join(err, file.Close()); err != nil {
			return fmt.Errorf("protect managed inbound %s: %w", path, err)
		}
	}
	return nil
}

func singBoxConfigFileForConfDir(confDir string) string {
	confDir = strings.TrimSpace(confDir)
	if confDir == "" {
		confDir = "/etc/vasmax/sing-box/conf/config/"
	}
	clean := filepath.Clean(confDir)
	return filepath.Join(filepath.Dir(clean), "config.json")
}

func (m *Manager) restartAndCheck(unit, core string) error {
	if err := systemctl("restart", unit); err != nil {
		return err
	}
	running, err := m.ServiceRunning(core)
	if err != nil {
		return err
	}
	if !running {
		return fmt.Errorf("%s is not active after restart", unit)
	}
	return nil
}

// ServiceRunning distinguishes a stopped unit from an unavailable service manager.
func (m *Manager) ServiceRunning(core string) (bool, error) {
	var service string
	switch core {
	case "xray":
		service = m.xray.ServiceName
	case "singbox":
		service = m.singbox.ServiceName
	default:
		return false, fmt.Errorf("unknown core %q", core)
	}
	if service == "" {
		return false, fmt.Errorf("core service name is empty")
	}
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	output, err := exec.CommandContext(ctx, "systemctl", "show", "--property=ActiveState", "--value", service).Output()
	if err != nil {
		return false, fmt.Errorf("cannot read core service state: %w", err)
	}
	switch strings.TrimSpace(string(output)) {
	case "active":
		return true, nil
	case "inactive", "failed":
		return false, nil
	default:
		return false, fmt.Errorf("core service is in a transitional or unknown state")
	}
}

// TrafficEpoch returns the systemd invocation of the running managed core.
func (m *Manager) TrafficEpoch(core string) (string, error) {
	var unit, binary string
	switch core {
	case "xray":
		unit, binary = m.xray.ServiceName, m.xray.BinaryPath
	case "singbox":
		unit, binary = m.singbox.ServiceName, m.singbox.BinaryPath
	default:
		return "", fmt.Errorf("unknown core")
	}
	owned, err := managedUnit(unit, binary)
	if err != nil || !owned {
		return "", err
	}

	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	output, err := exec.CommandContext(ctx, "systemctl", "show", "--property=ActiveState", "--property=InvocationID", unit).Output()
	if err != nil {
		return "", err
	}
	var state, invocation string
	for _, line := range strings.Split(string(output), "\n") {
		switch key, value, _ := strings.Cut(line, "="); key {
		case "ActiveState":
			state = value
		case "InvocationID":
			invocation = value
		}
	}
	switch state {
	case "inactive", "failed":
		return "", nil
	case "active":
		if len(invocation) == 32 && strings.Trim(invocation, "0123456789abcdef") == "" && strings.Trim(invocation, "0") != "" {
			return invocation, nil
		}
	}
	return "", fmt.Errorf("could not determine the active core invocation")
}

// GetStatus 获取核心运行状态
func (m *Manager) GetStatus() map[string]CoreStatus {
	status := make(map[string]CoreStatus)

	xrayStatus := CoreStatus{Installed: fileExists(m.xray.BinaryPath)}
	if xrayStatus.Installed {
		xrayStatus.Version, _ = m.xray.GetVersion()
		xrayStatus.Running = isServiceRunning(m.xray.ServiceName)
	}
	status["xray"] = xrayStatus

	singboxStatus := CoreStatus{Installed: fileExists(m.singbox.BinaryPath)}
	if singboxStatus.Installed {
		singboxStatus.Version, _ = m.singbox.GetVersion()
		singboxStatus.Running = isServiceRunning(m.singbox.ServiceName)
	}
	status["singbox"] = singboxStatus

	return status
}

func (m *Manager) installXray(ctx context.Context, installUnit bool) error {
	if _, err := managedUnit(m.xray.ServiceName, m.xray.BinaryPath); err != nil {
		return err
	}
	// 下载 Xray-core zip 包到临时文件
	zipPath := m.xray.BinaryPath + ".zip"
	asset, err := officialReleaseAsset(ctx, "XTLS/Xray-core", func(string) string {
		arch := runtime.GOARCH
		switch arch {
		case "amd64":
			arch = "64"
		case "arm64":
			arch = "arm64-v8a"
		}
		return "Xray-linux-" + arch + ".zip"
	})
	if err != nil {
		return err
	}
	asset.DestPath = zipPath
	if err := downloader.DownloadOne(ctx, asset); err != nil {
		return err
	}
	defer os.Remove(zipPath)

	// 解压 zip 包，提取 xray 二进制
	if err := extractFromZip(zipPath, "xray", m.xray.BinaryPath); err != nil {
		return fmt.Errorf("解压 Xray 失败: %w", err)
	}

	// A binary-only update must preserve the existing service and configuration.
	if !installUnit {
		return nil
	}
	// 创建配置目录
	if err := os.MkdirAll(m.xray.ConfDir, 0755); err != nil {
		return err
	}

	// 安装 systemd service 文件
	return m.installXrayService()
}

// installXrayService 创建 Xray systemd service 文件
func (m *Manager) installXrayService() error {
	m.syncConfiguredPaths()
	return m.writeSystemdService("/etc/systemd/system/"+m.xray.ServiceName, m.xray.ServiceName, m.xray.BinaryPath, m.xrayServiceContent())
}

func (m *Manager) ensureXrayService() error {
	m.syncConfiguredPaths()
	if err := m.ensureSystemdService("/etc/systemd/system/"+m.xray.ServiceName, m.xray.ServiceName, m.xray.BinaryPath, m.xrayServiceContent()); err != nil {
		return err
	}
	return m.verifyFlowUnit(m.xray.ServiceName, m.xray.BinaryPath, "-confdir", m.xray.ConfDir, "xray")
}

func (m *Manager) prepareFlowDirectory(coreName string) error {
	dir := filepath.Dir(flowcontrol.Path(coreName))
	if m.config == nil || m.config.NodeHeartbeat == nil || !m.config.NodeHeartbeat.FlowControl {
		// A configuration rollback must not start a formerly managed core without its lease gate.
		for _, name := range []string{"journal.wal", "journal.wal.lock"} {
			if _, err := os.Lstat(filepath.Join(dir, name)); err == nil {
				return fmt.Errorf("refusing to disable FlowControl for %s with an existing journal or lock", coreName)
			} else if !errors.Is(err, os.ErrNotExist) {
				return err
			}
		}
		return nil
	}
	if m.config.Standalone {
		return errors.New("FlowControl requires a managed node")
	}
	if err := os.MkdirAll(dir, 0700); err != nil {
		return err
	}
	info, err := os.Lstat(dir)
	if err != nil || !info.IsDir() || info.Mode().Perm() != 0700 {
		return fmt.Errorf("flow directory must have mode 0700: %s", dir)
	}
	stat, ok := info.Sys().(*syscall.Stat_t)
	if !ok || int(stat.Uid) != os.Geteuid() {
		return fmt.Errorf("flow directory must belong to service account")
	}
	return nil
}

// VerifyManagedFlowCore checks the local install before requesting credentials.
func (m *Manager) VerifyManagedFlowCore(coreName string) error {
	if err := m.prepareFlowDirectory(coreName); err != nil {
		return err
	}
	switch coreName {
	case "xray":
		return m.verifyFlowBinary(coreName, m.xray.BinaryPath)
	case "singbox":
		return m.verifyFlowBinary(coreName, m.singbox.BinaryPath)
	default:
		return fmt.Errorf("unsupported managed core: %s", coreName)
	}
}

// verifyFlowBinary pins the administrator-approved core before it can run.
func (m *Manager) verifyFlowBinary(coreName, binary string) error {
	if m.config == nil || m.config.NodeHeartbeat == nil || !m.config.NodeHeartbeat.FlowControl {
		return nil
	}
	manifest := filepath.Join(filepath.Dir(flowcontrol.Path(coreName)), "binary.sha256")
	info, err := os.Lstat(manifest)
	if err != nil || !info.Mode().IsRegular() || info.Mode().Perm() != 0600 || info.Size() != 65 {
		return errors.New("patched core hash file is missing or not private")
	}
	stat, ok := info.Sys().(*syscall.Stat_t)
	if !ok || int(stat.Uid) != os.Geteuid() {
		return errors.New("patched core hash file has wrong owner")
	}
	expected, err := os.ReadFile(manifest)
	if err != nil || len(expected) != 65 || expected[64] != '\n' {
		return errors.New("invalid patched core hash")
	}
	decoded, err := hex.DecodeString(string(expected[:64]))
	if err != nil || hex.EncodeToString(decoded) != string(expected[:64]) {
		return errors.New("invalid patched core hash")
	}
	file, err := os.OpenFile(binary, os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
	if err != nil {
		return err
	}
	defer file.Close()
	binaryInfo, err := file.Stat()
	if err != nil {
		return err
	}
	binaryOwner, ok := binaryInfo.Sys().(*syscall.Stat_t)
	if !ok || int(binaryOwner.Uid) != os.Geteuid() || !binaryInfo.Mode().IsRegular() || binaryInfo.Mode().Perm()&0o022 != 0 || binaryInfo.Size() <= 0 || binaryInfo.Size() > maxExtractedCoreSize {
		return errors.New("patched core must be a regular binary owned and writable only by the service account")
	}
	h := sha256.New()
	if _, err := io.Copy(h, file); err != nil {
		return err
	}
	if !hmac.Equal(h.Sum(nil), decoded) {
		return errors.New("patched core binary hash mismatch")
	}
	return nil
}

func (m *Manager) flowEnvironment(coreName string) string {
	if m.config == nil || m.config.NodeHeartbeat == nil || !m.config.NodeHeartbeat.FlowControl {
		return ""
	}
	dir := filepath.Dir(flowcontrol.Path(coreName))
	return fmt.Sprintf("Environment=VASMAX_FLOW_SOCKET=%s\nEnvironment=VASMAX_FLOW_WAL=%s\n", flowcontrol.Path(coreName), filepath.Join(dir, "journal.wal"))
}

func (m *Manager) xrayServiceContent() string {
	return fmt.Sprintf(`[Unit]
Description=Xray Service
Documentation=https://xtls.github.io
After=network.target nss-lookup.target
StartLimitIntervalSec=60
StartLimitBurst=5

[Service]
Type=simple
ExecStart=%s run -confdir %s
EnvironmentFile=-%s
%sUMask=0027
NoNewPrivileges=yes
Restart=on-failure
RestartPreventExitStatus=23
RestartSec=10
LimitNPROC=10000
LimitNOFILE=1000000

[Install]
WantedBy=multi-user.target
`, unitArgument(m.xray.BinaryPath), unitArgument(m.xray.ConfDir), xrayGeoEnv, m.flowEnvironment("xray"))
}

func (m *Manager) installSingBox(ctx context.Context, installUnit bool) error {
	if _, err := managedUnit(m.singbox.ServiceName, m.singbox.BinaryPath); err != nil {
		return err
	}
	// 下载 sing-box tar.gz 包到临时文件
	tgzPath := m.singbox.BinaryPath + ".tar.gz"
	asset, err := officialReleaseAsset(ctx, "SagerNet/sing-box", func(tag string) string {
		return "sing-box-" + strings.TrimPrefix(tag, "v") + "-linux-" + runtime.GOARCH + ".tar.gz"
	})
	if err != nil {
		return err
	}
	asset.DestPath = tgzPath
	if err := downloader.DownloadOne(ctx, asset); err != nil {
		return err
	}
	defer os.Remove(tgzPath)

	// 解压 tar.gz 包，提取 sing-box 二进制
	if err := extractFromTarGz(tgzPath, "sing-box", m.singbox.BinaryPath); err != nil {
		return fmt.Errorf("解压 sing-box 失败: %w", err)
	}

	// A binary-only update must preserve the existing service and configuration.
	if !installUnit {
		return nil
	}
	// 创建配置目录
	if err := os.MkdirAll(m.singbox.ConfDir, 0755); err != nil {
		return err
	}

	// 安装 systemd service 文件
	return m.installSingBoxService()
}

// installSingBoxService 创建 sing-box systemd service 文件
func (m *Manager) installSingBoxService() error {
	m.syncConfiguredPaths()
	return m.writeSystemdService("/etc/systemd/system/"+m.singbox.ServiceName, m.singbox.ServiceName, m.singbox.BinaryPath, m.singBoxServiceContent())
}

func (m *Manager) ensureSingBoxService() error {
	m.syncConfiguredPaths()
	if err := m.ensureSystemdService("/etc/systemd/system/"+m.singbox.ServiceName, m.singbox.ServiceName, m.singbox.BinaryPath, m.singBoxServiceContent()); err != nil {
		return err
	}
	return m.verifyFlowUnit(m.singbox.ServiceName, m.singbox.BinaryPath, "-c", m.singbox.ConfigFile, "singbox")
}

func (m *Manager) singBoxServiceContent() string {
	return fmt.Sprintf(`[Unit]
Description=sing-box Service
Documentation=https://sing-box.sagernet.org
After=network.target nss-lookup.target
StartLimitIntervalSec=60
StartLimitBurst=5

[Service]
Type=simple
ExecStart=%s run -c %s
%sUMask=0027
NoNewPrivileges=yes
Restart=on-failure
RestartPreventExitStatus=23
RestartSec=10
LimitNPROC=10000
LimitNOFILE=1000000

[Install]
WantedBy=multi-user.target
`, unitArgument(m.singbox.BinaryPath), unitArgument(m.singbox.ConfigFile), m.flowEnvironment("singbox"))
}

func (m *Manager) ensureSystemdService(servicePath, serviceName, binaryPath, content string) error {
	current, err := os.ReadFile(servicePath)
	if err == nil && string(current) == content {
		owned, err := managedUnit(serviceName, binaryPath)
		if err != nil {
			return err
		}
		if owned {
			return nil
		}
		return systemctl("daemon-reload", "")
	}
	if err != nil && !errors.Is(err, os.ErrNotExist) {
		return fmt.Errorf("读取 service 文件失败: %w", err)
	}
	return m.writeSystemdService(servicePath, serviceName, binaryPath, content)
}

func (m *Manager) writeSystemdService(servicePath, serviceName, binaryPath, content string) error {
	owned, err := managedUnit(serviceName, binaryPath)
	if err != nil {
		return err
	}
	if err := security.AtomicWrite(servicePath, []byte(content), 0644); err != nil {
		return fmt.Errorf("创建 service 文件失败: %w", err)
	}

	if err := systemctl("daemon-reload", ""); err != nil {
		return fmt.Errorf("reload systemd service definition: %w", err)
	}
	if !owned {
		if err := coreCommandRun("systemctl", "enable", serviceName); err != nil {
			return fmt.Errorf("enable systemd service %s: %w", serviceName, err)
		}
	}

	return nil
}

func (m *Manager) verifyFlowUnit(service, binary, option, path, coreName string) error {
	if m.config == nil || m.config.NodeHeartbeat == nil || !m.config.NodeHeartbeat.FlowControl {
		return nil
	}
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	data, err := exec.CommandContext(ctx, "systemctl", "show", "--property=ExecStart,Environment,EnvironmentFiles,UnsetEnvironment,NeedDaemonReload", service).Output()
	if err != nil {
		return fmt.Errorf("inspect effective systemd unit %s: %w", service, err)
	}
	settings := make(map[string]string)
	for _, line := range strings.Split(string(data), "\n") {
		if key, value, ok := strings.Cut(line, "="); ok {
			settings[key] = value
		}
	}
	environmentFile := ""
	if coreName == "xray" {
		environmentFile = xrayGeoEnv + " (ignore_errors=yes)"
		if _, err := readGeoSelection(xrayGeoEnv, false); err != nil {
			return err
		}
	}
	if settings["NeedDaemonReload"] != "no" || settings["EnvironmentFiles"] != environmentFile || settings["UnsetEnvironment"] != "" {
		return fmt.Errorf("systemd unit %s has unapplied settings or environment overrides", service)
	}
	expectedArgs := binary + " run " + option + " " + path
	_, effective, _ := strings.Cut(settings["ExecStart"], "argv[]=")
	args, _, found := strings.Cut(effective, " ;")
	if !found || (args != expectedArgs && args != binary+" run "+option+" "+fmt.Sprintf("%q", path)) {
		return fmt.Errorf("systemd unit %s does not start the expected flow core configuration", service)
	}
	socket := flowcontrol.Path(coreName)
	environment := strings.Fields(settings["Environment"])
	if !slices.Contains(environment, "VASMAX_FLOW_SOCKET="+socket) ||
		!slices.Contains(environment, "VASMAX_FLOW_WAL="+filepath.Join(filepath.Dir(socket), "journal.wal")) {
		return fmt.Errorf("systemd unit %s does not enable the flow control socket and journal", service)
	}
	return nil
}

func unitArgument(value string) string {
	return fmt.Sprintf("%q", strings.NewReplacer("%", "%%", "$", "$$").Replace(value))
}

func managedUnit(service, binary string) (bool, error) {
	ctx, cancel := context.WithTimeout(context.Background(), 5*time.Second)
	defer cancel()
	out, err := exec.CommandContext(ctx, "systemctl", "show", "--property=FragmentPath", "--value", service).Output()
	if err != nil {
		return false, fmt.Errorf("identify systemd unit %s: %w", service, err)
	}
	path := strings.TrimSpace(string(out))
	expectedPath := filepath.Join("/etc/systemd/system", service)
	if path == "" {
		if _, err := os.Lstat(expectedPath); !errors.Is(err, os.ErrNotExist) {
			return false, fmt.Errorf("cannot verify on-disk systemd unit %s", service)
		}
		return false, nil
	}
	if path != expectedPath {
		return false, fmt.Errorf("systemd unit %s belongs to another installation", service)
	}
	info, err := os.Lstat(path)
	if err != nil || !info.Mode().IsRegular() {
		return false, fmt.Errorf("invalid systemd unit path for %s", service)
	}
	owner, ok := info.Sys().(*syscall.Stat_t)
	if !ok || owner.Uid != 0 || info.Mode().Perm()&0o022 != 0 {
		return false, fmt.Errorf("systemd unit %s must be owned and writable only by root", service)
	}
	content, err := os.ReadFile(path)
	if err != nil {
		return false, err
	}
	for _, line := range strings.Split(string(content), "\n") {
		if strings.HasPrefix(line, "ExecStart="+binary+" run ") ||
			strings.HasPrefix(line, "ExecStart="+unitArgument(binary)+" run ") {
			command, err := exec.CommandContext(ctx, "systemctl", "show", "--property=ExecStart", "--value", service).Output()
			if err != nil || !strings.Contains(string(command), "path="+binary+" ;") {
				return false, fmt.Errorf("systemd unit %s effective command does not use the VasmaX binary", service)
			}
			return true, nil
		}
	}
	return false, fmt.Errorf("systemd unit %s does not use the VasmaX binary", service)
}

func stopManagedUnit(service, binary string) error {
	owned, err := managedUnit(service, binary)
	if err != nil || !owned {
		return err
	}
	return systemctl("stop", service)
}

// 辅助函数

func systemctl(action, service string) error {
	if service == "" {
		return coreCommandRun("systemctl", action)
	}
	return coreCommandRun("systemctl", action, service)
}

func isServiceRunning(service string) bool {
	return coreCommandRun("systemctl", "is-active", "--quiet", service) == nil
}

func fileExists(path string) bool {
	_, err := os.Stat(path)
	return err == nil
}

func backupFile(path string) error {
	info, err := os.Lstat(path)
	if err != nil {
		return err
	}
	if !info.Mode().IsRegular() || info.Mode().Perm()&0100 == 0 || info.Size() == 0 || info.Size() > maxExtractedCoreSize {
		return fmt.Errorf("二进制不可备份: %s", path)
	}
	data, err := os.ReadFile(path)
	if err != nil {
		return err
	}
	return security.AtomicWrite(path+".bak", data, 0600)
}

func restoreFile(path string) error {
	bakPath := path + ".bak"
	info, err := os.Lstat(bakPath)
	if err != nil {
		return fmt.Errorf("读取核心备份: %w", err)
	}
	if !info.Mode().IsRegular() || info.Size() == 0 || info.Size() > maxExtractedCoreSize {
		return fmt.Errorf("无效的核心备份: %s", bakPath)
	}
	data, err := os.ReadFile(bakPath)
	if err != nil {
		return err
	}
	return security.AtomicWrite(path, data, 0755)
}

// extractFromZip 从 zip 包中提取指定文件名的文件
const maxExtractedCoreSize = 256 << 20

func extractFromZip(zipPath, targetName, destPath string) error {
	r, err := zip.OpenReader(zipPath)
	if err != nil {
		return fmt.Errorf("打开 zip 失败: %w", err)
	}
	defer r.Close()

	for _, f := range r.File {
		name := filepath.Base(f.Name)
		if name != targetName || !f.Mode().IsRegular() {
			continue
		}
		if f.UncompressedSize64 > maxExtractedCoreSize {
			return errors.New("Xray binary exceeds the extraction size limit")
		}

		rc, err := f.Open()
		if err != nil {
			return fmt.Errorf("读取 zip 条目失败: %w", err)
		}

		copyErr := copyReaderAtomic(rc, destPath)
		rc.Close()

		if copyErr != nil {
			return fmt.Errorf("写入目标文件失败: %w", copyErr)
		}
		return nil
	}

	return fmt.Errorf("zip 包中未找到 %s", targetName)
}

// extractFromTarGz 从 tar.gz 包中提取指定文件名的文件
func extractFromTarGz(tgzPath, targetName, destPath string) error {
	f, err := os.Open(tgzPath)
	if err != nil {
		return fmt.Errorf("打开 tar.gz 失败: %w", err)
	}
	defer f.Close()

	gz, err := gzip.NewReader(f)
	if err != nil {
		return fmt.Errorf("解压 gzip 失败: %w", err)
	}
	defer gz.Close()

	tr := tar.NewReader(gz)
	for {
		hdr, err := tr.Next()
		if err == io.EOF {
			break
		}
		if err != nil {
			return fmt.Errorf("读取 tar 条目失败: %w", err)
		}

		name := filepath.Base(hdr.Name)
		if name != targetName || hdr.Typeflag != tar.TypeReg {
			continue
		}
		if hdr.Size > maxExtractedCoreSize {
			return errors.New("sing-box binary exceeds the extraction size limit")
		}

		if copyErr := copyReaderAtomic(tr, destPath); copyErr != nil {
			return fmt.Errorf("写入目标文件失败: %w", copyErr)
		}
		return nil
	}

	return fmt.Errorf("tar.gz 包中未找到 %s", targetName)
}

func copyReaderAtomic(r io.Reader, destPath string) error {
	if err := os.MkdirAll(filepath.Dir(destPath), 0755); err != nil {
		return fmt.Errorf("创建目标目录失败: %w", err)
	}
	tmp, err := os.CreateTemp(filepath.Dir(destPath), ".extract-*")
	if err != nil {
		return fmt.Errorf("创建临时文件失败: %w", err)
	}
	tmpPath := tmp.Name()
	defer os.Remove(tmpPath)

	n, copyErr := io.Copy(tmp, io.LimitReader(r, maxExtractedCoreSize+1))
	if copyErr != nil {
		_ = tmp.Close()
		return copyErr
	}
	if n == 0 || n > maxExtractedCoreSize {
		_ = tmp.Close()
		return errors.New("core binary is empty or exceeds the extraction size limit")
	}
	if err := tmp.Chmod(0755); err != nil {
		_ = tmp.Close()
		return fmt.Errorf("设置核心文件权限: %w", err)
	}
	if err := errors.Join(tmp.Sync(), tmp.Close()); err != nil {
		return err
	}
	if err := os.Rename(tmpPath, destPath); err != nil {
		return fmt.Errorf("替换目标文件失败: %w", err)
	}
	return nil
}
