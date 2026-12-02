package nodeheartbeat

import (
	"context"
	"encoding/hex"
	"encoding/json"
	"errors"
	"sort"
	"time"

	"github.com/sirupsen/logrus"
	"golang.org/x/sync/errgroup"

	"vasmax/internal/singboxconn"
)

const visibleConnections = 300

type connectionCommand struct {
	ID           string `json:"id"`
	Scope        string `json:"scope"`
	ConnectionID string `json:"connection_id"`
	UserID       int64  `json:"user_id"`
	DeviceID     string `json:"device_id"`
	TTLSeconds   int    `json:"ttl_seconds"`
}

type connectionReceipt struct {
	ID        string `json:"id"`
	Status    string `json:"status"`
	Matched   int    `json:"matched"`
	Confirmed int    `json:"confirmed"`
	Remaining *int   `json:"remaining"`
}

// RunConnections publishes bounded inventory and consumes single-use commands
// over the same authenticated channel as the managed node heartbeat.
func (c *Client) RunConnections(ctx context.Context, logger *logrus.Logger, secretFile, caFile, nodeType string) {
	key, err := readKey(secretFile)
	if err != nil || key == c.key {
		logger.Warn("sing-box 连接管理需要独立的本机 API 密钥文件")
		return
	}
	core, err := singboxconn.New(hex.EncodeToString(key[:]), nodeType, caFile)
	clear(key[:])
	if err != nil {
		logger.WithError(err).Warn("sing-box 连接管理未启用")
		return
	}
	defer core.CloseIdleConnections()
	ticker := time.NewTicker(10 * time.Second)
	defer ticker.Stop()
	var receipt *connectionReceipt
	for ctx.Err() == nil {
		connections, err := core.Snapshot(ctx)
		rows := make([]singboxconn.Connection, 0, len(connections))
		for _, conn := range connections {
			rows = append(rows, conn)
		}
		sort.Slice(rows, func(i, j int) bool { return rows[i].ID < rows[j].ID })
		rows = rows[:min(len(rows), visibleConnections)]
		body, _ := json.Marshal(struct {
			Available   bool                     `json:"available"`
			Count       int                      `json:"count"`
			Connections []singboxconn.Connection `json:"connections"`
			Receipt     *connectionReceipt       `json:"receipt,omitempty"`
		}{err == nil, len(connections), rows, receipt})
		data, pollErr := c.post(ctx, "connections", body)
		var response struct {
			Data struct {
				Command *connectionCommand `json:"command"`
			} `json:"data"`
		}
		if pollErr == nil {
			pollErr = json.Unmarshal(data, &response)
		}
		if pollErr != nil && ctx.Err() == nil {
			logger.Debug("sing-box 连接控制同步待重试")
		}
		if pollErr == nil {
			receipt = nil
			if command := response.Data.Command; command != nil {
				receipt = executeDisconnect(ctx, core, *command)
			}
		}
		select {
		case <-ctx.Done():
			return
		case <-ticker.C:
		}
	}
}

func executeDisconnect(ctx context.Context, core *singboxconn.Client, cmd connectionCommand) *connectionReceipt {
	result := &connectionReceipt{ID: cmd.ID, Status: "failed"}
	if !singboxconn.ConnectionID.MatchString(cmd.ID) || cmd.UserID <= 0 ||
		cmd.TTLSeconds < 20 || cmd.TTLSeconds > 25 ||
		(cmd.Scope != "connection" && cmd.Scope != "account" && cmd.Scope != "device") {
		return result
	}
	ctx, cancel := context.WithTimeout(ctx, time.Duration(cmd.TTLSeconds)*time.Second)
	defer cancel()
	connections, err := core.Snapshot(ctx)
	if err != nil {
		return result
	}
	targets := make([]string, 0)
	for id, conn := range connections {
		if cmd.matches(conn) {
			targets = append(targets, id)
		}
	}
	result.Matched = len(targets)
	if len(targets) == 0 {
		remaining := 0
		result.Remaining = &remaining
		result.Status = "no_match"
		return result
	}
	// Commands are single-dispatch. Reserve time to verify even when the
	// initial set is large or the local API is slow.
	closeCtx, stop := context.WithTimeout(ctx, 8*time.Second)
	var group errgroup.Group
	group.SetLimit(8)
	acknowledged := make([]bool, len(targets))
	for i, id := range targets {
		if closeCtx.Err() != nil {
			break
		}
		group.Go(func() error {
			acknowledged[i] = core.Close(closeCtx, id) == nil
			return nil
		})
	}
	_ = group.Wait()
	stop()
	after, err := core.Snapshot(ctx)
	if err != nil {
		return result
	}
	for i, id := range targets {
		if _, exists := after[id]; acknowledged[i] && !exists {
			result.Confirmed++
		}
	}
	remaining := 0
	for _, conn := range after {
		if cmd.matches(conn) {
			remaining++
		}
	}
	result.Remaining = &remaining
	result.Status = "partial"
	if result.Confirmed == result.Matched && remaining == 0 {
		result.Status = "observed_absent"
	}
	return result
}

func (cmd connectionCommand) matches(conn singboxconn.Connection) bool {
	if conn.UserID != cmd.UserID {
		return false
	}
	switch cmd.Scope {
	case "connection":
		return conn.ID == cmd.ConnectionID && conn.DeviceID == cmd.DeviceID
	case "device":
		return conn.DeviceID != "" && conn.DeviceID == cmd.DeviceID
	case "account":
		return true
	}
	return false
}
