package downloader

import (
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
	"syscall"
	"time"

	"golang.org/x/sync/errgroup"
)

// DownloadTask 下载任务
type DownloadTask struct {
	URL      string // 下载地址
	DestPath string // 目标路径
	SHA256   string // 从可信发行元数据取得的必需摘要
	Name     string // 显示名称
}

const maxDownloadSize = 256 << 20

var downloadClient = &http.Client{
	CheckRedirect: func(next *http.Request, previous []*http.Request) error {
		if len(previous) >= 5 || !validAssetURL(next.URL, true) {
			return http.ErrUseLastResponse
		}
		next.Header.Del("Referer")
		return nil
	},
}

func validAssetURL(u *url.URL, redirect bool) bool {
	if u.Scheme != "https" || u.User != nil || u.Opaque != "" || u.Fragment != "" ||
		u.Host != u.Hostname() || u.Path == "" {
		return false
	}
	switch u.Host {
	case "github.com":
		return u.RawQuery == "" && !u.ForceQuery
	case "release-assets.githubusercontent.com", "objects.githubusercontent.com":
		return redirect
	default:
		return false
	}
}

func fetchHTTPS(ctx context.Context, target string) (*http.Response, error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, target, nil)
	if err != nil || !validAssetURL(req.URL, false) {
		return nil, errors.New("下载地址必须是无凭证的 GitHub HTTPS 资源")
	}
	response, err := downloadClient.Do(req)
	if err != nil {
		return nil, errors.New("HTTPS 下载失败")
	}
	if response.StatusCode != http.StatusOK {
		response.Body.Close()
		return nil, fmt.Errorf("下载失败: HTTP %d", response.StatusCode)
	}
	return response, nil
}

// DownloadAll 并发下载多个文件，最大并发数 4
func DownloadAll(ctx context.Context, tasks []DownloadTask, progress func(name string, pct int)) error {
	g, ctx := errgroup.WithContext(ctx)
	g.SetLimit(4)

	for _, task := range tasks {
		t := task
		g.Go(func() error {
			err := DownloadOne(ctx, t)
			if err == nil && progress != nil {
				progress(t.Name, 100)
			}
			return err
		})
	}

	return g.Wait()
}

// DownloadOne 单文件下载 + SHA256 校验
func DownloadOne(ctx context.Context, task DownloadTask) error {
	expected, err := hex.DecodeString(task.SHA256)
	if err != nil || len(expected) != sha256.Size {
		return errors.New("下载前需要有效的可信 SHA256")
	}
	// 确保目标目录存在
	if err := os.MkdirAll(filepath.Dir(task.DestPath), 0755); err != nil {
		return fmt.Errorf("创建目录失败: %w", err)
	}

	// 创建临时文件（同目录，确保 rename 原子性）
	tmpFile, err := os.CreateTemp(filepath.Dir(task.DestPath), ".download-*")
	if err != nil {
		return fmt.Errorf("创建临时文件失败: %w", err)
	}
	tmpPath := tmpFile.Name()
	defer func() {
		tmpFile.Close()
		os.Remove(tmpPath) // 失败时清理
	}()

	// 下载文件
	ctx, cancel := context.WithTimeout(ctx, 10*time.Minute)
	defer cancel()
	resp, err := fetchHTTPS(ctx, task.URL)
	if err != nil {
		return err
	}
	defer resp.Body.Close()
	if resp.ContentLength > maxDownloadSize {
		return errors.New("下载文件超出大小限制")
	}

	// 边下载边计算 SHA256
	hasher := sha256.New()
	writer := io.MultiWriter(tmpFile, hasher)
	n, err := io.Copy(writer, io.LimitReader(resp.Body, maxDownloadSize+1))
	if err != nil {
		return fmt.Errorf("写入文件失败: %w", err)
	}
	if n == 0 || n > maxDownloadSize {
		return errors.New("下载文件为空或超出大小限制")
	}

	if !bytes.Equal(hasher.Sum(nil), expected) {
		return errors.New("SHA256 校验失败")
	}
	if err := tmpFile.Sync(); err != nil {
		return fmt.Errorf("持久化下载文件失败: %w", err)
	}
	if err := tmpFile.Close(); err != nil {
		return fmt.Errorf("关闭下载文件失败: %w", err)
	}

	// 原子移动到目标路径
	if err := os.Rename(tmpPath, task.DestPath); err != nil {
		return fmt.Errorf("移动文件失败: %w", err)
	}

	return nil
}

// VerifySHA256 checks an existing staged asset before a generation is reused.
func VerifySHA256(path, digest string) error {
	expected, err := hex.DecodeString(digest)
	if err != nil || len(expected) != sha256.Size {
		return errors.New("需要有效的可信 SHA256")
	}
	f, err := os.OpenFile(path, os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
	if err != nil {
		return err
	}
	defer f.Close()
	info, err := f.Stat()
	if err != nil {
		return err
	}
	if !info.Mode().IsRegular() || info.Mode().Perm()&0022 != 0 || info.Size() <= 0 || info.Size() > maxDownloadSize {
		return errors.New("现有资产类型、权限或大小无效")
	}
	hash := sha256.New()
	n, err := io.Copy(hash, io.LimitReader(f, maxDownloadSize+1))
	if err != nil {
		return err
	}
	if n == 0 || n > maxDownloadSize || !bytes.Equal(hash.Sum(nil), expected) {
		return errors.New("现有资产大小或 SHA256 校验失败")
	}
	return nil
}
