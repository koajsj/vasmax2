// Package xaudit forwards minimized, opted-in Xray access records to Xboard-Plus.
package xaudit

import (
	"bufio"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"io"
	"os"
	"path/filepath"
	"strconv"
	"syscall"
	"time"

	"github.com/sirupsen/logrus"

	"vasmax/internal/nodeheartbeat"
)

const (
	pollInterval  = 2 * time.Second
	rotationQuiet = 2*time.Minute + time.Second
	lineLimit     = 32 * 1024
	scanLimit     = 512 * 1024
)

var errRotation = errors.New("Xray access log rotation does not retain the previous generation as .1; audit cursor requires operator recovery")

// Bridge holds one source generation, a bounded persistent batch and a durable cursor.
// It has one caller and one OS lock for the lifetime of the checkpoint.
type Bridge struct {
	statePath string
	state     checkpoint
	zone      *time.Location
	file      *os.File
	dir       *os.File
	lock      *os.File
	sourceErr error
	missing   time.Time
	rotation  struct {
		target fileID
		size   int64
		since  time.Time
	}
}

// Open verifies the operator-selected log and resumes a locked private cursor.
// A new cursor starts at the end of the current file.
func Open(logPath, stateDir, zone, scope string) (*Bridge, error) {
	if !filepath.IsAbs(logPath) || len(logPath) > 4096 {
		return nil, errors.New("xray_access_audit.access_log must be an absolute file path")
	}
	logPath = filepath.Clean(logPath)
	if zone == "" || zone == "Local" || len(zone) > 100 {
		return nil, errors.New("xray_access_audit.time_zone must name the time zone used by the Xray logger")
	}
	location, err := time.LoadLocation(zone)
	if err != nil {
		return nil, errors.New("xray_access_audit.time_zone is invalid")
	}
	dir, err := privateStateDir(stateDir)
	if err != nil {
		return nil, err
	}
	b := &Bridge{dir: dir, zone: location, statePath: filepath.Join(stateDir, "checkpoint.json")}
	var opened bool
	defer func() {
		if !opened {
			b.Close()
		}
	}()
	b.lock, err = lockState(stateDir)
	if err != nil {
		return nil, err
	}
	b.state, err = loadCheckpoint(b.statePath, checkpoint{Version: stateVersion, Log: logPath, Zone: zone, Scope: scope})
	if err != nil {
		return nil, err
	}
	if err := b.openSource(); err != nil {
		if len(b.state.Pending) == 0 {
			return nil, err
		}
		// Even an unavailable source must not strand an already-durable batch.
		b.sourceErr = err
	}
	opened = true
	return b, nil
}

func (b *Bridge) openSource() error {
	file, identity, size, err := openLog(b.state.Log)
	if b.state.Generation == "" {
		if err != nil {
			return errors.New("could not open configured private, regular Xray access log")
		}
		b.file = file
		next, err := beginGeneration(b.state, file, identity, size)
		if err != nil {
			return err
		}
		return b.save(next)
	}
	if err == nil && identity == b.state.File {
		b.file = file
		return verifyCursor(file, b.state)
	}
	if file != nil {
		file.Close()
	}
	file, identity, _, err = openLog(b.state.Log + ".1")
	if err != nil {
		return errRotation
	}
	b.file = file
	if identity != b.state.File {
		return errRotation
	}
	return verifyCursor(file, b.state)
}

// Close releases the source and checkpoint lock.
func (b *Bridge) Close() {
	if b.file != nil {
		b.file.Close()
	}
	if b.lock != nil {
		b.lock.Close()
	}
	b.dir.Close()
}

// SourceReady reports whether the configured source can be read from its durable cursor.
func (b *Bridge) SourceReady() bool {
	return b.sourceErr == nil
}

// Run tails the source and retries the same durable batch until acknowledged.
func (b *Bridge) Run(ctx context.Context, send func(context.Context, []nodeheartbeat.AuditEvent) (nodeheartbeat.AuditAcknowledgment, error), logger *logrus.Logger) error {
	ticker := time.NewTicker(pollInterval)
	defer ticker.Stop()
	retryDelay := pollInterval
	for ctx.Err() == nil {
		if len(b.state.Pending) == 0 {
			if b.sourceErr != nil {
				return b.sourceErr
			}
			if err := b.stage(); err != nil {
				return err
			}
			if len(b.state.Pending) == 0 {
				previous := b.state.File
				if err := b.rotate(time.Now()); err != nil {
					return err
				}
				if b.state.File != previous {
					logger.Info("Xray 访问审计游标已切换到新日志文件")
				}
			}
		}
		if len(b.state.Pending) > 0 && ctx.Err() == nil {
			result, err := send(ctx, b.state.Pending)
			if ctx.Err() != nil {
				return nil
			}
			if err != nil {
				logger.WithError(err).Warn("Xray 审计批次未获确认，将保留并重试")
				timer := time.NewTimer(retryDelay)
				select {
				case <-ctx.Done():
					timer.Stop()
					return nil
				case <-timer.C:
				}
				retryDelay = min(2*retryDelay, time.Minute)
				continue
			}
			retryDelay = pollInterval
			if result.SkippedNotOwned > 0 || result.SkippedOutsideWindow > 0 || result.UnverifiedDevices > 0 {
				logger.WithFields(logrus.Fields{
					"skipped_not_owned":      result.SkippedNotOwned,
					"skipped_outside_window": result.SkippedOutsideWindow,
					"unverified_devices":     result.UnverifiedDevices,
				}).Warn("Xboard-Plus 已确认审计批次，部分记录已跳过或设备归属未确认")
			}
			if err := b.acknowledge(); err != nil {
				return err
			}
		}
		select {
		case <-ctx.Done():
			return nil
		case <-ticker.C:
		}
	}
	return nil
}

