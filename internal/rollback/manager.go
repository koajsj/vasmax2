package rollback

import (
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"syscall"
	"time"
	"vasmax/internal/security"

	"github.com/sirupsen/logrus"
)

// Snapshot 安装前状态快照
type Snapshot struct {
	directory     string
	lock          *os.File
	Timestamp     time.Time         `json:"timestamp"`
	CoreVersions  map[string]string `json:"core_versions"`            // {"xray": "1.8.x", "singbox": "1.x.x"}
	CoreBackups   []CoreBackup      `json:"core_backups,omitempty"`   // 新版核心二进制快照
	ConfigBackups []BackupItem      `json:"config_backups,omitempty"` // 新版配置备份清单
	LocalRoster   *BackupItem       `json:"local_roster,omitempty"`
	ConfigFiles   []string          `json:"config_files,omitempty"`   // 旧版兼容字段，不再用于新快照命名
	Services      []string          `json:"services"`                 // 需要恢复的 systemd 服务
	ServiceStates []ServiceState    `json:"service_states,omitempty"` // 新版服务状态快照
}

// BackupItem records one file or directory captured in an install snapshot.
type BackupItem struct {
	Path       string `json:"path"`
	BackupPath string `json:"backup_path"`
	IsDir      bool   `json:"is_dir"`
	Existed    bool   `json:"existed"`
	Mode       uint32 `json:"mode,omitempty"`
}

// CoreBackup records whether a proxy core binary existed before the install.
type CoreBackup struct {
	Name       string `json:"name"`
	BinaryPath string `json:"binary_path"`
	BackupPath string `json:"backup_path,omitempty"`
	Existed    bool   `json:"existed"`
}

// ServiceState records the systemd unit state before the install.
type ServiceState struct {
	Name        string `json:"name"`
	ServicePath string `json:"service_path"`
	BackupPath  string `json:"backup_path,omitempty"`
	Existed     bool   `json:"existed"`
	Enabled     bool   `json:"enabled"`
	Active      bool   `json:"active"`
}

// Manager 回滚管理器
type Manager struct {
	snapshotDir string // 快照存储目录
	logger      *logrus.Logger
}

type coreSnapshotTarget struct {
	name       string
	binaryPath string
}

type serviceSnapshotTarget struct {
	name        string
	servicePath string
}

type configSnapshotTarget struct {
	name string
	path string
}

var (
	coreSnapshotTargets = []coreSnapshotTarget{
		{name: "xray", binaryPath: "/usr/local/xray-core/xray"},
		{name: "singbox", binaryPath: "/usr/local/sing-box/sing-box"},
	}
	serviceSnapshotTargets = []serviceSnapshotTarget{
		{name: "xray.service", servicePath: "/etc/systemd/system/xray.service"},
		{name: "sing-box.service", servicePath: "/etc/systemd/system/sing-box.service"},
	}
	configSnapshotTargets = []configSnapshotTarget{
		{name: "config.yaml", path: "/etc/vasmax/config.yaml"},
		{name: "nginx_conf.d", path: "/etc/nginx/conf.d/"},
		{name: "tls", path: "/etc/vasmax/tls/"},
	}
	rollbackCommandRun = func(name string, args ...string) error {
		return exec.Command(name, args...).Run()
	}
	rollbackCommandOutput = func(name string, args ...string) ([]byte, error) {
		return exec.Command(name, args...).Output()
	}
)

// NewManager 创建回滚管理器
func NewManager(snapshotDir string, logger *logrus.Logger) *Manager {
	return &Manager{
		snapshotDir: snapshotDir,
		logger:      logger,
	}
}

