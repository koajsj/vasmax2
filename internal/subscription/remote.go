package subscription

import (
	"encoding/base64"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
	"strings"
	"syscall"
	"time"

	"vasmax/internal/security"
)

// RemoteSubscription 远程订阅配置
type RemoteSubscription struct {
	URL   string // 完整订阅 URL（default 格式，Base64 URI 列表）
	Alias string // 节点别名后缀
}

const remoteSubscriptionFile = "subscribe_remote/remoteSubscribeUrl"
const privateSubscriptionBase = "/etc/vasmax"

// ParseRemoteSubscription parses a new HTTPS source in the URL:alias format.
func ParseRemoteSubscription(input string) (*RemoteSubscription, error) {
	sub, err := parseStoredRemoteSubscription(input)
	if err != nil {
		return nil, err
	}
	if err := validateRemoteSubscriptionURL(sub.URL); err != nil {
		return nil, err
	}
	return sub, nil
}

// Keep older entries readable so an operator can remove them without making a request.
func parseStoredRemoteSubscription(input string) (*RemoteSubscription, error) {
	// 从末尾找最后一个冒号作为 URL 和别名的分隔符
	// 因为 URL 本身含冒号（https://），所以从右往左找
	lastColon := strings.LastIndex(input, ":")
	if lastColon < 0 {
		return nil, fmt.Errorf("格式错误，应为 URL:别名，例如 https://example.com/s/hash/default:香港")
	}
	rawURL := strings.TrimSpace(input[:lastColon])
	alias := strings.TrimSpace(input[lastColon+1:])

	if err := security.ValidateHTTPURL(rawURL); err != nil {
		return nil, fmt.Errorf("URL 必须以 http:// 或 https:// 开头")
	}
	if alias == "" || strings.ContainsAny(alias, "\r\n\x00") {
		return nil, fmt.Errorf("别名不能为空")
	}
	return &RemoteSubscription{URL: rawURL, Alias: alias}, nil
}

func validateRemoteSubscriptionURL(rawURL string) error {
	if err := security.ValidateURL(rawURL); err != nil {
		return errors.New("远程订阅必须使用 HTTPS")
	}
	parsed, err := url.Parse(rawURL)
	if err != nil || parsed.Hostname() == "" || parsed.User != nil || parsed.Fragment != "" {
		return errors.New("远程订阅 URL 必须有主机名，不能包含用户信息或片段")
	}
	return nil
}

// FetchRemote retrieves a remote subscription over verified HTTPS.
func FetchRemote(sub *RemoteSubscription) ([]byte, error) {
	if err := validateRemoteSubscriptionURL(sub.URL); err != nil {
		return nil, err
	}
	const maxRemoteSubscription = 4 << 20
	client := &http.Client{Timeout: 15 * time.Second, CheckRedirect: func(next *http.Request, previous []*http.Request) error {
		if len(previous) >= 5 || validateRemoteSubscriptionURL(next.URL.String()) != nil {
			return http.ErrUseLastResponse
		}
		next.Header.Del("Referer")
		return nil
	}}
	resp, err := client.Get(sub.URL)
	if err != nil {
		return nil, errors.New("请求远程订阅失败")
	}
	defer resp.Body.Close()
	if resp.StatusCode != http.StatusOK {
		return nil, fmt.Errorf("远程订阅返回状态码 %d", resp.StatusCode)
	}
	data, err := io.ReadAll(io.LimitReader(resp.Body, maxRemoteSubscription+1))
	if err != nil {
		return nil, errors.New("读取远程订阅内容失败")
	}
	if len(strings.TrimSpace(string(data))) == 0 {
		return nil, errors.New("远程订阅响应为空")
	}
	if len(data) > maxRemoteSubscription {
		return nil, errors.New("远程订阅超出大小限制")
	}
	return data, nil
}

