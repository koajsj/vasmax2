package nodeheartbeat

import (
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
	"os"
	"path/filepath"
	"strings"
	"syscall"
	"time"

	"github.com/sirupsen/logrus"
	"vasmax/internal/flowcontrol"
	"vasmax/internal/security"
)

type flowState struct {
	NodeID    int    `json:"node_id"`
	Core      string `json:"core"`
	JournalID string `json:"journal_id"`
	LeaseID   string `json:"lease_id"`
	IssuedAt  int64  `json:"issued_at"`
	Version   int64  `json:"version"`
	ExpiresAt int64  `json:"expires_at"`
	Accounts  []struct {
		UserID            int64  `json:"user_id"`
		CredentialVersion string `json:"credential_version"`
		CredentialTag     string `json:"credential_tag"`
		GrantBytes        int64  `json:"grant_bytes"`
		Devices           []struct {
			DeviceID          string `json:"device_id"`
			CredentialVersion int    `json:"credential_version"`
			CredentialTag     string `json:"credential_tag"`
		} `json:"devices"`
	} `json:"accounts"`
}

// flowPolicy validates the signed response against the exact request nonce.
func (c *Client) flowPolicy(ctx context.Context, nodeID int, core, journalID string) ([]byte, flowState, error) {
	var nonce [16]byte
	if _, err := rand.Read(nonce[:]); err != nil {
		return nil, flowState{}, err
	}
	nonceHex := hex.EncodeToString(nonce[:])
	body, err := json.Marshal(map[string]any{"core": core, "journal_id": journalID, "bound_lease": true})
	if err != nil {
		return nil, flowState{}, err
	}
	req, err := c.newRequest(ctx, "flow-state", body, time.Now(), nonceHex)
	if err != nil {
		return nil, flowState{}, err
	}
	res, err := c.httpClient.Do(req)
	if err != nil {
		return nil, flowState{}, errors.New("flow policy request failed")
	}
	defer res.Body.Close()
	if res.StatusCode != http.StatusOK {
		return nil, flowState{}, fmt.Errorf("flow policy returned HTTP %d", res.StatusCode)
	}
	data, err := io.ReadAll(io.LimitReader(res.Body, responseLimit+1))
	if err != nil || len(data) > responseLimit {
		return nil, flowState{}, errors.New("invalid flow policy response")
	}
	digest := sha256.Sum256(data)
	canonical := strings.Join([]string{"vasmax-flow-state-v1", c.keyID, nonceHex, hex.EncodeToString(digest[:])}, "\n")
	mac := hmac.New(sha256.New, c.key[:])
	mac.Write([]byte(canonical))
	signatures := res.Header.Values("X-VasmaX-Response-Signature")
	if len(signatures) != 1 || !keyPattern.MatchString(signatures[0]) {
		return nil, flowState{}, errors.New("missing or malformed flow policy signature")
	}
	signature, err := hex.DecodeString(signatures[0])
	if err != nil || !hmac.Equal(signature, mac.Sum(nil)) {
		return nil, flowState{}, errors.New("invalid flow policy response signature")
	}
	var envelope struct {
		Data     json.RawMessage `json:"data"`
		IssuedAt int64           `json:"issued_at"`
	}
	var state flowState
	now := time.Now().Unix()
	if json.Unmarshal(data, &envelope) != nil || json.Unmarshal(envelope.Data, &state) != nil ||
		state.NodeID != nodeID || nodeID <= 0 || state.Core != core || state.JournalID != journalID ||
		state.LeaseID != nonceHex || state.Version <= 0 || state.Accounts == nil ||
		state.IssuedAt != envelope.IssuedAt || state.IssuedAt < now-3 || state.IssuedAt > now+3 ||
		state.ExpiresAt <= now || state.ExpiresAt <= state.IssuedAt || state.ExpiresAt > state.IssuedAt+25 {
		return nil, flowState{}, errors.New("invalid flow policy")
	}
	for _, account := range state.Accounts {
		if !keyPattern.MatchString(account.CredentialVersion) || account.CredentialVersion[:16] != account.CredentialTag {
			return nil, flowState{}, errors.New("invalid account credential binding")
		}
		for _, device := range account.Devices {
			if device.CredentialVersion < 1 || len(device.CredentialTag) != 16 {
				return nil, flowState{}, errors.New("invalid device credential binding")
			}
		}
	}
	return envelope.Data, state, nil
}

