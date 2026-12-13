package nodeheartbeat

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"regexp"

	"vasmax/internal/api"
	"vasmax/internal/security"
)

var devicePattern = regexp.MustCompile(`^[0-9a-f]{32}$`)
var versionPattern = regexp.MustCompile(`^[0-9a-f]{64}$`)

type DesiredDevice struct {
	DeviceID          string `json:"device_id"`
	UserID            int    `json:"user_id"`
	UUID              string `json:"uuid"`
	CredentialVersion int    `json:"credential_version"`
}

type DesiredState struct {
	FlowControl bool            `json:"flow_control"`
	Version     string          `json:"version"`
	ServerID    int             `json:"server_id"`
	NodeConfig  *api.NodeConfig `json:"node_config"`
	Users       []api.User      `json:"users"`
	Devices     []DesiredDevice `json:"devices"`
}

// Desired retrieves the complete, authenticated node configuration snapshot.
func (c *Client) Desired(ctx context.Context, serverID int, flowControl bool) (DesiredState, error) {
	body := []byte(`{"node_config":true}`)
	if flowControl {
		body = []byte(`{"flow_control":true,"node_config":true}`)
	}
	response, err := c.post(ctx, "desired-state", body)
	if err != nil {
		return DesiredState{}, err
	}
	var envelope struct {
		Data DesiredState `json:"data"`
	}
	if json.Unmarshal(response, &envelope) != nil || !versionPattern.MatchString(envelope.Data.Version) || envelope.Data.Users == nil || envelope.Data.Devices == nil {
		return DesiredState{}, errors.New("invalid desired node state")
	}
	if envelope.Data.ServerID != serverID || envelope.Data.FlowControl != flowControl || envelope.Data.NodeConfig == nil {
		return DesiredState{}, errors.New("signed configuration missing or assigned to a different node or enforcement mode")
	}
	if err := envelope.Data.NodeConfig.Validate(); err != nil {
		return DesiredState{}, fmt.Errorf("invalid signed node configuration: %w", err)
	}
	users := make(map[int]bool, len(envelope.Data.Users))
	uuids := make(map[string]bool)
	for _, u := range envelope.Data.Users {
		if u.ID <= 0 || users[u.ID] || security.ValidateUUID(u.UUID) != nil || uuids[u.UUID] {
			return DesiredState{}, errors.New("invalid desired user")
		}
		users[u.ID], uuids[u.UUID] = true, true
	}
	ids := make(map[string]bool)
	for _, d := range envelope.Data.Devices {
		if !devicePattern.MatchString(d.DeviceID) || ids[d.DeviceID] || !users[d.UserID] || d.CredentialVersion < 1 || security.ValidateUUID(d.UUID) != nil || uuids[d.UUID] {
			return DesiredState{}, errors.New("invalid desired device")
		}
		ids[d.DeviceID], uuids[d.UUID] = true, true
	}
	return envelope.Data, nil
}

func (c *Client) Acknowledge(ctx context.Context, version, status string) error {
	if !versionPattern.MatchString(version) || (status != "applied" && status != "failed") {
		return errors.New("invalid apply acknowledgement")
	}
	body, err := json.Marshal(map[string]any{"version": version, "status": status, "node_config": true})
	if err != nil {
		return err
	}
	data, err := c.post(ctx, "apply", body)
	if err != nil {
		return err
	}
	var envelope struct {
		Data struct {
			Version string `json:"version"`
			Status  string `json:"status"`
		} `json:"data"`
	}
	if json.Unmarshal(data, &envelope) != nil || envelope.Data.Version != version || envelope.Data.Status != status {
		return errors.New("invalid apply response")
	}
	return nil
}