// MergeRemote 合并远程订阅到本地订阅（Base64 格式）
// 远程节点追加到本地节点之后，email 标签追加服务器别名后缀
func MergeRemote(local []byte, remotes [][]byte, aliases []string) ([]byte, error) {
	// 解码本地 Base64 订阅
	localDecoded, err := base64.StdEncoding.DecodeString(string(local))
	if err != nil {
		return nil, fmt.Errorf("failed to decode local subscription: %w", err)
	}
	localURIs := strings.Split(strings.TrimSpace(string(localDecoded)), "\n")

	// 解码并追加远程订阅
	for i, remote := range remotes {
		remoteDecoded, err := base64.StdEncoding.DecodeString(strings.TrimSpace(string(remote)))
		if err != nil {
			return nil, fmt.Errorf("第 %d 个远程订阅不是有效的 Base64", i+1)
		}
		alias := ""
		if i < len(aliases) {
			alias = aliases[i]
		}
		remoteURIs := strings.Split(strings.TrimSpace(string(remoteDecoded)), "\n")
		for _, uri := range remoteURIs {
			uri = strings.TrimSpace(uri)
			if uri == "" {
				continue
			}
			parsed, err := url.Parse(uri)
			if err != nil || parsed.Scheme == "" || !strings.HasPrefix(uri, parsed.Scheme+"://") ||
				parsed.Host == "" || strings.ContainsAny(uri, " \t\r\x00") {
				return nil, fmt.Errorf("第 %d 个远程订阅包含无效节点", i+1)
			}
			// 追加别名后缀到 fragment
			if alias != "" {
				if strings.Contains(uri, "#") {
					uri = uri + "_" + alias
				} else {
					uri = uri + "#" + alias
				}
			}
			localURIs = append(localURIs, uri)
		}
	}

	merged := strings.Join(localURIs, "\n")
	return []byte(base64.StdEncoding.EncodeToString([]byte(merged))), nil
}

// LoadRemoteSubscriptions 从文件加载远程订阅列表
func LoadRemoteSubscriptions(subscribeDir string) ([]RemoteSubscription, error) {
	path := filepath.Join(privateSubscriptionBase, remoteSubscriptionFile)
	data, err := readRemoteSubscriptions(path)
	if os.IsNotExist(err) {
		// Older versions derived storage from the exporter path, including
		// its trailing slash. Reads keep that compatibility until saved.
		previous := filepath.Join(filepath.Dir(subscribeDir), remoteSubscriptionFile)
		if previous != path {
			data, err = readRemoteSubscriptions(previous)
		}
	}
	if err != nil {
		if os.IsNotExist(err) {
			return nil, nil
		}
		return nil, err
	}
	var subs []RemoteSubscription
	lines := strings.Split(strings.TrimSpace(string(data)), "\n")
	for index, line := range lines {
		line = strings.TrimSpace(line)
		if line == "" {
			continue
		}
		sub, err := parseStoredRemoteSubscription(line)
		if err != nil {
			return nil, fmt.Errorf("第 %d 行远程订阅配置无效", index+1)
		}
		subs = append(subs, *sub)
	}
	return subs, nil
}

func readRemoteSubscriptions(path string) ([]byte, error) {
	file, err := os.OpenFile(path, os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
	if err != nil {
		return nil, err
	}
	defer file.Close()
	info, err := file.Stat()
	if err != nil {
		return nil, err
	}
	owner, ok := info.Sys().(*syscall.Stat_t)
	if !ok || int(owner.Uid) != os.Geteuid() || !info.Mode().IsRegular() || info.Mode().Perm()&0077 != 0 {
		return nil, errors.New("远程订阅文件须由当前用户独占")
	}
	const maxBytes = 1 << 20
	data, err := io.ReadAll(io.LimitReader(file, maxBytes+1))
	if err != nil {
		return nil, err
	}
	if len(data) > maxBytes {
		return nil, errors.New("远程订阅配置超出大小限制")
	}
	return data, nil
}

// SaveRemoteSubscriptions 保存远程订阅列表到文件
func saveRemoteSubscriptions(subs []RemoteSubscription) error {
	path := filepath.Join(privateSubscriptionBase, remoteSubscriptionFile)
	if err := os.MkdirAll(filepath.Dir(path), 0700); err != nil {
		return err
	}
	var lines []string
	for _, sub := range subs {
		lines = append(lines, fmt.Sprintf("%s:%s", sub.URL, sub.Alias))
	}
	return security.AtomicWrite(path, []byte(strings.Join(lines, "\n")), 0600)
}