// CreateSnapshot captures the local roster only when the caller holds its
// write lock and may create an initial account.
func (m *Manager) CreateSnapshot(rosterPath string, extraPaths ...string) (*Snapshot, error) {
	if err := privateDirectory(m.snapshotDir); err != nil {
		return nil, err
	}
	lock, err := lockSnapshots(m.snapshotDir)
	if err != nil {
		return nil, err
	}
	complete := false
	var directory string
	defer func() {
		if !complete {
			if directory != "" {
				if err := os.RemoveAll(directory); err != nil {
					m.logErrorf(err, "无法清理未完成的安装快照")
				}
			}
			lock.Close()
		}
	}()

	directory, err = os.MkdirTemp(m.snapshotDir, "install-")
	if err != nil {
		return nil, fmt.Errorf("创建独立快照目录: %w", err)
	}

	snap := &Snapshot{
		directory:     directory,
		lock:          lock,
		Timestamp:     time.Now(),
		CoreVersions:  make(map[string]string),
		CoreBackups:   make([]CoreBackup, 0, len(coreSnapshotTargets)),
		ConfigBackups: make([]BackupItem, 0),
		ConfigFiles:   make([]string, 0),
		Services:      make([]string, 0),
		ServiceStates: make([]ServiceState, 0, len(serviceSnapshotTargets)),
	}

	for _, target := range coreSnapshotTargets {
		item, err := snapshotCore(directory, target)
		if err != nil {
			return nil, err
		}
		snap.CoreBackups = append(snap.CoreBackups, item)
		if output, err := rollbackCommandOutput(target.binaryPath, "version"); err == nil {
			ver := strings.TrimSpace(string(output))
			if len(ver) > 50 {
				ver = ver[:50]
			}
			snap.CoreVersions[target.name] = ver
		}
	}

	if rosterPath != "" {
		item := BackupItem{Path: rosterPath, BackupPath: filepath.Join(directory, "local-users.json.bak")}
		if err := captureBackup(&item); err != nil {
			return nil, err
		}
		snap.LocalRoster = &item
	}
	for _, item := range snapshotItems(directory, extraPaths...) {
		if rel, err := filepath.Rel(item.Path, directory); err == nil &&
			rel != ".." && !strings.HasPrefix(rel, ".."+string(filepath.Separator)) {
			return nil, fmt.Errorf("配置路径 %s 包含安装快照目录", item.Path)
		}
		if err := captureBackup(&item); err != nil {
			return nil, err
		}
		snap.ConfigBackups = append(snap.ConfigBackups, item)
		snap.ConfigFiles = append(snap.ConfigFiles, item.Path)
	}

	// 记录需要恢复的服务
	for _, target := range serviceSnapshotTargets {
		state, err := snapshotService(directory, target)
		if err != nil {
			return nil, err
		}
		snap.ServiceStates = append(snap.ServiceStates, state)
		if state.Active {
			snap.Services = append(snap.Services, state.Name)
		}
	}
	snapFile := filepath.Join(directory, "snapshot.json")
	if err := security.AtomicWriteJSON(snapFile, snap, 0600); err != nil {
		return nil, fmt.Errorf("保存快照元数据失败: %w", err)
	}

	if err := syncDirectory(directory); err != nil {
		return nil, err
	}
	if err := syncDirectory(m.snapshotDir); err != nil {
		return nil, err
	}
	if err := syncDirectory(filepath.Dir(m.snapshotDir)); err != nil {
		return nil, err
	}
	complete = true
	m.logInfo("安装快照已创建")
	return snap, nil
}

// Rollback 恢复备份配置、核心二进制、重启服务
func (m *Manager) Rollback(snap *Snapshot) error {
	defer snap.lock.Close()
	var errs []error
	services := snap.Services
	if len(snap.ServiceStates) > 0 {
		services = make([]string, 0, len(snap.ServiceStates))
		for _, state := range snap.ServiceStates {
			services = append(services, state.Name)
		}
	}
	if err := stopRollbackServices(services); err != nil {
		return fmt.Errorf("回滚前无法停止核心服务，保留当前配置、本地账号和快照 %s: %w", snap.directory, err)
	}

	// Restore all files and unit enablement before starting any service.
	for _, item := range snap.ConfigBackups {
		if err := restoreBackupItem(item); err != nil {
			m.logErrorf(err, "恢复 %s 失败", item.Path)
			errs = append(errs, err)
		}
	}

	// 恢复核心二进制
	if len(snap.CoreBackups) > 0 {
		for _, item := range snap.CoreBackups {
			if err := restoreCoreBackup(item); err != nil {
				m.logErrorf(err, "恢复 %s 二进制失败", item.Name)
				errs = append(errs, err)
			}
		}
	} else {
		for core := range snap.CoreVersions {
			var binPath string
			switch core {
			case "xray":
				binPath = "/usr/local/xray-core/xray"
			case "singbox":
				binPath = "/usr/local/sing-box/sing-box"
			}
			bakPath := binPath + ".bak"
			if _, err := os.Stat(bakPath); err == nil {
				if err := os.Rename(bakPath, binPath); err != nil {
					m.logErrorf(err, "恢复 %s 二进制失败", core)
					errs = append(errs, err)
				}
			}
		}
	}

	if len(snap.ServiceStates) > 0 {
		for _, state := range snap.ServiceStates {
			if err := restoreServiceUnit(state); err != nil {
				errs = append(errs, fmt.Errorf("恢复 %s 服务文件: %w", state.Name, err))
			}
		}
		if err := rollbackCommandRun("systemctl", "daemon-reload"); err != nil {
			errs = append(errs, fmt.Errorf("daemon-reload: %w", err))
		}
		if len(errs) == 0 {
			for _, state := range snap.ServiceStates {
				var action string
				if state.Enabled {
					action = "enable"
				} else if state.Existed {
					action = "disable"
				}
				if action != "" {
					if err := rollbackCommandRun("systemctl", action, state.Name); err != nil {
						errs = append(errs, fmt.Errorf("%s %s: %w", action, state.Name, err))
					}
				}
			}
		}
	}

	if err := errors.Join(errs...); err != nil {
		m.logError("回滚部分失败，请检查日志并手动恢复")
		return fmt.Errorf("回滚部分失败，保留当前本地账号和快照 %s: %w", snap.directory, err)
	}

	// Retain the installed account while any active or partially restored core
	// could still reference it. The caller holds the roster mutation lock.
	if snap.LocalRoster != nil {
		if err := restoreBackupItem(*snap.LocalRoster); err != nil {
			return fmt.Errorf("恢复本地账号失败，保留快照 %s: %w", snap.directory, err)
		}
	}

	if len(snap.Services) > 0 {
		args := append([]string{"start"}, snap.Services...)
		if err := rollbackCommandRun("systemctl", args...); err != nil {
			return errors.Join(fmt.Errorf("恢复核心服务运行状态失败: %w", err), stopRollbackServices(snap.Services))
		}
	}
	m.logInfo("回滚完成")
	return nil
}

