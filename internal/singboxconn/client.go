// Package singboxconn reads and closes routed flows through the sing-box 1.14 API.
package singboxconn

import (
	"bytes"
	"context"
	"crypto/tls"
	"crypto/x509"
	"encoding/binary"
	"errors"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"regexp"
	"strconv"
	"strings"
	"time"

	"google.golang.org/protobuf/encoding/protowire"
)

const (
	serviceURL = "https://127.0.0.1:10087/daemon.StartedService/"
	frameLimit = 16 << 20
)

var (
	ConnectionID = regexp.MustCompile(`^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$`)
	authName     = regexp.MustCompile(`^user_([1-9][0-9]{0,9})(?:-device_([a-f0-9]{32}))?(?:-anytls)?$`)
	errWire      = errors.New("invalid sing-box API response")
)

type Connection struct {
	ID       string `json:"connection_id"`
	UserID   int64  `json:"user_id"`
	DeviceID string `json:"device_id,omitempty"`
	Network  string `json:"network"`
}

type Client struct {
	http   *http.Client
	secret string
	tag    string
	kind   string
}

// New restricts the local API to a registered managed inbound. Its endpoint
// cannot be overridden by a panel command or intercepted by an environment proxy.
func New(secret, nodeType, caFile string) (*Client, error) {
	tag := strings.ToLower(nodeType)
	switch tag {
	case "hysteria":
		tag = "hysteria2"
	case "socks":
		tag = "socks5"
	}
	kind := tag
	switch tag {
	case "hysteria2", "tuic", "anytls":
	case "socks5":
		kind = "socks"
	default:
		return nil, errors.New("node type does not expose managed sing-box flow identities")
	}
	if !filepath.IsAbs(caFile) {
		return nil, errors.New("sing-box connection API requires an absolute CA path")
	}
	pem, err := os.ReadFile(caFile)
	roots := x509.NewCertPool()
	if err != nil || !roots.AppendCertsFromPEM(pem) {
		return nil, errors.New("could not read the dedicated sing-box connection API CA")
	}
	protocols := new(http.Protocols)
	protocols.SetHTTP2(true)
	return &Client{
		http: &http.Client{
			Transport: &http.Transport{
				Protocols: protocols, IdleConnTimeout: 30 * time.Second,
				TLSClientConfig: &tls.Config{RootCAs: roots, MinVersion: tls.VersionTLS12},
			},
			CheckRedirect: func(*http.Request, []*http.Request) error {
				return http.ErrUseLastResponse
			},
			Timeout: 4 * time.Second,
		},
		secret: secret, tag: tag, kind: kind,
	}, nil
}

func (c *Client) CloseIdleConnections() { c.http.CloseIdleConnections() }

func (c *Client) rpc(ctx context.Context, method string, payload []byte) (*http.Response, error) {
	frame := binary.BigEndian.AppendUint32([]byte{0}, uint32(len(payload)))
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, serviceURL+method, bytes.NewReader(append(frame, payload...)))
	if err != nil {
		return nil, errWire
	}
	req.Header.Set("Authorization", "Bearer "+c.secret)
	req.Header.Set("Content-Type", "application/grpc")
	req.Header.Set("TE", "trailers")
	req.Header.Set("grpc-timeout", "4S")
	res, err := c.http.Do(req)
	if err != nil {
		return nil, errors.New("sing-box connection API is unavailable")
	}
	if res.StatusCode != http.StatusOK || res.ProtoMajor != 2 || !strings.HasPrefix(res.Header.Get("Content-Type"), "application/grpc") {
		res.Body.Close()
		return nil, errWire
	}
	return res, nil
}

// Snapshot reads only the initial full state. Closed history, unrecognized
// identities and auxiliary inbound traffic never become control targets.
func (c *Client) Snapshot(ctx context.Context) (map[string]Connection, error) {
	res, err := c.rpc(ctx, "SubscribeConnections", nil)
	if err != nil {
		return nil, err
	}
	defer res.Body.Close()
	msg, err := readFrame(res.Body)
	if err != nil {
		return nil, err
	}
	active := make(map[string]Connection)
	var reset bool
	err = fields(msg, func(num protowire.Number, data []byte, value uint64) error {
		switch num {
		case 1: // ConnectionEvents.events
			conn, err := c.parseEvent(data)
			if err != nil {
				return err
			}
			if conn.ID != "" {
				active[conn.ID] = conn
			}
		case 2: // ConnectionEvents.reset
			reset = value == 1
		}
		return nil
	})
	if err != nil || !reset {
		return nil, errWire
	}
	return active, nil
}

