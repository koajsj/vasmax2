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

type releaseAssetIdentity struct {
	ID     uint64 `json:"asset_id"`
	Name   string `json:"name"`
	SHA256 string `json:"sha256"`
}

type releaseIdentity struct {
	ID        uint64                 `json:"release_id"`
	Tag       string                 `json:"tag"`
	Immutable bool                   `json:"upstream_immutable"`
	Assets    []releaseAssetIdentity `json:"assets"`
}

// officialReleaseAsset binds the selected version and filename to the digest
// published by GitHub for the upstream release. A missing digest prevents install.
func officialReleaseAsset(ctx context.Context, repository string, filename func(tag string) string) (downloader.DownloadTask, error) {
	tasks, _, err := officialReleaseAssets(ctx, repository, func(tag string) []string { return []string{filename(tag)} })
	if err != nil {
		return downloader.DownloadTask{}, err
	}
	return tasks[0], nil
}

func officialReleaseAssets(ctx context.Context, repository string, filenames func(tag string) []string) ([]downloader.DownloadTask, releaseIdentity, error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodGet, "https://api.github.com/repos/"+repository+"/releases/latest", nil)
	if err != nil {
		return nil, releaseIdentity{}, err
	}
	req.Header.Set("Accept", "application/vnd.github+json")
	res, err := releaseClient.Do(req)
	if err != nil {
		return nil, releaseIdentity{}, fmt.Errorf("读取 %s 发行元数据: %w", repository, err)
	}
	defer res.Body.Close()
	if res.StatusCode != http.StatusOK {
		return nil, releaseIdentity{}, fmt.Errorf("读取 %s 发行元数据: HTTP %d", repository, res.StatusCode)
	}
	const limit = 2 << 20
	data, err := io.ReadAll(io.LimitReader(res.Body, limit+1))
	if err != nil {
		return nil, releaseIdentity{}, fmt.Errorf("读取 %s 发行元数据: %w", repository, err)
	}
	if len(data) > limit {
		return nil, releaseIdentity{}, fmt.Errorf("%s 发行元数据过大", repository)
	}
	var release struct {
		ID        uint64 `json:"id"`
		Tag       string `json:"tag_name"`
		Immutable bool   `json:"immutable"`
		Assets    []struct {
			ID     uint64 `json:"id"`
			Name   string `json:"name"`
			State  string `json:"state"`
			URL    string `json:"browser_download_url"`
			Digest string `json:"digest"`
		} `json:"assets"`
	}
	if err := json.Unmarshal(data, &release); err != nil || release.ID == 0 || release.Tag == "" {
		return nil, releaseIdentity{}, fmt.Errorf("%s 发行元数据无效", repository)
	}
	identity := releaseIdentity{ID: release.ID, Tag: release.Tag, Immutable: release.Immutable}
	seenAssets := make(map[uint64]bool)
	tasks := make([]downloader.DownloadTask, 0)
	for _, name := range filenames(release.Tag) {
		target := "https://github.com/" + repository + "/releases/download/" + url.PathEscape(release.Tag) + "/" + url.PathEscape(name)
		var found *downloader.DownloadTask
		for _, asset := range release.Assets {
			if asset.Name != name || asset.URL != target {
				continue
			}
			digest, ok := strings.CutPrefix(asset.Digest, "sha256:")
			decoded, err := hex.DecodeString(digest)
			if !ok || err != nil || len(decoded) != sha256.Size || found != nil || asset.ID == 0 || asset.State != "uploaded" || seenAssets[asset.ID] {
				return nil, releaseIdentity{}, fmt.Errorf("%s 的 %s SHA256 无效或不唯一", repository, name)
			}
			seenAssets[asset.ID] = true
			identity.Assets = append(identity.Assets, releaseAssetIdentity{ID: asset.ID, Name: name, SHA256: digest})
			found = &downloader.DownloadTask{URL: target, SHA256: digest, Name: name}
		}
		if found == nil {
			return nil, releaseIdentity{}, fmt.Errorf("%s 缺少 %s 的有效 SHA256", repository, name)
		}
		tasks = append(tasks, *found)
	}
	return tasks, identity, nil
}