func (b *Bridge) stage() error {
	if len(b.state.Pending) != 0 {
		return nil
	}
	if err := verifyCursor(b.file, b.state); err != nil {
		return err
	}
	next := b.state
	reader := bufio.NewReaderSize(io.NewSectionReader(b.file, next.Offset, scanLimit+lineLimit), lineLimit)
	for next.Offset-b.state.Offset < scanLimit && len(next.Pending) < nodeheartbeat.MaxAuditEvents {
		line, err := reader.ReadSlice('\n')
		if errors.Is(err, io.EOF) {
			break // the native writer may still finish a partially observed line
		}
		if err != nil && !errors.Is(err, bufio.ErrBufferFull) {
			return errors.New("could not read Xray access log; audit cursor was preserved")
		}
		offset := next.Offset
		next.Offset += int64(len(line))
		if errors.Is(err, bufio.ErrBufferFull) {
			next.DiscardLine = true
			continue
		}
		if next.DiscardLine {
			next.DiscardLine = false
			continue
		}
		if event, ok := parseAccessLine(line, b.zone); ok {
			// Generation and offset distinguish separate native writes without hashing their raw content.
			digest := sha256.Sum256([]byte("vasmax-xray-access-v1\n" + next.Generation + "\n" + strconv.FormatInt(offset, 10)))
			event.ID = hex.EncodeToString(digest[:])
			next.Pending = append(next.Pending, event)
		}
	}
	if next.Offset == b.state.Offset {
		return nil
	}
	if err := verifyCursor(b.file, b.state); err != nil {
		return err
	}
	anchor, err := logAnchor(b.file, next.Offset)
	if err != nil {
		return err
	}
	next.Anchor = anchor
	return b.save(next)
}

func (b *Bridge) acknowledge() error {
	next := b.state
	next.Pending = nil
	return b.save(next)
}

func (b *Bridge) rotate(now time.Time) error {
	file, identity, _, err := openLog(b.state.Log)
	if errors.Is(err, os.ErrNotExist) {
		if b.missing.IsZero() {
			b.missing = now
		}
		if now.Sub(b.missing) >= rotationQuiet {
			return errors.New("Xray access log was not recreated after rotation; audit cursor was preserved")
		}
		return nil // rename and recreation are not necessarily simultaneous
	}
	b.missing = time.Time{}
	if err != nil {
		return errors.New("replacement Xray access log is not a readable private regular file")
	}
	defer func() {
		if file != nil {
			file.Close()
		}
	}()
	if identity == b.state.File {
		b.rotation.since = time.Time{}
		return nil
	}
	previous, previousID, _, err := openLog(b.state.Log + ".1")
	if err != nil {
		return errRotation
	}
	previous.Close()
	if previousID != b.state.File {
		return errRotation
	}
	info, err := b.file.Stat()
	if err != nil {
		return errRotation
	}
	if b.rotation.since.IsZero() || b.rotation.target != identity || b.rotation.size != info.Size() {
		b.rotation.since = now
		b.rotation.target = identity
		b.rotation.size = info.Size()
		return nil
	}
	if now.Sub(b.rotation.since) < rotationQuiet {
		return nil
	}
	if info.Size() != b.state.Offset || b.state.DiscardLine {
		return errors.New("rotated Xray access log has an unfinished record; audit cursor requires operator recovery")
	}
	if err := verifyCursor(b.file, b.state); err != nil {
		return err
	}
	next, err := beginGeneration(b.state, file, identity, 0)
	if err != nil {
		return err
	}
	if err := b.save(next); err != nil {
		return err
	}
	b.file.Close()
	b.file = file
	file = nil
	return nil
}

func openLog(path string) (*os.File, fileID, int64, error) {
	file, err := os.OpenFile(path, os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
	if err != nil {
		return nil, fileID{}, 0, err
	}
	info, err := file.Stat()
	if err != nil || !info.Mode().IsRegular() || info.Mode().Perm()&0o027 != 0 {
		file.Close()
		return nil, fileID{}, 0, errors.New("Xray access log must be a regular file with no group write or public access")
	}
	stat, ok := info.Sys().(*syscall.Stat_t)
	if !ok {
		file.Close()
		return nil, fileID{}, 0, errors.New("Xray access log filesystem does not expose file identity")
	}
	return file, fileID{Device: uint64(stat.Dev), Inode: uint64(stat.Ino)}, info.Size(), nil
}