func (c *Client) flowApply(ctx context.Context, core, journal string, version int64, status string, pending int64) error {
	payload := map[string]any{"core": core, "journal_id": journal, "version": version, "status": status}
	if status == "applied" {
		payload["pending_closures"] = pending
	}
	body, err := json.Marshal(payload)
	if err != nil {
		return err
	}
	response, err := c.post(ctx, "flow-apply", body)
	if err != nil {
		return err
	}
	var receipt struct {
		Data struct {
			Version int64  `json:"version"`
			Status  string `json:"status"`
		} `json:"data"`
	}
	if json.Unmarshal(response, &receipt) != nil || receipt.Data.Version != version || receipt.Data.Status != status {
		return errors.New("invalid flow apply receipt")
	}
	return nil
}

func (c *Client) relayJournal(ctx context.Context, core string, engine *flowcontrol.Client, page flowcontrol.Journal) (bool, error) {
	if len(page.Items) == 0 {
		return false, nil
	}
	previous := page.Acknowledged
	for _, event := range page.Items {
		if event.Sequence != previous+1 {
			return false, errors.New("noncontiguous flow journal")
		}
		previous = event.Sequence
	}
	body, err := json.Marshal(map[string]any{"version": 1, "core": core, "journal_id": page.JournalID, "events": page.Items})
	if err != nil || len(body) > 131072 {
		return false, errors.New("flow journal batch too large")
	}
	data, err := c.post(ctx, "flow/journal", body)
	if err != nil {
		return false, err
	}
	var result struct {
		Data struct {
			JournalID   string `json:"journal_id"`
			AckSequence int64  `json:"ack_sequence"`
		} `json:"data"`
	}
	if json.Unmarshal(data, &result) != nil || result.Data.JournalID != page.JournalID || result.Data.AckSequence != previous {
		return false, errors.New("flow journal panel acknowledgement mismatch")
	}
	current, err := engine.Health(ctx)
	if err != nil || !current.JournalBoundAck || current.JournalID != page.JournalID {
		return false, errors.New("flow journal changed before local acknowledgement")
	}
	return len(page.Items) == 128, engine.Ack(ctx, page.JournalID, previous)
}

const flowReceiptBlockSize = 1024

func (c *Client) compactFlowReceipts(ctx context.Context, core string, page flowcontrol.Journal) (int64, error) {
	body, err := json.Marshal(map[string]any{
		"core": core, "journal_id": page.JournalID, "acknowledged": page.Acknowledged,
	})
	if err != nil {
		return 0, err
	}
	data, err := c.post(ctx, "flow/compact", body)
	if err != nil {
		return 0, err
	}
	var result struct {
		Data struct {
			JournalID      string `json:"journal_id"`
			PackedSequence int64  `json:"packed_sequence"`
		} `json:"data"`
	}
	if json.Unmarshal(data, &result) != nil || result.Data.JournalID != page.JournalID ||
		result.Data.PackedSequence < 0 || result.Data.PackedSequence%flowReceiptBlockSize != 0 {
		return 0, errors.New("flow receipt compaction acknowledgement mismatch")
	}
	// A previous WAL can replay safely against packed hashes. The panel may
	// already have packed beyond the acknowledged point of that WAL.
	return result.Data.PackedSequence, nil
}

