package nodeheartbeat

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"strconv"
)

const (
	MaxAuditEvents   = 100
	maxAuditBodySize = 65536
)

// AuditEvent is the reduced destination record accepted by Xboard-Plus.
type AuditEvent struct {
	ID         string  `json:"id"`
	UserID     int     `json:"user_id"`
	RecordedAt int64   `json:"recorded_at"`
	Domain     *string `json:"domain"`
	TargetIP   *string `json:"target_ip"`
	TargetPort int     `json:"target_port"`
	Network    string  `json:"network"`
	DeviceID   *string `json:"device_id,omitempty"`
}

// AuditAcknowledgment summarizes the panel's disposition of a complete batch.
type AuditAcknowledgment struct {
	SkippedNotOwned      int
	SkippedOutsideWindow int
	UnverifiedDevices    int
}

// AuditScope identifies the spool destination across signing-key rotations.
func (c *Client) AuditScope(nodeID int, nodeType string) string {
	digest := sha256.Sum256([]byte(c.endpoint + "\n" + strconv.Itoa(nodeID) + "\n" + nodeType))
	return hex.EncodeToString(digest[:])
}

// SendAudit uploads one signed batch with the original event IDs and a fresh request nonce.
func (c *Client) SendAudit(ctx context.Context, events []AuditEvent) (AuditAcknowledgment, error) {
	if len(events) == 0 || len(events) > MaxAuditEvents {
		return AuditAcknowledgment{}, errors.New("invalid audit batch size")
	}
	body, err := json.Marshal(struct {
		Events []AuditEvent `json:"events"`
	}{Events: events})
	if err != nil || len(body) > maxAuditBodySize {
		return AuditAcknowledgment{}, errors.New("could not encode bounded audit batch")
	}
	response, err := c.post(ctx, "audit", body)
	if err != nil {
		return AuditAcknowledgment{}, err
	}
	var acknowledgment struct {
		Data struct {
			Accepted             *int `json:"accepted"`
			Duplicates           *int `json:"duplicates"`
			Skipped              *int `json:"skipped"`
			SkippedNotOwned      *int `json:"skipped_not_owned"`
			SkippedOutsideWindow *int `json:"skipped_outside_window"`
			UnverifiedDevices    *int `json:"unverified_devices"`
		} `json:"data"`
	}
	if err := json.Unmarshal(response, &acknowledgment); err != nil {
		return AuditAcknowledgment{}, errors.New("invalid audit acknowledgment")
	}
	data := acknowledgment.Data
	for _, count := range []*int{data.Accepted, data.Duplicates, data.Skipped, data.SkippedNotOwned, data.SkippedOutsideWindow} {
		if count == nil || *count < 0 || *count > len(events) {
			return AuditAcknowledgment{}, errors.New("invalid audit acknowledgment counts")
		}
	}
	if *data.Accepted+*data.Duplicates+*data.Skipped != len(events) || *data.SkippedNotOwned+*data.SkippedOutsideWindow != *data.Skipped {
		return AuditAcknowledgment{}, errors.New("incomplete audit acknowledgment")
	}
	result := AuditAcknowledgment{SkippedNotOwned: *data.SkippedNotOwned, SkippedOutsideWindow: *data.SkippedOutsideWindow}
	if data.UnverifiedDevices != nil {
		if *data.UnverifiedDevices < 0 || *data.UnverifiedDevices > *data.Accepted+*data.Duplicates {
			return AuditAcknowledgment{}, errors.New("invalid unverified device count")
		}
		result.UnverifiedDevices = *data.UnverifiedDevices
	}
	return result, nil
}
