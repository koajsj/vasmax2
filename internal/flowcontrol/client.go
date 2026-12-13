// Package flowcontrol speaks to a patched core over a private Unix socket.
package flowcontrol

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net"
	"net/http"
	"net/http/httptrace"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"sync/atomic"
	"syscall"
	"time"

	"vasmax/flowcore"
)

const maxResponse = 16 << 20

var journalID = regexp.MustCompile(`^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$`)

type Client struct {
	path string
	core string
	http *http.Client
}
type peerConnection struct {
	net.Conn
	pid int32
}
type Health struct {
	Protocol        int    `json:"protocol"`
	CoreType        string `json:"core_type"`
	JournalID       string `json:"journal_id"`
	PolicyVersion   int64  `json:"policy_version"`
	JournalBoundAck bool   `json:"journal_bound_ack"`
	BoundLease      bool   `json:"bound_lease"`
	PeerPID         int32  `json:"-"`
}
type Connection struct {
	ID            string `json:"connection_id"`
	UserID        int64  `json:"user_id"`
	DeviceID      string `json:"device_id,omitempty"`
	CoreType      string `json:"core_type"`
	Network       string `json:"network"`
	Destination   string `json:"destination,omitempty"`
	DestinationIP string `json:"destination_ip,omitempty"`
	PeerIP        string `json:"peer_ip,omitempty"`
	StartTime     int64  `json:"start_time"`
	LastSeen      int64  `json:"last_seen"`
	Status        string `json:"connection_status"`
	Upload        int64  `json:"upload_bytes"`
	Download      int64  `json:"download_bytes"`
}
type Entry struct {
	Sequence      int64  `json:"sequence"`
	Kind          string `json:"kind"`
	RecordedAt    int64  `json:"recorded_at"`
	ConnectionID  string `json:"connection_id"`
	UserID        int64  `json:"user_id"`
	DeviceID      string `json:"device_id,omitempty"`
	Network       string `json:"network"`
	Domain        string `json:"domain,omitempty"`
	DestinationIP string `json:"destination_ip,omitempty"`
	Direction     string `json:"direction,omitempty"`
	EndpointWrite bool   `json:"endpoint_write,omitempty"`
	Bytes         int64  `json:"bytes"`
	GrantID       string `json:"grant_id,omitempty"`
}
type Journal struct {
	JournalID    string  `json:"journal_id"`
	Acknowledged int64   `json:"acknowledged"`
	Items        []Entry `json:"items"`
}
type CloseRequest struct {
	Scope        string `json:"scope"`
	ConnectionID string `json:"connection_id"`
	UserID       int64  `json:"user_id"`
	DeviceID     string `json:"device_id"`
}
type CloseResult struct {
	Matched   int `json:"matched"`
	Confirmed int `json:"confirmed"`
	Remaining int `json:"remaining"`
}

func Path(core string) string { return "/etc/vasmax/flow-" + core + "/control.sock" }

