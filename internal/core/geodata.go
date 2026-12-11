package core

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"syscall"

	"vasmax/internal/security"
	"vasmax/pkg/downloader"
)

const (
	xrayGeoDir     = "/usr/local/xray-core/geodata"
	xrayGeoEnv     = xrayGeoDir + "/current.env"
	xrayAssetEnv   = "XRAY_LOCATION_ASSET="
	geoStagePrefix = ".download-"
)

var (
	geoDataCronPath = "/etc/cron.d/VasmaX-geodata"
	geoDataLogDir   = "/var/log/vasmax"
)

// UpdateGeoData publishes both Xray assets through one durable generation pointer.
func (m *Manager) UpdateGeoData(ctx context.Context) error {
	m.mu.Lock()
	defer m.mu.Unlock()
	unlock, err := lockCoreMaintenance()
	if err != nil {
		return err
	}
	defer unlock()

	if !fileExists(m.xray.BinaryPath) {
		return errors.New("GeoData 需要已安装的 Xray；sing-box 使用独立规则集")
	}
	if _, err := managedUnit(m.xray.ServiceName, m.xray.BinaryPath); err != nil {
		return err
	}
	running, err := m.ServiceRunning("xray")
	if err != nil {
		return err
	}
	if err := os.MkdirAll(xrayGeoDir, 0700); err != nil {
		return err
	}
	if err := validateGeoDirectory(xrayGeoDir); err != nil {
		return err
	}
	if err := syncGeoDirectory(filepath.Dir(xrayGeoDir)); err != nil {
		return err
	}
	current, err := readGeoSelection(xrayGeoEnv, false)
	if err != nil {
		return err
	}
	appliedPath := xrayGeoDir + "/applied.env"
	previousPath := xrayGeoDir + "/previous.env"
	applied, err := readGeoSelection(appliedPath, false)
	if err != nil {
		return err
	}
	rollback := current
	if current != applied {
		// A previous invocation may have published the pointer before it
		// confirmed the restart. Keep the last known good pair in this case.
		rollback = applied
		if rollback == "" && current != "" {
			rollback, err = readGeoSelection(previousPath, true)
			if err != nil {
				return err
			}
		}
	}

	if err := cleanGeoStages(); err != nil {
		return err
	}

	tasks, release, err := officialReleaseAssets(ctx, "Loyalsoldier/v2ray-rules-dat", func(string) []string {
		return []string{"geoip.dat", "geosite.dat"}
	})
	if err != nil {
		return err
	}
	stage, err := os.MkdirTemp(xrayGeoDir, geoStagePrefix)
	if err != nil {
		return err
	}
	defer os.RemoveAll(stage)
	for i := range tasks {
		tasks[i].DestPath = filepath.Join(stage, tasks[i].Name)
	}
	if err := downloader.DownloadAll(ctx, tasks, nil); err != nil {
		return fmt.Errorf("下载并核对 Xray GeoData: %w", err)
	}
	receipt, err := json.Marshal(release)
	if err != nil {
		return err
	}
	if err := security.AtomicWrite(filepath.Join(stage, "upstream-release.json"), receipt, 0600); err != nil {
		return err
	}
	if err := syncGeoDirectory(stage); err != nil {
		return err
	}

	// Reuse identical verified generations. The content address also makes a
	// retry after interruption use the same directory without rewriting it.
	generation := filepath.Join(xrayGeoDir, "generation-"+strings.ToLower(tasks[0].SHA256+tasks[1].SHA256))
	if err := os.Rename(stage, generation); err != nil {
		if verifyErr := validateGeoDirectory(generation); verifyErr != nil {
			return errors.Join(err, verifyErr)
		}
		for _, task := range tasks {
			if err := downloader.VerifySHA256(filepath.Join(generation, task.Name), task.SHA256); err != nil {
				return err
			}
		}
	}
	if err := syncGeoDirectory(xrayGeoDir); err != nil {
		return err
	}
	if running || m.neededCores()["xray"] {
		if err := m.verifyFlowBinary("xray", m.xray.BinaryPath); err != nil {
			return err
		}
		if err := m.testXrayWithAssets(generation); err != nil {
			return err
		}
		if err := m.ensureXrayService(); err != nil {
			return err
		}
	}
	if current != generation {
		// Preserve recovery information, including a previously unmanaged pair.
		if err := security.AtomicWrite(previousPath, geoEnv(rollback), 0600); err != nil {
			return err
		}
		if err := syncGeoDirectory(xrayGeoDir); err != nil {
			return err
		}
		if applied == generation {
			// The running process may have loaded an intervening generation.
			// Retire the old confirmation before returning to the same pair.
			if err := os.Remove(appliedPath); err != nil {
				return err
			}
			if err := syncGeoDirectory(xrayGeoDir); err != nil {
				return err
			}
			applied = ""
		}
		if err := security.AtomicWrite(xrayGeoEnv, geoEnv(generation), 0600); err != nil {
			return err
		}
		if err := syncGeoDirectory(xrayGeoDir); err != nil {
			return err
		}
	}

	if running && applied != generation {
		if err := m.restartAndCheck(m.xray.ServiceName, "xray"); err != nil {
			if rollbackErr := restoreGeoSelection(rollback); rollbackErr != nil {
				return errors.Join(err, fmt.Errorf("恢复上代 GeoData 指针: %w", rollbackErr))
			}
			if rollback == generation {
				return errors.Join(err, errors.New("没有其他已确认的 GeoData 代次可重启"))
			}
			return errors.Join(err, m.restartAndCheck(m.xray.ServiceName, "xray"))
		}
		if err := security.AtomicWrite(appliedPath, geoEnv(generation), 0600); err != nil {
			return err
		}
	}
	prior, err := readGeoSelection(previousPath, true)
	if err != nil {
		return err
	}
	if err := pruneGeoGenerations(generation, prior); err != nil {
		return err
	}
	return syncGeoDirectory(xrayGeoDir)
}