// CleanSnapshot 安装成功后清理快照
func (m *Manager) CleanSnapshot(snap *Snapshot) error {
	defer snap.lock.Close()
	if err := os.RemoveAll(snap.directory); err != nil {
		return err
	}
	if err := syncDirectory(m.snapshotDir); err != nil {
		return err
	}
	m.logInfo("快照已清理")
	return nil
}

func lockSnapshots(dir string) (*os.File, error) {
	file, err := os.OpenFile(filepath.Join(dir, "lock"), os.O_CREATE|os.O_WRONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0600)
	if err != nil {
		return nil, err
	}
	info, err := file.Stat()
	if err == nil && !info.Mode().IsRegular() {
		err = errors.New("快照锁必须是普通文件")
	}
	if err == nil {
		err = syscall.Flock(int(file.Fd()), syscall.LOCK_EX|syscall.LOCK_NB)
	}
	if err != nil {
		file.Close()
		return nil, fmt.Errorf("获取快照锁: %w", err)
	}
	return file, nil
}

func privateDirectory(path string) error {
	if err := os.MkdirAll(path, 0700); err != nil {
		return err
	}
	info, err := os.Lstat(path)
	if err != nil {
		return err
	}
	if !info.IsDir() || info.Sys().(*syscall.Stat_t).Uid != uint32(os.Geteuid()) || info.Mode().Perm()&0022 != 0 {
		return fmt.Errorf("快照或锁目录的归属或权限不安全: %s", path)
	}
	if info.Mode().Perm() != 0700 {
		return os.Chmod(path, 0700)
	}
	return nil
}

func syncDirectory(path string) error {
	dir, err := os.Open(path)
	if err != nil {
		return err
	}
	defer dir.Close()
	if err := dir.Sync(); err != nil {
		return fmt.Errorf("同步目录 %s: %w", path, err)
	}
	return nil
}

func snapshotCore(directory string, target coreSnapshotTarget) (CoreBackup, error) {
	item := CoreBackup{
		Name:       target.name,
		BinaryPath: target.binaryPath,
		BackupPath: filepath.Join(directory, fmt.Sprintf("core_%s.bak", target.name)),
	}
	if _, err := os.Lstat(target.binaryPath); err != nil {
		if os.IsNotExist(err) {
			item.BackupPath = ""
			return item, nil
		}
		return item, fmt.Errorf("检查核心 %s 失败: %w", target.name, err)
	}
	item.Existed = true
	if err := copyPath(target.binaryPath, item.BackupPath); err != nil {
		return item, fmt.Errorf("备份核心 %s 失败: %w", target.name, err)
	}
	return item, nil
}

