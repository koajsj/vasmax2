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
	state, err := l.desiredClient.Desired(ctx, l.config.NodeID, flowEnabled)
	if err != nil {
		return err
	}
	l.adoptNodeConfig(state.NodeConfig)
	if state.Version != l.desiredVersion || l.configDirty {
		expanded := append([]api.User(nil), state.Users...)
		for i := range expanded {
			expanded[i].CredentialTagged = flowEnabled
		}
		for _, device := range state.Devices {
			expanded = append(expanded, api.User{ID: device.UserID, UUID: device.UUID, DeviceID: device.DeviceID, CredentialTagged: flowEnabled, CredentialVersion: device.CredentialVersion})
		}
		if l.desiredVersion != "" && !l.configDirty && canReuseDesiredCredentials(l.desiredCoreUsers, expanded, flowEnabled) {
			if flowEnabled && (l.flowGate == nil || !l.flowGate.Confirms(ctx, expanded)) {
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
		if err := l.applyManagedUsers(ctx, expanded); err != nil {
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
	if flowEnabled && (l.flowGate == nil || !l.flowGate.Confirms(ctx, l.desiredPolicyUsers)) {
		return fmt.Errorf("waiting for applied node policy and connection closure")
	}
	return l.desiredClient.Acknowledge(ctx, state.Version, "applied")
}

func canReuseDesiredCredentials(loaded, desired []api.User, flowEnabled bool) bool {
	if slices.EqualFunc(loaded, desired, func(a, b api.User) bool {
		return a.ID == b.ID && a.UUID == b.UUID && a.DeviceID == b.DeviceID
	}) {
		return true
	}
	if !flowEnabled {
		return false
	}

	// Removed identities stay in the core file but cannot pass an applied flow policy.
	credentials := make(map[api.User]struct{}, len(loaded))
	for _, user := range loaded {
		credentials[api.User{ID: user.ID, UUID: user.UUID, DeviceID: user.DeviceID}] = struct{}{}
	}
	for _, user := range desired {
		if _, ok := credentials[api.User{ID: user.ID, UUID: user.UUID, DeviceID: user.DeviceID}]; !ok {
			return false
		}
	}
	return true
}
