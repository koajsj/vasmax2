package api

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"strconv"
	"strings"
	"time"

	"github.com/sirupsen/logrus"

	"vasmax/internal/security"
)

// Client xboard API 客户端
// API 基础路径: {baseURL}/api/v1/server/UniProxy/ （默认）
// 或自定义前缀: {baseURL}/{customPrefix}/v1/server/UniProxy/
// 兼容接口使用查询参数认证。流量批次使用 Authorization 请求头。
type Client struct {
	httpClient *http.Client // 30 秒超时，启用 TLS 验证
	baseURL    string
	token      string
	nodeID     int
	nodeType   string
	apiPrefix  string // 自定义 API 路径前缀，为空则使用默认 "api"
	userETag   string // 用户列表 ETag（含双引号，原样存储和发送）
	configETag string // 节点配置 ETag
	logger     *logrus.Logger
}

// NewClient 创建 API 客户端
func NewClient(baseURL, token string, nodeID int, nodeType string, logger *logrus.Logger) *Client {
	return &Client{
		httpClient: &http.Client{Timeout: 30 * time.Second, CheckRedirect: checkLegacyRedirect},
		baseURL:    baseURL,
		token:      token,
		nodeID:     nodeID,
		nodeType:   nodeType,
		logger:     logger,
	}
}

// SetAPIPrefix 设置自定义 API 路径前缀
func (c *Client) SetAPIPrefix(prefix string) {
	c.apiPrefix = strings.Trim(strings.TrimSpace(prefix), "/")
}

// buildURL 构建完整的 API URL（含查询参数）
func (c *Client) buildURL(path string) string {
	fullURL := c.uniProxyEndpoint() + "/" + path
	params := url.Values{}
	if path != legacyTrafficBatchPath {
		params.Set("token", c.token)
	}
	params.Set("node_id", strconv.Itoa(c.nodeID))
	params.Set("node_type", c.nodeType)
	return fullURL + "?" + params.Encode()
}

func (c *Client) uniProxyEndpoint() string {
	prefix := c.apiPrefix
	if prefix == "" {
		prefix = "api"
	}
	return fmt.Sprintf("%s/%s/v1/server/UniProxy", strings.TrimRight(c.baseURL, "/"), prefix)
}

func (c *Client) doRequest(ctx context.Context, method, path string, body []byte, etag string) (*http.Response, error) {
	if err := security.ValidatePanelURL(c.baseURL, false); err != nil {
		return nil, err
	}
	if ctx == nil {
		ctx = context.Background()
	}

	var bodyReader io.Reader
	if body != nil {
		bodyReader = bytes.NewReader(body)
	}

	req, err := http.NewRequestWithContext(ctx, method, c.buildURL(path), bodyReader)
	if err != nil {
		return nil, errors.New("创建 API 请求失败")
	}

	if method == http.MethodPost {
		req.Header.Set("Content-Type", "application/json")
	}
	if path == legacyTrafficBatchPath {
		req.Header.Set("Authorization", "Bearer "+c.token)
	}
	if etag != "" {
		req.Header.Set("If-None-Match", etag)
	}

	resp, err := c.httpClient.Do(req)
	if err != nil {
		return nil, apiTransportError(err)
	}
	return resp, nil
}

func checkLegacyRedirect(req *http.Request, via []*http.Request) error {
	origin := via[0].URL
	target := req.URL
	if len(via) >= 10 || req.Method != via[0].Method || target.User != nil || target.Scheme != origin.Scheme ||
		asciiLowerHost(target.Hostname()) != asciiLowerHost(origin.Hostname()) || effectivePort(target) != effectivePort(origin) {
		return http.ErrUseLastResponse
	}
	// net/http automatically derives this header from the previous URL.
	req.Header.Del("Referer")
	return nil
}

func asciiLowerHost(host string) string {
	return strings.Map(func(r rune) rune {
		if r >= 'A' && r <= 'Z' {
			return r + 'a' - 'A'
		}
		return r
	}, host)
}

func effectivePort(u *url.URL) string {
	if port := u.Port(); port != "" {
		return port
	}
	if u.Scheme == "https" {
		return "443"
	}
	return "80"
}

func apiTransportError(err error) error {
	switch {
	case errors.Is(err, context.Canceled):
		return context.Canceled
	case errors.Is(err, context.DeadlineExceeded):
		return context.DeadlineExceeded
	default:
		// A transport error may contain the request URL or a panel-supplied value.
		return errors.New("API 传输失败")
	}
}
