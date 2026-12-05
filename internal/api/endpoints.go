package api

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"time"
)

const maxAPIResponseBytes = 16 << 20

// FetchConfig 获取节点配置（支持 ETag 缓存）
// 返回 nil, nil 表示 304 未修改
// 提取 server_port、push_interval、pull_interval、routes、padding_scheme 等参数
func (c *Client) FetchConfig(ctx context.Context) (*NodeConfig, error) {
	resp, err := doWithRetry(ctx, func() (*http.Response, error) {
		return c.doRequest(ctx, http.MethodGet, "config", nil, c.configETag)
	}, c.logger)
	if err != nil {
		return nil, fmt.Errorf("获取节点配置失败: %w", err)
	}
	defer resp.Body.Close()

	if resp.StatusCode == http.StatusNotModified {
		c.logger.Debug("节点配置未变化 (304)")
		return nil, nil
	}

	var cfg NodeConfig
	if err := decodeAPIResponse(resp, &cfg); err != nil {
		return nil, fmt.Errorf("解析节点配置失败: %w", err)
	}
	if err := cfg.Validate(); err != nil {
		return nil, fmt.Errorf("节点配置校验失败: %w", err)
	}

	// 原样存储 ETag（含双引号，如 "abc123"）
	c.configETag = resp.Header.Get("ETag")

	c.logger.WithField("server_port", cfg.ServerPort).Info("节点配置已加载")
	return &cfg, nil
}

// FetchUsers 获取用户列表（支持 ETag 缓存）
// 返回 nil, nil 表示 304 未修改
// ETag 含双引号原样存储和发送
func (c *Client) FetchUsers(ctx context.Context) ([]User, error) {
	resp, err := doWithRetry(ctx, func() (*http.Response, error) {
		return c.doRequest(ctx, http.MethodGet, "user", nil, c.userETag)
	}, c.logger)
	if err != nil {
		return nil, fmt.Errorf("获取用户列表失败: %w", err)
	}
	defer resp.Body.Close()

	if resp.StatusCode == http.StatusNotModified {
		c.logger.Debug("用户列表未变化 (304)")
		return nil, nil
	}

	var result struct {
		Users []User `json:"users"`
	}
	if err := decodeAPIResponse(resp, &result); err != nil {
		return nil, fmt.Errorf("解析用户列表失败: %w", err)
	}
	if result.Users == nil {
		return nil, errors.New("用户列表响应缺少 users 数组")
	}

	// 原样存储 ETag（含双引号，如 "abc123"）
	c.userETag = resp.Header.Get("ETag")

	c.logger.WithField("count", len(result.Users)).Info("用户列表已更新")
	return result.Users, nil
}

// InvalidateUserETag forces the next pull to fetch a full user snapshot.
func (c *Client) InvalidateUserETag() {
	c.userETag = ""
}

// TestConnection 测试 API 连接（调用 config 接口）
func (c *Client) TestConnection() error {
	ctx, cancel := context.WithTimeout(context.Background(), 30*time.Second)
	defer cancel()
	_, err := c.FetchConfig(ctx)
	return err
}

func decodeAPIResponse(resp *http.Response, result any) error {
	if resp.StatusCode != http.StatusOK {
		return fmt.Errorf("HTTP %d", resp.StatusCode)
	}
	body, err := io.ReadAll(io.LimitReader(resp.Body, maxAPIResponseBytes+1))
	if err != nil {
		return fmt.Errorf("读取响应失败: %w", apiTransportError(err))
	}
	if len(body) > maxAPIResponseBytes {
		return fmt.Errorf("API 响应超过 %d 字节", maxAPIResponseBytes)
	}
	if err := json.Unmarshal(body, result); err != nil {
		return errors.New("API 响应 JSON 无效")
	}
	return nil
}