func snapshotService(directory string, target serviceSnapshotTarget) (ServiceState, error) {
	state := ServiceState{
		Name:        target.name,
		ServicePath: target.servicePath,
		BackupPath:  filepath.Join(directory, fmt.Sprintf("service_%s.bak", safeBackupName(target.name))),
		Enabled:     rollbackCommandRun("systemctl", "is-enabled", "--quiet", target.name) == nil,
		Active:      rollbackCommandRun("systemctl", "is-active", "--quiet", target.name) == nil,
	}
	if _, err := os.Lstat(target.servicePath); err != nil {
		if os.IsNotExist(err) {
			state.BackupPath = ""
			return state, nil
		}
		return state, fmt.Errorf("检查服务文件 %s 失败: %w", target.servicePath, err)
	}
	state.Existed = true
	if err := copyPath(target.servicePath, state.BackupPath); err != nil {
		return state, fmt.Errorf("备份服务 %s 失败: %w", target.name, err)
	}
	return state, nil
}

func snapshotItems(directory string, extraPaths ...string) []BackupItem {
	paths := make([]configSnapshotTarget, 0, len(configSnapshotTargets)+len(extraPaths))
	paths = append(paths, configSnapshotTargets...)
	for i, path := range extraPaths {
		path = strings.TrimSpace(path)
		if path == "" {
			continue
		}
		paths = append(paths, configSnapshotTarget{name: fmt.Sprintf("extra_%d_%s", i+1, safeBackupName(path)), path: path})
	}

	seen := make(map[string]bool)
	items := make([]BackupItem, 0, len(paths))
	for _, p := range paths {
		clean := filepath.Clean(p.path)
		if seen[clean] {
			continue
		}
		seen[clean] = true
		items = append(items, BackupItem{
			Path:       clean,
			BackupPath: filepath.Join(directory, p.name+".bak"),
		})
	}
	return items
}

func captureBackup(item *BackupItem) error {
	info, err := os.Lstat(item.Path)
	if os.IsNotExist(err) {
		return nil
	}
	if err != nil {
		return fmt.Errorf("检查 %s 失败: %w", item.Path, err)
	}
	item.IsDir = info.IsDir()
	item.Existed = true
	item.Mode = uint32(info.Mode())
	if err := copyPath(item.Path, item.BackupPath); err != nil {
		return fmt.Errorf("备份 %s 失败: %w", item.Path, err)
	}
	return nil
}

func safeBackupName(path string) string {
	replacer := strings.NewReplacer(":", "_", "\\", "_", "/", "_", ".", "_", " ", "_")
	name := strings.Trim(replacer.Replace(filepath.Clean(path)), "_")
	if name == "" {
		return "path"
	}
	return name
}

// copyPath 复制文件或目录
func copyPath(src, dst string) error {
	info, err := os.Lstat(src)
	if err != nil {
		return err
	}
	owner := info.Sys().(*syscall.Stat_t)
	switch {
	case info.IsDir():
		return copyDir(src, dst, info.Mode(), int(owner.Uid), int(owner.Gid))
	case info.Mode().IsRegular():
		return copyFile(src, dst, info.Mode(), int(owner.Uid), int(owner.Gid))
	case info.Mode()&os.ModeSymlink != 0:
		link, err := os.Readlink(src)
		if err != nil {
			return err
		}
		if err := os.Symlink(link, dst); err != nil {
			return err
		}
		return os.Lchown(dst, int(owner.Uid), int(owner.Gid))
	default:
		return fmt.Errorf("无法备份特殊文件 %s", src)
	}
}

func copyDir(src, dst string, mode os.FileMode, uid, gid int) error {
	if err := os.Mkdir(dst, 0700); err != nil {
		return err
	}
	entries, err := os.ReadDir(src)
	if err != nil {
		return err
	}
	for _, entry := range entries {
		srcPath := filepath.Join(src, entry.Name())
		dstPath := filepath.Join(dst, entry.Name())
		if err := copyPath(srcPath, dstPath); err != nil {
			return err
		}
	}
	if err := os.Chown(dst, uid, gid); err != nil {
		return err
	}
	if err := os.Chmod(dst, mode); err != nil {
		return err
	}
	return syncDirectory(dst)
}

func copyFile(src, dst string, mode os.FileMode, uid, gid int) error {
	source, err := os.Open(src)
	if err != nil {
		return err
	}
	defer source.Close()

	file, err := os.OpenFile(dst, os.O_WRONLY|os.O_CREATE|os.O_EXCL, 0600)
	if err != nil {
		return err
	}
	if _, err = io.Copy(file, source); err == nil {
		err = file.Chown(uid, gid)
	}
	if err == nil {
		err = file.Chmod(mode)
	}
	if err == nil {
		err = file.Sync()
	}
	return errors.Join(err, file.Close())
}

