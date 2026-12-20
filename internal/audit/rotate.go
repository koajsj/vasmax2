package audit

import (
	"crypto/rand"
	"fmt"
	"os"
	"path/filepath"
)

// Keep the current file open and reachable until the replacement is ready.
func (l *Logger) rotate(current os.FileInfo) error {
	next, err := os.OpenFile(filepath.Join(filepath.Dir(l.filePath), ".audit-"+rand.Text()), os.O_CREATE|os.O_EXCL|os.O_WRONLY|os.O_APPEND, 0600)
	if err != nil {
		return err
	}
	defer func() {
		if l.file != next {
			next.Close()
			os.Remove(next.Name())
		}
	}()

	// Resume at the first gap if the last rotation stopped during the shift.
	// A hard link at .1 means only the final rename is still pending.
	first := l.rotatedPath(1)
	slot := 1
	for ; slot <= l.maxFiles; slot++ {
		info, err := os.Lstat(l.rotatedPath(slot))
		if os.IsNotExist(err) {
			break
		}
		if err != nil {
			return err
		}
		if slot == 1 && os.SameFile(info, current) {
			slot = 0
			break
		}
	}
	if slot != 0 {
		pending := l.filePath + ".rotating"
		if err := os.Link(l.filePath, pending); err != nil {
			// Reuse only our own interrupted rotation, never replace another file.
			if !os.IsExist(err) {
				return err
			}
			info, statErr := os.Lstat(pending)
			if statErr != nil || !os.SameFile(info, current) {
				return err
			}
		}
		for i := min(slot, l.maxFiles); i > 1; i-- {
			if err := os.Rename(l.rotatedPath(i-1), l.rotatedPath(i)); err != nil {
				return err
			}
		}
		if err := os.Rename(pending, first); err != nil {
			return err
		}
	}
	if err := os.Rename(next.Name(), l.filePath); err != nil {
		return err
	}
	old := l.file
	l.file = next
	return old.Close()
}

// rotatedPath returns the path for a rotated log file.
// Index 0 means the current file, 1+ means history files.
func (l *Logger) rotatedPath(index int) string {
	if index == 0 {
		return l.filePath
	}
	return fmt.Sprintf("%s.%d", l.filePath, index)
}
