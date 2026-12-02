package sync

import (
	"context"
	"fmt"
	"slices"

	"vasmax/internal/api"
)

// A failed request leaves the last applied configuration in place; it must
// never fall back to the legacy list, which could re-authorize revoked devices.
func (l *Loop) pullDesiredState(ctx context.Context) error {
	flowEnabled := l.config.NodeHeartbeat != nil && l.config.NodeHeartbeat.FlowControl
	state, err := l.desiredClient.Desired(ctx, flowEnabled)
	if err != nil {
		return err
	}
	if state.Version != l.desiredVersion || l.configDirty {
		expanded := append([]api.User(nil), state.Users...)
		for i := range expanded {
			expanded[i].CredentialTagged = flowEnabled
		}
		for _, device := range state.Devices {
			expanded = append(expanded, api.User{ID: device.UserID, UUID: device.UUID, DeviceID: device.DeviceID, CredentialTagged: flowEnabled})
		}
		sameCredentials := slices.EqualFunc(l.desiredCoreUsers, expanded, func(a, b api.User) bool {
			return a.ID == b.ID && a.UUID == b.UUID && a.DeviceID == b.DeviceID
		})
		// Removed identities stay in the core file but cannot pass an applied flow policy.
		loaded := make(map[api.User]struct{}, len(l.desiredCoreUsers))
		for _, previous := range l.desiredCoreUsers {
			loaded[api.User{ID: previous.ID, UUID: previous.UUID, DeviceID: previous.DeviceID}] = struct{}{}
		}
		subset := true
		for _, next := range expanded {
			if _, ok := loaded[api.User{ID: next.ID, UUID: next.UUID, DeviceID: next.DeviceID}]; !ok {
				subset = false
				break
			}
		}
		if l.desiredVersion != "" && !l.configDirty && (sameCredentials || (flowEnabled && subset)) {
			if flowEnabled && (l.flowGate == nil || !l.flowGate.Confirms(expanded)) {
				return fmt.Errorf("waiting for applied node policy and connection closure")
			}
			l.userManager.UpdateUsers(state.Users)
			l.cacheUsers(state.Users)
			l.desiredPolicyUsers = expanded
			l.desiredVersion = state.Version
			return l.desiredClient.Acknowledge(ctx, state.Version, "applied")
		}
		if len(l.config.Protocols) == 0 {
			return fmt.Errorf("no configured core protocols")
		}
		for _, name := range l.config.Protocols {
			if _, ok := l.registry.Get(name); !ok {
				return fmt.Errorf("unknown configured protocol %s", name)
			}
		}
		if err := l.collectCoreTraffic(); err != nil {
			_ = l.desiredClient.Acknowledge(ctx, state.Version, "failed")
			return fmt.Errorf("capture traffic before core restart: %w", err)
		}
		if err := l.regenerateConfigs(expanded); err != nil {
			_ = l.desiredClient.Acknowledge(ctx, state.Version, "failed")
			return fmt.Errorf("generate desired config: %w", err)
		}
		if err := l.reloadCores(); err != nil {
			l.MarkConfigDirty("desired state core reload failed")
			_ = l.desiredClient.Acknowledge(ctx, state.Version, "failed")
			return fmt.Errorf("apply desired config: %w", err)
		}
		l.userManager.UpdateUsers(state.Users)
		l.cacheUsers(state.Users)
		l.desiredVersion = state.Version
		l.desiredCoreUsers = expanded
		l.desiredPolicyUsers = expanded
		l.configDirty = false
		l.configDirtyWhy = ""
	}
	if flowEnabled && (l.flowGate == nil || !l.flowGate.Confirms(l.desiredPolicyUsers)) {
		return fmt.Errorf("waiting for applied node policy and connection closure")
	}
	return l.desiredClient.Acknowledge(ctx, state.Version, "applied")
}