// RunFlowJournal relays the durable ledger independently of short policy leases.
func (c *Client) RunFlowJournal(ctx context.Context, logger *logrus.Logger, core string, engine *flowcontrol.Client) {
	const idleInterval = 5 * time.Second
	// Keep draining a backlog, paced so two cores behind one IP stay below
	// the panel's 240 requests/minute even when the panel responds immediately.
	const backlogInterval = 600 * time.Millisecond
	ticker := time.NewTicker(idleInterval)
	defer ticker.Stop()
	var compactAfter time.Time
	var packed int64
	var journalID string
	for ctx.Err() == nil {
		interval := idleInterval
		if health, err := engine.Health(ctx); err == nil && health.JournalBoundAck {
			page, err := engine.Journal(ctx, 0)
			if err == nil && page.JournalID != health.JournalID {
				err = errors.New("flow journal identity changed")
			}
			if err == nil {
				if page.JournalID != journalID {
					journalID, packed, compactAfter = page.JournalID, 0, time.Time{}
				}
				more, relayErr := c.relayJournal(ctx, core, engine, page)
				err = relayErr
				if err == nil && more {
					interval = backlogInterval
				}
				if err == nil && page.Acknowledged-packed >= flowReceiptBlockSize && !time.Now().Before(compactAfter) {
					// Report the durable watermark read from the core before
					// this batch, never the just-received panel ACK.
					packedThrough, compactErr := c.compactFlowReceipts(ctx, core, page)
					if compactErr != nil {
						// Older panels lack this optional endpoint. A failed
						// compaction never prevents journal ingestion.
						compactAfter = time.Now().Add(5 * time.Minute)
						logger.WithError(compactErr).WithField("core", core).Debug("flow receipt compaction pending")
					} else {
						packed = packedThrough
						compactAfter = time.Now().Add(4 * time.Second)
					}
				}
			}
			if err != nil && ctx.Err() == nil {
				logger.WithError(err).WithField("core", core).Warn("flow journal synchronization pending")
			}
		} else if err == nil {
			logger.WithField("core", core).Warn("flow core does not support journal-bound acknowledgements")
		}
		ticker.Reset(interval)
		select {
		case <-ctx.Done():
			return
		case <-ticker.C:
		}
	}
}

func (c *Client) RunFlowCore(ctx context.Context, logger *logrus.Logger, nodeID int, core string, engine *flowcontrol.Client, gate *flowcontrol.Gate) {
	ticker := time.NewTicker(5 * time.Second)
	defer ticker.Stop()
	for ctx.Err() == nil {
		pollCtx, cancel := context.WithTimeout(ctx, 15*time.Second)
		err := c.refreshFlowPolicy(pollCtx, logger, nodeID, core, engine, gate)
		cancel()
		if err != nil && ctx.Err() == nil {
			gate.Invalidate(core)
			logger.WithError(err).WithField("core", core).Warn("flow core synchronization pending")
		}
		select {
		case <-ctx.Done():
			return
		case <-ticker.C:
		}
	}
}