func restorePath(backupPath, targetPath string) error {
	parent := filepath.Dir(targetPath)
	if err := os.MkdirAll(parent, 0755); err != nil {
		return err
	}
	staging, err := os.MkdirTemp(parent, ".vasmax-restore-")
	if err != nil {
		return err
	}
	preserve := false
	defer func() {
		if !preserve {
			_ = os.RemoveAll(staging)
		}
	}()
	replacement := filepath.Join(staging, "replacement")
	if err := copyPath(backupPath, replacement); err != nil {
		return err
	}

	previous := filepath.Join(staging, "previous")
	putBack := func(cause error) error {
		if !preserve {
			return cause
		}
		if err := os.Rename(previous, targetPath); err != nil {
			return errors.Join(cause, fmt.Errorf("restore previous target from %s: %w", previous, err))
		}
		preserve = false
		return errors.Join(cause, syncDirectory(parent))
	}
	if _, err := os.Lstat(targetPath); err == nil {
		if err := os.Rename(targetPath, previous); err != nil {
			return fmt.Errorf("move current target aside: %w", err)
		}
		preserve = true
		if err := errors.Join(syncDirectory(staging), syncDirectory(parent)); err != nil {
			return putBack(fmt.Errorf("sync rollback staging: %w", err))
		}
	} else if !os.IsNotExist(err) {
		return err
	}
	if err := os.Rename(replacement, targetPath); err != nil {
		return putBack(err)
	}
	if err := syncDirectory(parent); err != nil {
		return fmt.Errorf("sync restored target; rollback staging kept at %s: %w", staging, err)
	}
	if err := os.RemoveAll(staging); err != nil {
		return fmt.Errorf("remove rollback staging at %s: %w", staging, err)
	}
	preserve = false
	return syncDirectory(parent)
}

func restoreBackupItem(item BackupItem) error {
	// Backward compatibility: older snapshots did not have Existed. If the
	// backup path is present, restore it even when Existed is false.
	if item.Existed || pathExists(item.BackupPath) {
		return restorePath(item.BackupPath, item.Path)
	}
	if _, err := os.Lstat(item.Path); os.IsNotExist(err) {
		return nil
	} else if err != nil {
		return err
	}
	if err := os.RemoveAll(item.Path); err != nil {
		return fmt.Errorf("remove newly created target: %w", err)
	}
	return syncDirectory(filepath.Dir(item.Path))
}

func pathExists(path string) bool {
	if strings.TrimSpace(path) == "" {
		return false
	}
	_, err := os.Lstat(path)
	return err == nil
}

func restoreCoreBackup(item CoreBackup) error {
	if item.Existed {
		return restorePath(item.BackupPath, item.BinaryPath)
	}
	var errs []error
	if err := os.Remove(item.BinaryPath); err != nil && !os.IsNotExist(err) {
		errs = append(errs, err)
	}
	if err := os.Remove(item.BinaryPath + ".bak"); err != nil && !os.IsNotExist(err) {
		errs = append(errs, err)
	}
	return errors.Join(errs...)
}

func restoreServiceUnit(state ServiceState) error {
	if state.Existed {
		return restorePath(state.BackupPath, state.ServicePath)
	}
	if _, err := os.Lstat(state.ServicePath); os.IsNotExist(err) {
		return nil
	} else if err != nil {
		return err
	}
	if err := rollbackCommandRun("systemctl", "disable", state.Name); err != nil {
		return fmt.Errorf("disable %s: %w", state.Name, err)
	}
	return os.Remove(state.ServicePath)
}

// A fresh install can abort before creating either unit.
func stopRollbackServices(services []string) error {
	var errs []error
	for _, name := range services {
		state, err := rollbackCommandOutput("systemctl", "show", "--property=ActiveState", "--value", name)
		if err != nil {
			errs = append(errs, fmt.Errorf("读取 %s 状态: %w", name, err))
			continue
		}
		switch strings.TrimSpace(string(state)) {
		case "inactive", "failed":
			continue
		}
		if err := rollbackCommandRun("systemctl", "stop", name); err != nil {
			errs = append(errs, fmt.Errorf("stop %s: %w", name, err))
		}
	}
	return errors.Join(errs...)
}

func (m *Manager) logInfo(msg string) {
	if m.logger != nil {
		m.logger.Info(msg)
	}
}

func (m *Manager) logError(msg string) {
	if m.logger != nil {
		m.logger.Error(msg)
	}
}

func (m *Manager) logErrorf(err error, format string, args ...interface{}) {
	if m.logger != nil {
		m.logger.WithError(err).Errorf(format, args...)
	}
}
