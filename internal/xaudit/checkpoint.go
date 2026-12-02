package xaudit

import (
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"io"
	"os"
	"path/filepath"
	"syscall"

	"vasmax/internal/nodeheartbeat"
	"vasmax/internal/security"
)

const (
	stateVersion = 1
	stateLimit   = 96 * 1024
	anchorSize   = 4096
)

var errCursorMismatch = errors.New("Xray access log was truncated or rewritten; audit cursor requires operator recovery")

type fileID struct {
	Device uint64 `json:"device"`
	Inode  uint64 `json:"inode"`
}

type checkpoint struct {
	Version     int                        `json:"version"`
	Log         string                     `json:"log"`
	Zone        string                     `json:"zone"`
	Scope       string                     `json:"scope"`
	File        fileID                     `json:"file"`
	Generation  string                     `json:"generation"`
	Offset      int64                      `json:"offset"`
	Anchor      string                     `json:"anchor"`
	DiscardLine bool                       `json:"discard_line"`
	Pending     []nodeheartbeat.AuditEvent `json:"pending,omitempty"`
}

func privateStateDir(path string) (*os.File, error) {
	if !filepath.IsAbs(path) {
		return nil, errors.New("Xray audit state directory must be an absolute path")
	}
	parent, err := os.Open(filepath.Dir(path))
	if err != nil {
		return nil, errors.New("could not open existing Xray audit state parent directory")
	}
	defer parent.Close()
	parentInfo, err := parent.Stat()
	if err != nil || !parentInfo.IsDir() || !ownedByDaemon(parentInfo) || parentInfo.Mode().Perm()&0o022 != 0 {
		return nil, errors.New("Xray audit state parent must be a VasmaX-owned directory without group or public write access")
	}
	if err := os.Mkdir(path, 0o700); err != nil && !errors.Is(err, os.ErrExist) {
		return nil, errors.New("could not create private Xray audit state directory")
	}
	dir, err := os.OpenFile(path, syscall.O_DIRECTORY|syscall.O_NOFOLLOW, 0)
	if err != nil {
		return nil, errors.New("could not open Xray audit state directory")
	}
	info, err := dir.Stat()
	if err != nil || !ownedByDaemon(info) || info.Mode().Perm() != 0o700 {
		dir.Close()
		return nil, errors.New("Xray audit state directory must be owned by VasmaX with permissions 0700")
	}
	if err := parent.Sync(); err != nil {
		dir.Close()
		return nil, errors.New("could not sync Xray audit state parent directory")
	}
	return dir, nil
}

func lockState(dir string) (*os.File, error) {
	lock, err := os.OpenFile(filepath.Join(dir, "lock"), os.O_CREATE|os.O_RDWR|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0o600)
	if err != nil {
		return nil, errors.New("could not open Xray audit state lock")
	}
	info, err := lock.Stat()
	if err != nil || !info.Mode().IsRegular() || !ownedByDaemon(info) || info.Mode().Perm() != 0o600 {
		lock.Close()
		return nil, errors.New("Xray audit state lock must be a private regular file")
	}
	if err := syscall.Flock(int(lock.Fd()), syscall.LOCK_EX|syscall.LOCK_NB); err != nil {
		lock.Close()
		return nil, errors.New("Xray audit state is locked by another process or its filesystem lacks locking")
	}
	return lock, nil
}

func loadCheckpoint(path string, defaults checkpoint) (checkpoint, error) {
	file, err := os.OpenFile(path, os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
	if errors.Is(err, os.ErrNotExist) {
		return defaults, nil
	}
	if err != nil {
		return checkpoint{}, errors.New("could not open Xray audit checkpoint")
	}
	defer file.Close()
	info, err := file.Stat()
	if err != nil || !info.Mode().IsRegular() || !ownedByDaemon(info) || info.Mode().Perm() != 0o600 {
		return checkpoint{}, errors.New("Xray audit checkpoint must be a private regular file")
	}
	data, err := io.ReadAll(io.LimitReader(file, stateLimit+1))
	var state checkpoint
	if err != nil || len(data) > stateLimit || json.Unmarshal(data, &state) != nil || state.Version != stateVersion ||
		state.Offset < 0 || state.File.Inode == 0 || len(state.Anchor) != 64 || len(state.Generation) != 32 || len(state.Pending) > nodeheartbeat.MaxAuditEvents {
		return checkpoint{}, errors.New("Xray audit checkpoint is invalid; operator recovery required")
	}
	if state.Log != defaults.Log || state.Zone != defaults.Zone || state.Scope != defaults.Scope {
		return checkpoint{}, errors.New("Xray audit log, time zone, or panel destination changed; preserve the existing checkpoint before migration")
	}
	return state, nil
}

func (b *Bridge) save(next checkpoint) error {
	data, err := json.Marshal(next)
	if err != nil || len(data) > stateLimit {
		return errors.New("could not encode bounded Xray audit checkpoint")
	}
	if err := security.AtomicWrite(b.statePath, data, 0o600); err != nil {
		return errors.New("could not commit Xray audit checkpoint")
	}
	if err := b.dir.Sync(); err != nil {
		return errors.New("could not sync Xray audit checkpoint directory")
	}
	b.state = next
	return nil
}

func ownedByDaemon(info os.FileInfo) bool {
	stat, ok := info.Sys().(*syscall.Stat_t)
	return ok && int(stat.Uid) == os.Geteuid()
}

func beginGeneration(state checkpoint, log *os.File, identity fileID, offset int64) (checkpoint, error) {
	var generation [16]byte
	if _, err := rand.Read(generation[:]); err != nil {
		return checkpoint{}, errors.New("could not generate Xray audit checkpoint identity")
	}
	state.File = identity
	state.Generation = hex.EncodeToString(generation[:])
	state.Offset = offset
	state.DiscardLine = false
	if offset > 0 {
		var last [1]byte
		if _, err := log.ReadAt(last[:], offset-1); err != nil {
			return checkpoint{}, errCursorMismatch
		}
		state.DiscardLine = last[0] != '\n'
	}
	anchor, err := logAnchor(log, offset)
	state.Anchor = anchor
	return state, err
}

func verifyCursor(file *os.File, state checkpoint) error {
	anchor, err := logAnchor(file, state.Offset)
	if err != nil || anchor != state.Anchor {
		return errCursorMismatch
	}
	return nil
}

func logAnchor(file *os.File, offset int64) (string, error) {
	info, err := file.Stat()
	if err != nil || offset > info.Size() {
		return "", errCursorMismatch
	}
	digest := sha256.New()
	if offset > 0 {
		var sample [anchorSize]byte
		length := min(offset, int64(len(sample)))
		if _, err := file.ReadAt(sample[:length], 0); err != nil {
			return "", errCursorMismatch
		}
		digest.Write(sample[:length])
		if offset > length {
			if _, err := file.ReadAt(sample[:length], offset-length); err != nil {
				return "", errCursorMismatch
			}
			digest.Write(sample[:length])
		}
	}
	return hex.EncodeToString(digest.Sum(nil)), nil
}
