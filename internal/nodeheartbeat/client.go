// Package nodeheartbeat reports managed VasmaX daemon liveness to Xboard-Plus.
package nodeheartbeat

import (
	"bytes"
	"context"
	"crypto/hmac"
	"crypto/rand"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"syscall"
	"time"

	"github.com/sirupsen/logrus"

	"vasmax/internal/security"
)

const (
	heartbeatInterval  = time.Minute
	requestTimeout     = 10 * time.Second
	responseLimit      = 16 * 1024 * 1024
	heartbeatBody      = `{"capabilities":["heartbeat"]}`
	auditHeartbeatBody = `{"capabilities":["heartbeat","xray_audit"]}`
	serverPath         = "/v2/server/vasmax/"
)

var (
	keyIDPattern = regexp.MustCompile(`^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$`)
	keyPattern   = regexp.MustCompile(`^[0-9a-f]{64}$`)
)

// Client sends node heartbeat requests using its own HTTP client.
type Client struct {
	endpoint   string // base and versioned server path, including the trailing slash
	keyID      string
	key        [32]byte
	httpClient *http.Client
}

type heartbeatResponse struct {
	ServerID   int64 `json:"server_id"`
	LastSeenAt int64 `json:"last_seen_at"`
}

// New prepares an HTTPS heartbeat sender from the managed panel configuration.
func New(baseURL, apiPrefix, keyID, secretFile string) (*Client, error) {
	if security.ValidateURL(baseURL) != nil {
		return nil, errors.New("node heartbeat requires a valid HTTPS api_host")
	}
	base, err := url.Parse(baseURL)
	if err != nil || base.Hostname() == "" || base.User != nil || base.ForceQuery || base.RawQuery != "" || strings.Contains(baseURL, "#") {
		return nil, errors.New("node heartbeat api_host must have a hostname and omit credentials, query, and fragment")
	}
	if err := security.ValidateAPIPrefix(apiPrefix); err != nil {
		return nil, errors.New("node heartbeat api_prefix is invalid")
	}
	prefix := security.NormalizeAPIPrefix(apiPrefix)
	if prefix == "" {
		prefix = "api"
	}
	if !keyIDPattern.MatchString(keyID) {
		return nil, errors.New("node_heartbeat.key_id must be a lowercase UUID")
	}
	key, err := readKey(secretFile)
	if err != nil {
		return nil, err
	}
	return &Client{
		endpoint: strings.TrimRight(base.String(), "/") + "/" + prefix + serverPath,
		keyID:    keyID,
		key:      key,
		httpClient: &http.Client{
			Transport: &http.Transport{
				Proxy:             http.ProxyFromEnvironment,
				ForceAttemptHTTP2: true,
				IdleConnTimeout:   90 * time.Second,
			},
			Timeout: requestTimeout,
			CheckRedirect: func(*http.Request, []*http.Request) error {
				return http.ErrUseLastResponse
			},
		},
	}, nil
}

func readKey(path string) ([32]byte, error) {
	var key [32]byte
	if !filepath.IsAbs(path) {
		return key, errors.New("node_heartbeat.secret_file must be an absolute path")
	}
	file, err := os.OpenFile(path, os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
	if err != nil {
		return key, errors.New("cannot open node_heartbeat.secret_file as a regular file without following symlinks")
	}
	defer file.Close()
	info, err := file.Stat()
	if err != nil || !info.Mode().IsRegular() {
		return key, errors.New("node_heartbeat.secret_file must be a regular file")
	}
	stat, ok := info.Sys().(*syscall.Stat_t)
	if !ok || int(stat.Uid) != os.Geteuid() || (info.Mode().Perm() != 0o400 && info.Mode().Perm() != 0o600) {
		return key, errors.New("node_heartbeat.secret_file must be owned by VasmaX with permissions 0400 or 0600")
	}
	buf, err := io.ReadAll(io.LimitReader(file, hex.EncodedLen(len(key))+2))
	defer clear(buf)
	encoded := bytes.TrimSuffix(buf, []byte{'\n'})
	if err != nil || !keyPattern.Match(encoded) {
		return key, errors.New("node_heartbeat.secret_file must contain 64 lowercase hex characters")
	}
	if _, err := hex.Decode(key[:], encoded); err != nil {
		return key, errors.New("node_heartbeat.secret_file could not be decoded")
	}
	return key, nil
}

func (c *Client) newRequest(ctx context.Context, endpoint string, body []byte, now time.Time, nonce string) (*http.Request, error) {
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, c.endpoint+endpoint, bytes.NewReader(body))
	if err != nil {
		return nil, errors.New("could not create signed node request")
	}
	// A signed request is single-use. Each heartbeat constructs a fresh nonce.
	req.GetBody = nil
	timestamp := strconv.FormatInt(now.Unix(), 10)
	bodyDigest := sha256.Sum256(body)
	canonical := strings.Join([]string{
		"vasmax-node-v1", req.Method, req.URL.EscapedPath(), c.keyID,
		timestamp, nonce, hex.EncodeToString(bodyDigest[:]),
	}, "\n")
	signature := hmac.New(sha256.New, c.key[:])
	signature.Write([]byte(canonical))
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Accept", "application/json")
	req.Header.Set("X-VasmaX-Key-Id", c.keyID)
	req.Header.Set("X-VasmaX-Timestamp", timestamp)
	req.Header.Set("X-VasmaX-Nonce", nonce)
	req.Header.Set("X-VasmaX-Signature", hex.EncodeToString(signature.Sum(nil)))
	return req, nil
}