func (c *Client) parseEvent(msg []byte) (Connection, error) {
	var eventID string
	var eventType uint64
	var body []byte
	err := fields(msg, func(num protowire.Number, data []byte, value uint64) error {
		switch num {
		case 1:
			eventType = value
		case 2:
			eventID = string(data)
		case 3:
			body = data
		}
		return nil
	})
	if err != nil || body == nil || eventType != 0 {
		return Connection{}, errWire
	}
	var conn Connection
	var tag, kind, user string
	var closedAt uint64
	err = fields(body, func(num protowire.Number, data []byte, value uint64) error {
		switch num {
		case 1:
			conn.ID = string(data)
		case 2:
			tag = string(data)
		case 3:
			kind = string(data)
		case 5:
			conn.Network = string(data)
		case 10:
			user = string(data)
		case 13:
			closedAt = value
		}
		return nil
	})
	if err != nil || conn.ID != eventID || !ConnectionID.MatchString(conn.ID) {
		return Connection{}, errWire
	}
	if closedAt != 0 || tag != c.tag || kind != c.kind || (conn.Network != "tcp" && conn.Network != "udp") {
		return Connection{}, nil
	}
	if strings.HasSuffix(user, "-anytls") != (c.kind == "anytls") {
		return Connection{}, nil
	}
	parts := authName.FindStringSubmatch(user)
	if parts == nil {
		return Connection{}, nil
	}
	conn.UserID, _ = strconv.ParseInt(parts[1], 10, 64)
	conn.DeviceID = parts[2]
	return conn, nil
}

// Close asks the core to close a single routed flow. An OK reply can also
// mean the flow was already gone and must be followed by a fresh snapshot.
func (c *Client) Close(ctx context.Context, id string) error {
	if !ConnectionID.MatchString(id) {
		return errWire
	}
	message := protowire.AppendString(protowire.AppendTag(nil, 1, protowire.BytesType), id)
	res, err := c.rpc(ctx, "CloseConnection", message)
	if err != nil {
		return err
	}
	defer res.Body.Close()
	data, err := io.ReadAll(io.LimitReader(res.Body, 6))
	status := res.Trailer.Get("Grpc-Status")
	if status == "" {
		status = res.Header.Get("Grpc-Status")
	}
	if err != nil || status != "0" || !bytes.Equal(data, []byte{0, 0, 0, 0, 0}) {
		return errors.New("sing-box did not acknowledge the close request")
	}
	return nil
}

func readFrame(r io.Reader) ([]byte, error) {
	var header [5]byte
	if _, err := io.ReadFull(r, header[:]); err != nil || header[0] != 0 {
		return nil, errWire
	}
	size := binary.BigEndian.Uint32(header[1:])
	if size > frameLimit {
		return nil, errWire
	}
	payload := make([]byte, size)
	if _, err := io.ReadFull(r, payload); err != nil {
		return nil, errWire
	}
	return payload, nil
}

func fields(msg []byte, visit func(protowire.Number, []byte, uint64) error) error {
	for len(msg) != 0 {
		num, kind, n := protowire.ConsumeTag(msg)
		if n < 0 {
			return errWire
		}
		msg = msg[n:]
		var data []byte
		var value uint64
		switch kind {
		case protowire.BytesType:
			data, n = protowire.ConsumeBytes(msg)
		case protowire.VarintType:
			value, n = protowire.ConsumeVarint(msg)
		case protowire.Fixed32Type, protowire.Fixed64Type:
			n = protowire.ConsumeFieldValue(num, kind, msg)
		default:
			return errWire
		}
		if n < 0 {
			return errWire
		}
		if err := visit(num, data, value); err != nil {
			return err
		}
		msg = msg[n:]
	}
	return nil
}
