package traffic

import (
	"fmt"
	"os"
	"path/filepath"
	"syscall"
)

// LockState excludes a second managed daemon using the same cache, including
// during a change between signed, legacy and FlowCore reporting.
func LockState(dir string) (*os.File, error) {
	if err := os.MkdirAll(dir, 0700); err != nil {
		return nil, err
	}
	info, err := os.Lstat(dir)
	if err != nil {
		return nil, err
	}
	if owner, ok := info.Sys().(*syscall.Stat_t); !ok || int(owner.Uid) != os.Geteuid() ||
		!info.IsDir() || info.Mode().Perm()&0022 != 0 {
		return nil, fmt.Errorf("traffic cache must be owned by the service and cannot be writable by other users")
	}
	file, err := os.OpenFile(filepath.Join(dir, "traffic.lock"), os.O_CREATE|os.O_RDWR|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0600)
	if err != nil {
		return nil, err
	}
	info, err = file.Stat()
	if err != nil || !info.Mode().IsRegular() {
		_ = file.Close()
		return nil, fmt.Errorf("invalid traffic state lock file")
	}
	if err := syscall.Flock(int(file.Fd()), syscall.LOCK_EX|syscall.LOCK_NB); err != nil {
		_ = file.Close()
		return nil, fmt.Errorf("lock traffic state: %w", err)
	}
	return file, nil
}