func (c *Client) refreshFlowPolicy(ctx context.Context, logger *logrus.Logger, nodeID int, core string, engine *flowcontrol.Client, gate *flowcontrol.Gate) error {
	health, err := engine.Health(ctx)
	if err != nil {
		return err
	}
	if !health.JournalBoundAck || !health.BoundLease {
		return errors.New("flow core lacks bound lease enforcement")
	}
	raw, state, err := c.flowPolicy(ctx, nodeID, core, health.JournalID)
	if err != nil {
		return err
	}
	// While the core is replacing its policy, a desired-state ACK cannot use
	// the previous policy's cached closure result.
	gate.Invalidate(core)
	version, pending, err := engine.Apply(ctx, raw)
	if err == nil && version != state.Version {
		err = errors.New("flow core applied unexpected policy")
	}
	var current flowcontrol.Health
	if err == nil {
		current, err = engine.Health(ctx)
		if err == nil && (current.PeerPID != health.PeerPID || current.JournalID != health.JournalID || current.PolicyVersion != version) {
			err = errors.New("flow core changed before policy acknowledgement")
		}
	}
	if err != nil {
		return errors.Join(err, c.flowApply(ctx, core, health.JournalID, state.Version, "failed", 0))
	}
	if err := c.flowApply(ctx, core, current.JournalID, state.Version, "applied", pending); err != nil {
		return err
	}
	identities := make([]flowcontrol.Identity, 0, len(state.Accounts))
	for _, account := range state.Accounts {
		if account.GrantBytes == 0 {
			continue
		}
		identities = append(identities, flowcontrol.Identity{UserID: account.UserID, CredentialTag: account.CredentialTag})
		for _, device := range account.Devices {
			identities = append(identities, flowcontrol.Identity{UserID: account.UserID, DeviceID: device.DeviceID, CredentialTag: device.CredentialTag, CredentialVersion: device.CredentialVersion})
		}
	}
	gate.Applied(core, current, state.ExpiresAt, identities, pending)
	if pending > 0 {
		logger.WithField("core", core).Debug("flow policy is closing revoked sessions")
	}
	return nil
}

// RunFlowConnections aggregates all selected cores in one panel inventory.
func (c *Client) RunFlowConnections(ctx context.Context, logger *logrus.Logger, engines []*flowcontrol.Client, receiptPath string, pollInterval time.Duration) {
	ticker := time.NewTicker(pollInterval)
	defer ticker.Stop()
	receipt, err := loadFlowReceipt(receiptPath)
	if err != nil && !errors.Is(err, os.ErrNotExist) {
		logger.WithError(err).Warn("无法恢复断连回执，面板将保留未确认状态")
	}
	for ctx.Err() == nil {
		rows := make([]flowcontrol.Connection, 0)
		available := len(engines) > 0
		for _, engine := range engines {
			if _, err := engine.Health(ctx); err != nil {
				available = false
				break
			}
			current, err := engine.Connections(ctx)
			if err != nil || len(rows)+len(current) > 4096 {
				available = false
				break
			}
			if len(rows) == 0 {
				rows = current
			} else {
				rows = append(rows, current...)
			}
		}
		if !available {
			rows = []flowcontrol.Connection{}
		}
		body, err := json.Marshal(struct {
			Available   bool                     `json:"available"`
			Source      string                   `json:"source"`
			Count       int                      `json:"count"`
			Connections []flowcontrol.Connection `json:"connections"`
			Receipt     *connectionReceipt       `json:"receipt,omitempty"`
		}{available, "flowcore", len(rows), rows, receipt})
		var response struct {
			Data struct {
				Command *connectionCommand `json:"command"`
			} `json:"data"`
		}
		if err == nil {
			var data []byte
			data, err = c.post(ctx, "connections", body)
			if err == nil {
				err = json.Unmarshal(data, &response)
			}
		}
		if err == nil {
			if command := response.Data.Command; command != nil {
				// The panel only dispatches a command once. Replace the accepted
				// receipt directly so a stale local file cannot block execution.
				receipt = executeFlowDisconnect(ctx, engines, *command)
				if writeErr := saveFlowReceipt(receiptPath, receipt); writeErr != nil {
					logger.WithError(writeErr).Warn("无法持久化断连回执")
				}
			} else if receipt != nil {
				receipt = nil
				if removeErr := os.Remove(receiptPath); removeErr != nil && !errors.Is(removeErr, os.ErrNotExist) {
					logger.WithError(removeErr).Warn("无法删除已完成上报的断连回执")
				}
			}
		}
		if err != nil && ctx.Err() == nil {
			logger.WithError(err).Debug("flow connection synchronization pending")
		}
		select {
		case <-ctx.Done():
			return
		case <-ticker.C:
		}
	}
}

