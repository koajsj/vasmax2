package core

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"strings"
	"time"

	"vasmax/pkg/downloader"
)

var releaseClient = &http.Client{
	Timeout: 15 * time.Second,
	CheckRedirect: func(*http.Request, []*http.Request) error {
		return http.ErrUseLastResponse
	},
}

// officialReleaseAsset binds the selected version and filename to the digest
// published by GitHub for the upstream release. A missing digest prevents install.
func officialReleaseAsset(ctx context.Context, repository string, filename func(tag string) string) (downloader.DownloadTask, error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, "https://api.github.com/repos/"+repository+"/releases/latest", nil)
	if err != nil {
		return downloader.DownloadTask{}, err
	}
	req.Header.Set("Accept", "application/vnd.github+json")
	res, err := releaseClient.Do(req)
	if err != nil {
		return downloader.DownloadTask{}, fmt.Errorf("读取 %s 发行元数据: %w", repository, err)
	}
	defer res.Body.Close()
	if res.StatusCode != http.StatusOK {
		return downloader.DownloadTask{}, fmt.Errorf("读取 %s 发行元数据: HTTP %d", repository, res.StatusCode)
	}
	const limit = 2 << 20
	data, err := io.ReadAll(io.LimitReader(res.Body, limit+1))
	if err != nil {
		return downloader.DownloadTask{}, fmt.Errorf("读取 %s 发行元数据: %w", repository, err)
	}
	if len(data) > limit {
		return downloader.DownloadTask{}, fmt.Errorf("%s 发行元数据过大", repository)
	}
	var release struct {
		Tag    string `json:"tag_name"`
		Assets []struct {
			Name   string `json:"name"`
			URL    string `json:"browser_download_url"`
			Digest string `json:"digest"`
		} `json:"assets"`
	}
	if err := json.Unmarshal(data, &release); err != nil || release.Tag == "" {
		return downloader.DownloadTask{}, fmt.Errorf("%s 发行元数据无效", repository)
	}
	name := filename(release.Tag)
	target := "https://github.com/" + repository + "/releases/download/" + url.PathEscape(release.Tag) + "/" + url.PathEscape(name)
	for _, asset := range release.Assets {
		if asset.Name != name || asset.URL != target {
			continue
		}
		digest, ok := strings.CutPrefix(asset.Digest, "sha256:")
		decoded, err := hex.DecodeString(digest)
		if ok && err == nil && len(decoded) == sha256.Size {
			return downloader.DownloadTask{URL: target, SHA256: digest, Name: name}, nil
		}
	}
	return downloader.DownloadTask{}, fmt.Errorf("%s 缺少 %s 的有效 SHA256", repository, name)
}
