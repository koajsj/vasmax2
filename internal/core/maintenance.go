package core

import (
	"errors"
	"fmt"
	"os"
	"strings"
	"syscall"
)

// Use the same kernel lock as both shell installers before changing a core binary.
func lockCoreChange() (func(), error) {
	unlock, err := lockCoreMaintenance()
	if err != nil {
		return nil, err
	}
	const deployment = "/var/lib/vasmax2"
	if _, err := os.Lstat(deployment + "/uninstalled"); err == nil {
		return unlock, nil
	} else if !errors.Is(err, os.ErrNotExist) {
		unlock()
		return nil, err
	}
	mode, err := os.ReadFile(deployment + "/current/deploy-mode")
	if err == nil {
		if value := strings.TrimSpace(string(mode)); value == "node" || value == "all" {
			unlock()
			return nil, errors.New("源码部署的核心由 install.sh vps update 统一升级")
		}
	} else if !errors.Is(err, os.ErrNotExist) {
		unlock()
		return nil, err
	}
	return unlock, nil
}

func lockCoreMaintenance() (func(), error) {
	const lockDir = "/run/vasmax-installer"
	const deployment = "/var/lib/vasmax2"
	if os.Geteuid() != 0 {
		return nil, errors.New("核心维护需要 root 权限")
	}
	if err := os.MkdirAll(lockDir, 0700); err != nil {
		return nil, err
	}
	dir, err := os.Lstat(lockDir)
	if err != nil || !dir.IsDir() || !rootOwns(dir) || dir.Mode().Perm()&0077 != 0 {
		return nil, errors.New("安装锁目录必须由 root 独占")
	}
	file, err := os.OpenFile(lockDir+"/lock", os.O_CREATE|os.O_RDWR|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0600)
	if err != nil {
		return nil, err
	}
	unlock := func() { _ = file.Close() }
	info, err := file.Stat()
	// The standalone installer historically created this file with mode 0640
	// inside the root-only directory. Reject writable aliases and keep that lock.
	if err != nil || !info.Mode().IsRegular() || !rootOwns(info) || info.Mode().Perm()&0022 != 0 {
		unlock()
		return nil, errors.New("安装锁文件必须由 root 独占")
	}
	if err := syscall.Flock(int(file.Fd()), syscall.LOCK_EX|syscall.LOCK_NB); err != nil {
		unlock()
		return nil, fmt.Errorf("无法取得安装锁: %w", err)
	}
	if _, err := os.Lstat(deployment + "/transaction"); !errors.Is(err, os.ErrNotExist) {
		unlock()
		return nil, errors.New("先使用 install.sh vps recover 完成源码部署事务")
	}
	return unlock, nil
}

func rootOwns(info os.FileInfo) bool {
	owner, ok := info.Sys().(*syscall.Stat_t)
	return ok && owner.Uid == 0
}