func saveFlowReceipt(path string, receipt *connectionReceipt) error {
	if err := security.AtomicWriteJSON(path, receipt, 0600); err != nil {
		return err
	}
	dir, err := os.Open(filepath.Dir(path))
	if err != nil {
		return err
	}
	defer dir.Close()
	return dir.Sync()
}

func loadFlowReceipt(path string) (*connectionReceipt, error) {
	file, err := os.OpenFile(path, os.O_RDONLY|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0)
	if err != nil {
		return nil, err
	}
	defer file.Close()
	info, err := file.Stat()
	if err != nil {
		return nil, err
	}
	if !info.Mode().IsRegular() {
		return nil, errors.New("disconnect receipt is not a regular file")
	}
	const maxReceiptSize = 4096
	data, err := io.ReadAll(io.LimitReader(file, maxReceiptSize+1))
	if err != nil {
		return nil, err
	}
	var receipt connectionReceipt
	if len(data) > maxReceiptSize || json.Unmarshal(data, &receipt) != nil || !validFlowReceipt(receipt) {
		return nil, errors.New("invalid saved disconnect receipt")
	}
	return &receipt, nil
}

func validFlowReceipt(receipt connectionReceipt) bool {
	const maxCount = 250000
	if !keyIDPattern.MatchString(receipt.ID) || receipt.Matched < 0 || receipt.Matched > maxCount ||
		receipt.Confirmed < 0 || receipt.Confirmed > receipt.Matched {
		return false
	}
	if receipt.Status == "failed" {
		return receipt.Confirmed == 0 && receipt.Remaining == nil
	}
	if receipt.Remaining == nil || *receipt.Remaining < 0 || *receipt.Remaining > maxCount {
		return false
	}
	switch receipt.Status {
	case "no_match":
		return receipt.Matched == 0 && *receipt.Remaining == 0
	case "observed_absent":
		return receipt.Matched > 0 && receipt.Confirmed == receipt.Matched && *receipt.Remaining == 0
	case "partial":
		return receipt.Matched > 0 && (receipt.Confirmed < receipt.Matched || *receipt.Remaining > 0)
	default:
		return false
	}
}

func executeFlowDisconnect(ctx context.Context, engines []*flowcontrol.Client, command connectionCommand) *connectionReceipt {
	result := &connectionReceipt{ID: command.ID, Status: "failed"}
	if !keyIDPattern.MatchString(command.ID) || command.UserID <= 0 || command.TTLSeconds < 20 || command.TTLSeconds > 25 {
		return result
	}
	switch command.Scope {
	case "connection":
		if !keyIDPattern.MatchString(command.ConnectionID) {
			return result
		}
	case "device":
		if !devicePattern.MatchString(command.DeviceID) {
			return result
		}
	case "account":
	default:
		return result
	}
	ctx, cancel := context.WithTimeout(ctx, time.Duration(command.TTLSeconds)*time.Second)
	defer cancel()
	remaining := 0
	for _, engine := range engines {
		if _, err := engine.Health(ctx); err != nil {
			result.Confirmed = 0
			return result
		}
		item, err := engine.Close(ctx, flowcontrol.CloseRequest{Scope: command.Scope, ConnectionID: command.ConnectionID, UserID: command.UserID, DeviceID: command.DeviceID})
		if err != nil || item.Matched < 0 || item.Confirmed < 0 || item.Confirmed > item.Matched || item.Remaining < 0 {
			result.Confirmed = 0
			return result
		}
		result.Matched += item.Matched
		result.Confirmed += item.Confirmed
		remaining += item.Remaining
	}
	result.Remaining = &remaining
	switch {
	case result.Matched == 0 && remaining == 0:
		result.Status = "no_match"
	case result.Matched > 0 && result.Confirmed == result.Matched && remaining == 0:
		result.Status = "observed_absent"
	case result.Matched > 0:
		result.Status = "partial"
	default:
		result.Status = "failed"
		result.Remaining = nil
	}
	return result
}