func geoEnv(dir string) []byte {
	return []byte(xrayAssetEnv + dir + "\n")
}

func xrayGeoSelection() (string, error) {
	dir, err := readGeoSelection(xrayGeoEnv, false)
	if err != nil || dir == "" {
		return dir, err
	}
	return dir, verifyGeoGeneration(dir)
}

func verifyGeoGeneration(dir string) error {
	digest := strings.TrimPrefix(filepath.Base(dir), "generation-")
	for index, name := range []string{"geoip.dat", "geosite.dat"} {
		if err := downloader.VerifySHA256(filepath.Join(dir, name), digest[index*64:(index+1)*64]); err != nil {
			return fmt.Errorf("已发布的 Xray %s 校验失败: %w", name, err)
		}
	}
	return nil
}

func readGeoSelection(path string, allowLegacy bool) (string, error) {
	info, err := os.Lstat(path)
	if errors.Is(err, os.ErrNotExist) {
		return "", nil
	}
	if err != nil || !info.Mode().IsRegular() || !rootOwns(info) || info.Mode().Perm() != 0600 || info.Size() > 256 {
		return "", errors.New("Xray GeoData 环境文件权限或大小无效")
	}
	body, err := os.ReadFile(path)
	if err != nil {
		return "", err
	}
	if allowLegacy && string(body) == string(geoEnv("")) {
		return "", nil
	}
	prefix := xrayAssetEnv + xrayGeoDir + "/generation-"
	digest, ok := strings.CutPrefix(strings.TrimSuffix(string(body), "\n"), prefix)
	if !ok || !validGeoDigest(digest) {
		return "", errors.New("Xray GeoData 代次标识无效")
	}
	dir := filepath.Join(xrayGeoDir, "generation-"+digest)
	return dir, validateGeoDirectory(dir)
}

func validGeoDigest(digest string) bool {
	return len(digest) == 128 && strings.Trim(digest, "0123456789abcdef") == ""
}

// The cross-process maintenance lock is held. No live downloader can be using
// a directory with this reserved prefix and MkdirTemp's 1–10 digit uint32 suffix.
func cleanGeoStages() error {
	entries, err := os.ReadDir(xrayGeoDir)
	if err != nil {
		return err
	}
	for _, entry := range entries {
		suffix, staged := strings.CutPrefix(entry.Name(), geoStagePrefix)
		if !staged || len(suffix) == 0 || len(suffix) > 10 || strings.Trim(suffix, "0123456789") != "" {
			continue
		}
		dir := filepath.Join(xrayGeoDir, entry.Name())
		if err := validateGeoDirectory(dir); err != nil {
			return err
		}
		if err := os.RemoveAll(dir); err != nil {
			return err
		}
	}
	return syncGeoDirectory(xrayGeoDir)
}