func (c *Client) post(ctx context.Context, endpoint string, body []byte) ([]byte, error) {
	var nonce [16]byte
	if _, err := rand.Read(nonce[:]); err != nil {
		return nil, errors.New("could not generate signed node request nonce")
	}
	nonceHex := hex.EncodeToString(nonce[:])
	req, err := c.newRequest(ctx, endpoint, body, time.Now(), nonceHex)
	if err != nil {
		return nil, err
	}
	req.Header.Set("X-VasmaX-Response-Signing", "v1")
	res, err := c.httpClient.Do(req)
	if err != nil {
		if errors.Is(err, context.DeadlineExceeded) {
			return nil, errors.New("signed node HTTPS request timed out")
		}
		return nil, errors.New("signed node HTTPS request failed")
	}
	defer res.Body.Close()
	if res.StatusCode != http.StatusOK {
		return nil, fmt.Errorf("signed node request returned HTTP %d", res.StatusCode)
	}
	data, err := io.ReadAll(io.LimitReader(res.Body, responseLimit+1))
	if err != nil || len(data) > responseLimit {
		return nil, errors.New("could not read bounded signed node response")
	}
	signatures := res.Header.Values("X-VasmaX-Response-Signature")
	if len(signatures) != 1 || !keyPattern.MatchString(signatures[0]) {
		return nil, errors.New("missing or malformed node response signature")
	}
	signature, err := hex.DecodeString(signatures[0])
	if err != nil {
		return nil, errors.New("invalid node response signature")
	}
	digest := sha256.Sum256(data)
	canonical := strings.Join([]string{
		"vasmax-node-response-v1", req.Method, req.URL.EscapedPath(), c.keyID,
		nonceHex, hex.EncodeToString(digest[:]),
	}, "\n")
	mac := hmac.New(sha256.New, c.key[:])
	mac.Write([]byte(canonical))
	if !hmac.Equal(signature, mac.Sum(nil)) {
		return nil, errors.New("invalid node response signature")
	}
	return data, nil
}

func (c *Client) send(ctx context.Context, auditActive bool) (heartbeatResponse, error) {
	body := heartbeatBody
	if auditActive {
		body = auditHeartbeatBody
	}
	data, err := c.post(ctx, "heartbeat", []byte(body))
	if err != nil {
		return heartbeatResponse{}, err
	}
	var envelope struct {
		Data heartbeatResponse `json:"data"`
	}
	if err := json.Unmarshal(data, &envelope); err != nil || envelope.Data.ServerID <= 0 || envelope.Data.LastSeenAt <= 0 {
		return heartbeatResponse{}, errors.New("heartbeat response is invalid")
	}
	return envelope.Data, nil
}

// Run sends a heartbeat immediately and every minute while ctx is active.
func (c *Client) Run(ctx context.Context, logger *logrus.Logger, auditActive func() bool) {
	ticker := time.NewTicker(heartbeatInterval)
	defer ticker.Stop()
	defer c.httpClient.CloseIdleConnections()
	for ctx.Err() == nil {
		result, err := c.send(ctx, auditActive != nil && auditActive())
		if ctx.Err() != nil {
			return
		}
		if err != nil {
			logger.WithError(err).Warn("Xboard-Plus 节点心跳上报失败")
		} else {
			logger.WithFields(logrus.Fields{
				"server_id":    result.ServerID,
				"last_seen_at": result.LastSeenAt,
			}).Debug("Xboard-Plus 已接收节点心跳")
		}
		select {
		case <-ctx.Done():
			return
		case <-ticker.C:
		}
	}
}

// SendTraffic submits an already persisted batch through the signed node channel.
func (c *Client) SendTraffic(ctx context.Context, body []byte) ([]byte, error) {
	if len(body) == 0 || len(body) > 131072 {
		return nil, errors.New("invalid traffic batch size")
	}
	return c.post(ctx, "traffic", body)
}
