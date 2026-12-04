package api

import (
	"context"
	"crypto/sha256"
	"encoding/json"
	"fmt"
	"io"
	"net/http"
	"strconv"
)

const legacyTrafficBatchPath = "push-batch"

// TrafficScope binds the outbox to a panel and node across token rotation.
func (c *Client) TrafficScope() string {
	identity := fmt.Sprintf("%s\n%d\n%s", c.uniProxyEndpoint(), c.nodeID, c.nodeType)
	return fmt.Sprintf("%x", sha256.Sum256([]byte(identity)))
}

// PushTrafficBatch sends a durable payload. Older panels return a client error
// and the batch remains in the outbox until the panel is upgraded.
func (c *Client) PushTrafficBatch(ctx context.Context, body []byte) ([]byte, error) {
	resp, err := doWithRetry(ctx, func() (*http.Response, error) {
		return c.doRequest(ctx, http.MethodPost, legacyTrafficBatchPath, body, "")
	}, c.logger)
	if err != nil {
		return nil, err
	}
	defer resp.Body.Close()

	if resp.StatusCode != http.StatusOK {
		return nil, fmt.Errorf("流量批次上报失败，状态码 %d", resp.StatusCode)
	}
	const maxACK = 4096
	ack, err := io.ReadAll(io.LimitReader(resp.Body, maxACK+1))
	if err != nil || len(ack) > maxACK {
		return nil, fmt.Errorf("无法读取流量批次确认")
	}
	return ack, nil
}

// PushAlive 上报在线用户
// data 格式: map[user_id][]string -> {"user_id": ["ip1_nodeId", "ip2_nodeId"]}
// IP 必须附加 "_{node_id}" 后缀
func (c *Client) PushAlive(ctx context.Context, data map[int][]string) error {
	if len(data) == 0 {
		return nil
	}

	payload := make(map[string][]string, len(data))
	for uid, ips := range data {
		payload[strconv.Itoa(uid)] = ips
	}

	body, err := json.Marshal(payload)
	if err != nil {
		return fmt.Errorf("序列化在线数据失败: %w", err)
	}

	resp, err := doWithRetry(ctx, func() (*http.Response, error) {
		return c.doRequest(ctx, http.MethodPost, "alive", body, "")
	}, c.logger)
	if err != nil {
		return fmt.Errorf("上报在线数据失败: %w", err)
	}
	defer resp.Body.Close()

	if resp.StatusCode != http.StatusOK {
		return fmt.Errorf("上报在线数据失败, 状态码: %d", resp.StatusCode)
	}
	drainPushResponse(resp.Body)

	c.logger.WithField("users", len(data)).Info("在线数据已上报")
	return nil
}

// FetchAliveList 获取全局在线设备数量
// 返回格式: {"alive": {"user_id": count}} -> map[int]int
// 仅包含 device_limit > 0 的用户
func (c *Client) FetchAliveList(ctx context.Context) (map[int]int, error) {
	resp, err := doWithRetry(ctx, func() (*http.Response, error) {
		return c.doRequest(ctx, http.MethodGet, "alivelist", nil, "")
	}, c.logger)
	if err != nil {
		return nil, fmt.Errorf("获取在线设备数失败: %w", err)
	}
	defer resp.Body.Close()

	var result struct {
		Alive map[string]int `json:"alive"`
	}
	if err := decodeAPIResponse(resp, &result); err != nil {
		return nil, fmt.Errorf("解析在线设备数失败: %w", err)
	}

	aliveMap := make(map[int]int, len(result.Alive))
	for uidStr, count := range result.Alive {
		uid, err := strconv.Atoi(uidStr)
		if err != nil {
			continue
		}
		aliveMap[uid] = count
	}

	return aliveMap, nil
}

// PushStatus 上报节点负载状态
// 包含 cpu/mem/swap/disk
func (c *Client) PushStatus(ctx context.Context, status *NodeStatus) error {
	body, err := json.Marshal(status)
	if err != nil {
		return fmt.Errorf("序列化状态数据失败: %w", err)
	}

	resp, err := doWithRetry(ctx, func() (*http.Response, error) {
		return c.doRequest(ctx, http.MethodPost, "status", body, "")
	}, c.logger)
	if err != nil {
		return fmt.Errorf("上报节点状态失败: %w", err)
	}
	defer resp.Body.Close()

	if resp.StatusCode != http.StatusOK {
		return fmt.Errorf("上报节点状态失败, 状态码: %d", resp.StatusCode)
	}
	drainPushResponse(resp.Body)

	return nil
}

func drainPushResponse(body io.Reader) {
	// Reuse the connection for small responses without reading an unlimited body.
	_, _ = io.CopyN(io.Discard, body, 4096)
}
