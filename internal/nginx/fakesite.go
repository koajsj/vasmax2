package nginx

import (
	"archive/zip"
	"context"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"time"
)

// PresetFakeSites provides a list of preset static blog template URLs.
var PresetFakeSites = []string{
	"https://github.com/AmazingRise/hugo-theme-flavor/archive/refs/heads/master.zip",
	"https://github.com/suspended/suspended.github.io/archive/refs/heads/master.zip",
}

const (
	maxTemplateDownload = 32 << 20
	maxTemplateExpanded = 128 << 20
	maxTemplateEntries  = 4096
)

// DeployFakeSite downloads and stages a static website before replacing the current one.
func (m *Manager) DeployFakeSite(templateURL string) error {
	m.mu.Lock()
	defer m.mu.Unlock()

	ctx, cancel := context.WithTimeout(context.Background(), 60*time.Second)
	defer cancel()

	req, err := http.NewRequestWithContext(ctx, http.MethodGet, templateURL, nil)
	if err != nil {
		return fmt.Errorf("invalid template URL")
	}
	if req.URL.Scheme != "https" || req.URL.Hostname() == "" || req.URL.User != nil {
		return errors.New("template URL must use HTTPS without embedded credentials")
	}
	client := &http.Client{CheckRedirect: func(next *http.Request, prior []*http.Request) error {
		if len(prior) >= 5 || next.URL.Scheme != "https" || next.URL.User != nil {
			return errors.New("template redirect rejected")
		}
		return nil
	}}
	resp, err := client.Do(req)
	if err != nil {
		return errors.New("failed to download template over HTTPS")
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return fmt.Errorf("template download returned status %d", resp.StatusCode)
	}

	htmlDir := DefaultHTMLDir
	work, err := os.MkdirTemp(filepath.Dir(htmlDir), ".fakesite-*")
	if err != nil {
		return fmt.Errorf("create site staging directory: %w", err)
	}
	preserveBackup := false
	defer func() {
		if !preserveBackup {
			_ = os.RemoveAll(work)
		}
	}()

	archive, err := os.OpenFile(filepath.Join(work, "template.zip"), os.O_CREATE|os.O_EXCL|os.O_RDWR, 0600)
	if err != nil {
		return err
	}
	defer archive.Close()
	n, err := io.Copy(archive, io.LimitReader(resp.Body, maxTemplateDownload+1))
	if err != nil {
		return fmt.Errorf("save template download: %w", err)
	}
	if n == 0 || n > maxTemplateDownload {
		return errors.New("template download is empty or exceeds the size limit")
	}
	reader, err := zip.NewReader(archive, n)
	if err != nil {
		return fmt.Errorf("open template archive: %w", err)
	}
	stage := filepath.Join(work, "site")
	if err := os.Mkdir(stage, 0755); err != nil {
		return err
	}
	if err := extractSiteTemplate(reader, stage); err != nil {
		return err
	}
	if err := os.Remove(archive.Name()); err != nil {
		return fmt.Errorf("remove staged archive: %w", err)
	}

	entries, err := os.ReadDir(stage)
	if err != nil {
		return err
	}
	if len(entries) == 1 && entries[0].IsDir() {
		stage = filepath.Join(stage, entries[0].Name())
	}

	backup := filepath.Join(work, "previous")
	hadSite := false
	if info, err := os.Lstat(htmlDir); err == nil {
		if !info.IsDir() {
			return errors.New("installed site is not a directory")
		}
		if err := os.Rename(htmlDir, backup); err != nil {
			return fmt.Errorf("backup current site: %w", err)
		}
		hadSite = true
	} else if !errors.Is(err, os.ErrNotExist) {
		return err
	}
	if err := os.Rename(stage, htmlDir); err != nil {
		if hadSite {
			if restoreErr := os.Rename(backup, htmlDir); restoreErr != nil {
				preserveBackup = true
				return errors.Join(err, fmt.Errorf("restore site from %s: %w", backup, restoreErr))
			}
		}
		return fmt.Errorf("publish template: %w", err)
	}
	if hadSite {
		// Preserve the displaced site for manual recovery after a successful switch.
		preserveBackup = true
		if m.logger != nil {
			m.logger.Infof("previous site retained at %s", backup)
		}
	}

	if m.logger != nil {
		m.logger.Info("fake site template deployed")
	}
	return nil
}

func extractSiteTemplate(reader *zip.Reader, stage string) error {
	if len(reader.File) == 0 || len(reader.File) > maxTemplateEntries {
		return errors.New("template archive has an invalid entry count")
	}
	remaining := int64(maxTemplateExpanded)
	fileCount := 0
	for _, entry := range reader.File {
		name := strings.TrimSuffix(entry.Name, "/")
		local, err := filepath.Localize(name)
		if err != nil || local == "." || strings.Contains(name, "\\") {
			return errors.New("template contains an invalid path")
		}
		if strings.HasPrefix(name, ".") || strings.Contains(name, "/.") {
			continue
		}
		destination := filepath.Join(stage, local)
		mode := entry.Mode()
		switch {
		case mode.IsDir():
			if err := os.MkdirAll(destination, 0755); err != nil {
				return err
			}
		case mode.IsRegular():
			if entry.UncompressedSize64 > uint64(remaining) {
				return errors.New("template exceeds the expanded size limit")
			}
			n, err := extractSiteFile(entry, destination, remaining)
			if err != nil {
				return err
			}
			remaining -= n
			fileCount++
		default:
			return errors.New("template contains a symbolic link or special file")
		}
	}
	if fileCount == 0 {
		return errors.New("template contains no files")
	}
	return nil
}

func extractSiteFile(entry *zip.File, destination string, limit int64) (int64, error) {
	if err := os.MkdirAll(filepath.Dir(destination), 0755); err != nil {
		return 0, err
	}
	source, err := entry.Open()
	if err != nil {
		return 0, err
	}
	defer source.Close()

	file, err := os.OpenFile(destination, os.O_CREATE|os.O_EXCL|os.O_WRONLY, 0644)
	if err != nil {
		return 0, err
	}
	n, copyErr := io.Copy(file, io.LimitReader(source, limit+1))
	if err := errors.Join(copyErr, file.Close()); err != nil {
		return 0, err
	}
	if n > limit {
		return 0, errors.New("template exceeds the expanded size limit")
	}
	return n, nil
}