func pruneGeoGenerations(current, previous string) error {
	entries, err := os.ReadDir(xrayGeoDir)
	if err != nil {
		return err
	}
	for _, entry := range entries {
		digest, generation := strings.CutPrefix(entry.Name(), "generation-")
		dir := filepath.Join(xrayGeoDir, entry.Name())
		if generation && validGeoDigest(digest) && dir != current && dir != previous {
			if err := validateGeoDirectory(dir); err != nil {
				return err
			}
			if err := os.RemoveAll(dir); err != nil {
				return err
			}
		}
	}
	return nil
}

func validateGeoDirectory(dir string) error {
	info, err := os.Lstat(dir)
	if err != nil || !info.IsDir() || !rootOwns(info) || info.Mode().Perm() != 0700 {
		return fmt.Errorf("GeoData 目录需要由 root 独占: %s", dir)
	}
	return nil
}

func restoreGeoSelection(dir string) error {
	var err error
	if dir == "" {
		err = os.Remove(xrayGeoEnv)
	} else {
		if err := verifyGeoGeneration(dir); err != nil {
			return err
		}
		err = security.AtomicWrite(xrayGeoEnv, geoEnv(dir), 0600)
	}
	if err != nil {
		return err
	}
	return syncGeoDirectory(xrayGeoDir)
}

func syncGeoDirectory(dir string) error {
	f, err := os.Open(dir)
	if err != nil {
		return err
	}
	defer f.Close()
	return f.Sync()
}

// InstallGeoDataCron 安装 GeoData 自动更新定时任务
func InstallGeoDataCron() error {
	unlock, err := lockCoreMaintenance()
	if err != nil {
		return err
	}
	defer unlock()

	cronDir := filepath.Dir(geoDataCronPath)
	logParent := filepath.Dir(geoDataLogDir)
	for _, dir := range []string{filepath.Dir(cronDir), cronDir, filepath.Dir(logParent), logParent} {
		if err := checkGeoCronDirectory(dir); err != nil {
			return err
		}
	}
	cronLine := `SHELL=/bin/sh
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
0 4 * * * root /usr/local/bin/VasmaX -c /etc/vasmax/config.yaml --update-geodata >> /var/log/vasmax/geodata-update.log 2>&1
`
	existing, err := os.Lstat(geoDataCronPath)
	switch {
	case errors.Is(err, os.ErrNotExist):
	case err != nil:
		return err
	default:
		if !existing.Mode().IsRegular() || !rootOwns(existing) || existing.Mode().Perm()&0022 != 0 ||
			existing.Size() != int64(len(cronLine)) {
			return fmt.Errorf("保留未确认归属或自定义的 GeoData 定时任务: %s", geoDataCronPath)
		}
		content, err := os.ReadFile(geoDataCronPath)
		if err != nil {
			return err
		}
		if string(content) != cronLine {
			return fmt.Errorf("保留自定义 GeoData 定时任务: %s", geoDataCronPath)
		}
	}

	if err := os.Mkdir(geoDataLogDir, 0700); err != nil && !errors.Is(err, os.ErrExist) {
		return err
	}
	if err := checkGeoCronDirectory(geoDataLogDir); err != nil {
		return err
	}
	logPath := filepath.Join(geoDataLogDir, "geodata-update.log")
	if info, err := os.Lstat(logPath); err == nil {
		stat, ok := info.Sys().(*syscall.Stat_t)
		if !info.Mode().IsRegular() || !ok || stat.Uid != 0 || stat.Nlink != 1 || info.Mode().Perm()&0022 != 0 {
			return fmt.Errorf("GeoData 日志必须是 root 独占的普通文件: %s", logPath)
		}
	} else if !errors.Is(err, os.ErrNotExist) {
		return err
	}
	// Leave an already-installed schedule and its file metadata intact.
	if existing != nil {
		return nil
	}
	if err := security.AtomicWrite(geoDataCronPath, []byte(cronLine), 0644); err != nil {
		return err
	}
	return syncGeoDirectory(cronDir)
}

func checkGeoCronDirectory(path string) error {
	info, err := os.Lstat(path)
	if err != nil {
		return err
	}
	if !info.IsDir() || !rootOwns(info) || info.Mode().Perm()&0022 != 0 {
		return fmt.Errorf("GeoData 定时任务所用目录必须仅由 root 写入: %s", path)
	}
	return nil
}
