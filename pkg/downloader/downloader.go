package downloader

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"strings"
	"time"

	"golang.org/x/sync/errgroup"
)

// DownloadTask 下载任务
type DownloadTask struct {
	URL       string // 下载地址
	DestPath  string // 目标路径
	SHA256URL string // SHA256 校验文件 URL（可选）
	SHA256    string // 已从发行元数据取得的摘要（可选）
	Name      string // 显示名称
}

const maxDownloadSize = 256 << 20

var downloadClient = &http.Client{
	CheckRedirect: func(next *http.Request, previous []*http.Request) error {
		if len(previous) >= 5 || next.URL.Scheme != "https" || next.URL.User != nil {
			return http.ErrUseLastResponse
		}
		next.Header.Del("Referer")
		return nil
	},
}

func fetchHTTPS(ctx context.Context, target string) (*http.Response, error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, target, nil)
	if err != nil || req.URL.Scheme != "https" || req.URL.User != nil || req.URL.Hostname() == "" {
		return nil, errors.New("下载地址必须使用 HTTPS 且不含凭证")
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

	expectedHash := task.SHA256
	if expectedHash == "" && task.SHA256URL != "" {
		expectedHash, err = fetchExpectedHash(ctx, task.SHA256URL, filepath.Base(task.DestPath))
		if err != nil {
			return fmt.Errorf("获取 SHA256 校验值失败: %w", err)
		}
	}
	if expectedHash != "" && !strings.EqualFold(hex.EncodeToString(hasher.Sum(nil)), expectedHash) {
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

// fetchExpectedHash 从 SHA256 校验文件获取期望的哈希值
func fetchExpectedHash(ctx context.Context, sha256URL, filename string) (string, error) {
	ctx, cancel := context.WithTimeout(ctx, 30*time.Second)
	defer cancel()
	resp, err := fetchHTTPS(ctx, sha256URL)
	if err != nil {
		return "", err
	}
	defer resp.Body.Close()

	const maxDigestSize = 64 << 10
	body, err := io.ReadAll(io.LimitReader(resp.Body, maxDigestSize+1))
	if err != nil {
		return "", err
	}
	if len(body) > maxDigestSize {
		return "", errors.New("SHA256 文件超出大小限制")
	}

	// 解析 SHA256SUMS 格式: "hash  filename" 或纯 hash
	lines := strings.Split(strings.TrimSpace(string(body)), "\n")
	for _, line := range lines {
		parts := strings.Fields(line)
		if len(parts) == 0 || len(parts[0]) != 2*sha256.Size {
			continue
		}
		if _, err := hex.DecodeString(parts[0]); err != nil {
			continue
		}
		if (len(parts) == 2 && strings.TrimPrefix(parts[1], "*") == filename) || (len(parts) == 1 && len(lines) == 1) {
			return parts[0], nil
		}
	}

	return "", fmt.Errorf("未找到 %s 的校验值", filename)
}
