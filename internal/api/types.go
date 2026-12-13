package api

import (
	"crypto/sha256"
	"encoding/hex"
	"fmt"

	"vasmax/internal/security"
)

// NodeConfig 从 xboard API 获取的节点配置
type NodeConfig struct {
	ServerPort    int         `json:"server_port"`
	ServerName    string      `json:"server_name"`
	PaddingScheme []string    `json:"padding_scheme"`
	Routes        []RouteRule `json:"routes"`
	BaseConfig    struct {
		PushInterval int `json:"push_interval"`
		PullInterval int `json:"pull_interval"`
	} `json:"base_config"`
}

// Validate checks fields that affect local listeners and polling timers.
func (c NodeConfig) Validate() error {
	if c.ServerPort != 0 {
		if err := security.ValidatePort(c.ServerPort); err != nil {
			return err
		}
	}
	if c.ServerName != "" {
		if err := security.ValidateDomain(c.ServerName); err != nil {
			return fmt.Errorf("server_name: %w", err)
		}
	}
	pull, push := c.BaseConfig.PullInterval, c.BaseConfig.PushInterval
	if pull < 0 || pull > 86400 || push < 0 || push > 86400 {
		return fmt.Errorf("poll intervals must be between 0 and 86400 seconds")
	}
	return nil
}

// RouteRule is the structured route format returned by Xboard UniProxy.
type RouteRule struct {
	ID          int      `json:"id"`
	Match       []string `json:"match"`
	Action      string   `json:"action"`
	ActionValue string   `json:"action_value,omitempty"`
}

// User 用户信息
// SpeedLimit/DeviceLimit 可以为 JSON null，使用 *int 指针类型处理
type User struct {
	ID                int    `json:"id"`
	UUID              string `json:"uuid"`
	DeviceID          string `json:"device_id,omitempty"`
	CredentialTagged  bool   `json:"-"`
	CredentialVersion int    `json:"-"`
	SpeedLimit        *int   `json:"speed_limit"`  // Mbps, nil 或 0=不限
	DeviceLimit       *int   `json:"device_limit"` // nil 或 0=不限
}

// NodeStatus 节点负载状态
type NodeStatus struct {
	CPU        float64       `json:"cpu"`
	Mem        ResourceUsage `json:"mem"`
	Swap       ResourceUsage `json:"swap"`
	Disk       ResourceUsage `json:"disk"`
	Network    NetworkUsage  `json:"network,omitempty"`
	DiskIO     DiskIOUsage   `json:"disk_io,omitempty"`
	Hostname   string        `json:"hostname,omitempty"`
	Uptime     int64         `json:"uptime,omitempty"`
	CPUModel   string        `json:"cpu_model,omitempty"`
	IPv4       string        `json:"ipv4,omitempty"`
	IPv6       string        `json:"ipv6,omitempty"`
	Goroutines int           `json:"goroutines,omitempty"`
}

// ResourceUsage 资源使用量
type ResourceUsage struct {
	Total int64 `json:"total"`
	Used  int64 `json:"used"`
}

// NetworkUsage 网络流量使用量
type NetworkUsage struct {
	Sent int64 `json:"sent"`
	Recv int64 `json:"recv"`
}

// DiskIOUsage 磁盘IO使用量
type DiskIOUsage struct {
	Read  int64 `json:"read"`
	Write int64 `json:"write"`
}

// AuthName identifies a device without exposing its credential.
func (u User) PlainAuthName() string {
	name := fmt.Sprintf("user_%d", u.ID)
	if u.DeviceID != "" {
		name += "-device_" + u.DeviceID
	}
	return name
}

func (u User) AuthName() string {
	name := u.PlainAuthName()
	if u.CredentialTagged {
		digest := sha256.Sum256([]byte(u.UUID))
		name += "-credential_" + hex.EncodeToString(digest[:8])
	}
	return name
}