func New(core string) (*Client, error) {
	if core != "xray" && core != "singbox" {
		return nil, errors.New("unknown flow core")
	}
	path := Path(core)
	dial := func(ctx context.Context, _, _ string) (net.Conn, error) {
		dir, err := os.Lstat(filepath.Dir(path))
		if err != nil || !dir.IsDir() || dir.Mode().Perm() != 0700 || !owned(dir) {
			return nil, errors.New("flow socket directory is not private")
		}
		sock, err := os.Lstat(path)
		if err != nil || sock.Mode()&os.ModeSocket == 0 || sock.Mode().Perm() != 0600 || !owned(sock) {
			return nil, errors.New("flow socket is not private")
		}
		conn, err := (&net.Dialer{Timeout: 3 * time.Second}).DialContext(ctx, "unix", path)
		if err != nil {
			return nil, err
		}
		pid, err := peerPID(conn)
		if err != nil {
			conn.Close()
			return nil, err
		}
		return &peerConnection{Conn: conn, pid: pid}, nil
	}
	return &Client{path: path, core: core, http: &http.Client{Transport: &http.Transport{DialContext: dial, DisableKeepAlives: true}, Timeout: 10 * time.Second, CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}}, nil
}
func owned(info os.FileInfo) bool {
	stat, ok := info.Sys().(*syscall.Stat_t)
	return ok && int(stat.Uid) == os.Geteuid()
}
func (c *Client) call(ctx context.Context, method, path string, body []byte, result any) error {
	req, err := http.NewRequestWithContext(ctx, method, "http://local"+path, bytes.NewReader(body))
	if err != nil {
		return err
	}
	req.Header.Set("Content-Type", "application/json")
	response, err := c.http.Do(req)
	if err != nil {
		return err
	}
	defer response.Body.Close()
	if response.StatusCode != http.StatusOK {
		return fmt.Errorf("flow core returned HTTP %d", response.StatusCode)
	}
	data, err := io.ReadAll(io.LimitReader(response.Body, maxResponse+1))
	if err != nil || len(data) > maxResponse {
		return errors.New("flow core response exceeds limit")
	}
	if err = json.Unmarshal(data, result); err != nil {
		return errors.New("invalid flow core response")
	}
	return nil
}
func (c *Client) Health(ctx context.Context) (Health, error) {
	var h Health
	var pid atomic.Int32
	ctx = httptrace.WithClientTrace(ctx, &httptrace.ClientTrace{GotConn: func(info httptrace.GotConnInfo) {
		if conn, ok := info.Conn.(*peerConnection); ok {
			pid.Store(conn.pid)
		}
	}})
	err := c.call(ctx, "GET", "/health", nil, &h)
	h.PeerPID = pid.Load()
	expected := c.core
	if expected == "singbox" {
		expected = "sing-box"
	}
	if err == nil && (h.Protocol != flowcore.ProtocolVersion || h.CoreType != expected || !journalID.MatchString(h.JournalID) || h.PeerPID <= 0) {
		err = errors.New("flow core capability mismatch")
	}
	return h, err
}
func (c *Client) Apply(ctx context.Context, raw []byte) (int64, int64, error) {
	var out struct {
		Version int64  `json:"version"`
		Pending *int64 `json:"pending_closures"`
	}
	if err := c.call(ctx, "POST", "/state", raw, &out); err != nil {
		return 0, 0, err
	}
	if out.Pending == nil || *out.Pending < 0 {
		return 0, 0, errors.New("missing or invalid flow closure count")
	}
	return out.Version, *out.Pending, nil
}
func (c *Client) Connections(ctx context.Context) ([]Connection, error) {
	var out struct {
		Items []Connection `json:"items"`
	}
	err := c.call(ctx, "GET", "/connections", nil, &out)
	if err == nil && (out.Items == nil || len(out.Items) > 2048) {
		err = errors.New("invalid flow connection snapshot")
	}
	return out.Items, err
}
func (c *Client) Close(ctx context.Context, command CloseRequest) (CloseResult, error) {
	var out CloseResult
	data, err := json.Marshal(command)
	if err == nil {
		err = c.call(ctx, "POST", "/close", data, &out)
	}
	return out, err
}
func (c *Client) Journal(ctx context.Context, after int64) (Journal, error) {
	var out Journal
	err := c.call(ctx, "GET", "/journal?endpoint_write=1&endpoint_download=1&after="+strconv.FormatInt(after, 10), nil, &out)
	if err == nil && (!journalID.MatchString(out.JournalID) || out.Items == nil || len(out.Items) > 128 || out.Acknowledged < 0) {
		err = errors.New("invalid flow journal")
	}
	return out, err
}
func (c *Client) Ack(ctx context.Context, journal string, sequence int64) error {
	if !journalID.MatchString(journal) || sequence <= 0 {
		return errors.New("invalid flow journal acknowledgement")
	}
	var out struct {
		JournalID string `json:"journal_id"`
		Sequence  int64  `json:"sequence"`
	}
	data, err := json.Marshal(map[string]any{"journal_id": journal, "sequence": sequence})
	if err != nil {
		return err
	}
	err = c.call(ctx, "POST", "/journal/ack?endpoint_write=1&endpoint_download=1", data, &out)
	if err == nil && (out.JournalID != journal || out.Sequence != sequence) {
		return errors.New("flow journal acknowledgement mismatch")
	}
	return err
}
