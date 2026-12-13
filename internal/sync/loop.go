// Package sync provides the main synchronization loop for xboard integration.
package sync

import (
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"reflect"
	"strings"
	"time"

	"github.com/sirupsen/logrus"

	"vasmax/internal/alive"
	"vasmax/internal/api"
	"vasmax/internal/audit"
	"vasmax/internal/config"
	"vasmax/internal/core"
	"vasmax/internal/flowcontrol"
	"vasmax/internal/nodeheartbeat"
	"vasmax/internal/protocol"
	routePkg "vasmax/internal/route"
	"vasmax/internal/security"
	"vasmax/internal/sysinfo"
	"vasmax/internal/traffic"
	"vasmax/internal/user"
)

// Loop 同步循环
type Loop struct {
	apiClient          *api.Client
	userManager        *user.Manager
	aliveTracker       *alive.Tracker
	coreManager        *core.Manager
	registry           *protocol.Registry
	config             *config.Config
	nodeConfig         *api.NodeConfig
	logger             *logrus.Logger
	auditLog           *audit.Logger
	xrayStats          *traffic.XrayStatsCollector
	singboxStats       *traffic.XrayStatsCollector
	trafficReporter    *traffic.Reporter
	emptyUserPulls     int
	configDirty        bool
	configDirtyWhy     string
	desiredClient      *nodeheartbeat.Client
	desiredInitErr     error
	desiredVersion     string
	desiredCoreUsers   []api.User
	desiredPolicyUsers []api.User
	flowGate           *flowcontrol.Gate
}

// NewLoop 创建同步循环
func NewLoop(
	apiClient *api.Client,
	userMgr *user.Manager,
	aliveTrk *alive.Tracker,
	coreMgr *core.Manager,
	reg *protocol.Registry,
	cfg *config.Config,
	nodeCfg *api.NodeConfig,
	logger *logrus.Logger,
	auditLog *audit.Logger,
) *Loop {
	loop := &Loop{
		apiClient:    apiClient,
		userManager:  userMgr,
		aliveTracker: aliveTrk,
		coreManager:  coreMgr,
		registry:     reg,
		config:       cfg,
		nodeConfig:   nodeCfg,
		logger:       logger,
		auditLog:     auditLog,
		xrayStats:    traffic.NewXrayStatsCollector("", ""),
		singboxStats: traffic.NewXrayStatsCollector(protocol.SingBoxStatsAPIAddr, ""),
	}
	if cfg.NodeHeartbeat != nil {
		loop.desiredClient, loop.desiredInitErr = nodeheartbeat.New(cfg.APIHost, cfg.APIPrefix, cfg.NodeHeartbeat.KeyID, cfg.NodeHeartbeat.SecretFile)
	} else {
		// Cached users cannot prove which credentials the running core loaded before a crash.
		loop.MarkConfigDirty("reconcile initial legacy credentials")
	}
	return loop
}

func (l *Loop) SetFlowGate(gate *flowcontrol.Gate) { l.flowGate = gate }

// SetTrafficReporter sets the durable reporting path for Stats API samples.
func (l *Loop) SetTrafficReporter(reporter *traffic.Reporter) {
	l.trafficReporter = reporter
}

// MarkConfigDirty forces the next successful user sync to rebuild core configs
// even when the user list itself did not change.
func (l *Loop) MarkConfigDirty(reason string) {
	l.configDirty = true
	l.configDirtyWhy = reason
}

func (l *Loop) refreshLegacyNodeConfig(ctx context.Context) error {
	nodeCfg, err := l.apiClient.FetchConfig(ctx)
	if err != nil {
		return err
	}
	if nodeCfg != nil {
		l.adoptNodeConfig(nodeCfg)
	}
	return nil
}

func (l *Loop) adoptNodeConfig(nodeCfg *api.NodeConfig) {
	oldNodeCfg := l.nodeConfig
	runtimeChanged := l.applyManagedNodeConfig(nodeCfg)
	if oldNodeCfg == nil ||
		!reflect.DeepEqual(oldNodeCfg.PaddingScheme, nodeCfg.PaddingScheme) ||
		!reflect.DeepEqual(oldNodeCfg.Routes, nodeCfg.Routes) {
		runtimeChanged = true
	}
	l.nodeConfig = nodeCfg
	if runtimeChanged {
		l.MarkConfigDirty("xboard node config changed")
	}
}

func (l *Loop) applyManagedNodeConfig(nodeCfg *api.NodeConfig) bool {
	if l == nil || l.config == nil || nodeCfg == nil {
		return false
	}

	changed := false
	if nodeCfg.ServerName != "" && l.config.TLS.Domain != nodeCfg.ServerName {
		l.config.TLS.Domain = nodeCfg.ServerName
		changed = true
	}
	if nodeCfg.ServerPort <= 0 {
		return changed
	}

	matches := l.managedDirectProtocols()
	if len(matches) != 1 {
		if len(matches) > 1 {
			l.logger.WithFields(logrus.Fields{
				"node_type": l.config.NodeType,
				"protocols": matches,
			}).Warn("Xboard 下发端口匹配到多个直连协议，跳过自动覆盖以避免端口冲突")
		}
		return changed
	}

	if l.config.ProtocolPorts == nil {
		l.config.ProtocolPorts = make(map[string]int)
	}
	if l.config.ProtocolPorts[matches[0]] != nodeCfg.ServerPort {
		l.config.ProtocolPorts[matches[0]] = nodeCfg.ServerPort
		l.logger.WithFields(logrus.Fields{
			"protocol": matches[0],
			"port":     nodeCfg.ServerPort,
		}).Info("已应用 Xboard 下发监听端口")
		changed = true
	}
	return changed
}

func (l *Loop) managedDirectProtocols() []string {
	var matches []string
	for _, protoName := range l.config.Protocols {
		p, ok := l.registry.Get(protoName)
		if !ok || protocol.NeedsNginxProxy(p) {
			continue
		}
		if managedProtocolMatchesNodeType(protoName, l.config.NodeType) {
			matches = append(matches, protoName)
		}
	}
	return matches
}

func managedProtocolMatchesNodeType(protoName, nodeType string) bool {
	switch strings.ToLower(nodeType) {
	case "anytls", "tuic", "naive":
		return protoName == nodeType
	case "hysteria", "hysteria2":
		return protoName == "hysteria2"
	case "socks", "socks5":
		return protoName == "socks5"
	case "vless":
		return strings.HasPrefix(protoName, "vless_")
	case "vmess":
		return strings.HasPrefix(protoName, "vmess_")
	case "trojan":
		return strings.HasPrefix(protoName, "trojan_")
	default:
		return protoName == nodeType
	}
}

func clampManagedInterval(name string, interval time.Duration, minSeconds int, logger *logrus.Logger) time.Duration {
	if minSeconds <= 0 {
		return interval
	}
	minInterval := time.Duration(minSeconds) * time.Second
	if interval >= minInterval {
		return interval
	}
	if logger != nil {
		logger.WithFields(logrus.Fields{
			"name":      name,
			"requested": interval,
			"minimum":   minInterval,
		}).Warn("Xboard 下发同步间隔过短，已使用本地最小间隔保护")
	}
	return minInterval
}

// Start 启动同步循环，使用 time.Ticker 按间隔执行
func (l *Loop) Start(ctx context.Context, pullInterval, pushInterval time.Duration) {
	pullTicker := time.NewTicker(pullInterval)
	pushTicker := time.NewTicker(pushInterval)
	defer pullTicker.Stop()
	defer pushTicker.Stop()

	l.logger.WithFields(logrus.Fields{
		"pull_interval": pullInterval,
		"push_interval": pushInterval,
	}).Info("同步循环已启动")

	l.loadCachedUsersIntoManager()

	refresh := func() {
		if err := l.refreshNodeConfig(ctx); err != nil {
			l.logger.WithError(err).Warn("同步节点配置失败")
		}
		if err := l.pullUsers(ctx); err != nil {
			l.logger.WithError(err).Error("拉取用户失败")
			if l.config.NodeHeartbeat != nil {
				return
			}
		}
		if l.nodeConfig == nil {
			return
		}
		if seconds := l.nodeConfig.BaseConfig.PullInterval; seconds > 0 {
			next := clampManagedInterval("pull_interval", time.Duration(seconds)*time.Second, l.config.Sync.MinPullIntervalSeconds, l.logger)
			if next != pullInterval {
				pullInterval = next
				pullTicker.Reset(pullInterval)
				l.logger.WithField("pull_interval", next).Info("已更新用户拉取间隔")
			}
		}
		if seconds := l.nodeConfig.BaseConfig.PushInterval; seconds > 0 {
			next := clampManagedInterval("push_interval", time.Duration(seconds)*time.Second, l.config.Sync.MinPushIntervalSeconds, l.logger)
			if next != pushInterval {
				pushInterval = next
				pushTicker.Reset(pushInterval)
				l.logger.WithField("push_interval", next).Info("已更新数据上报间隔")
			}
		}
	}

	// 启动时立即执行一次同步，不等待第一个 tick
	if ctx.Err() != nil {
		return
	}
	refresh()
	if err := l.pushData(ctx); err != nil {
		l.logger.WithError(err).Error("初始上报数据失败")
	}

	for {
		select {
		case <-ctx.Done():
			l.logger.Info("同步循环已停止")
			return
		case <-pullTicker.C:
			refresh()
		case <-pushTicker.C:
			if err := l.pushData(ctx); err != nil {
				l.logger.WithError(err).Error("上报数据失败")
			}
		}
	}
}

func (l *Loop) refreshNodeConfig(ctx context.Context) error {
	if l.config.NodeHeartbeat != nil {
		return nil
	}
	return l.refreshLegacyNodeConfig(ctx)
}

// RunOnce 执行一次完整同步（手动触发）
func (l *Loop) RunOnce(ctx context.Context) error {
	l.loadCachedUsersIntoManager()
	var errs []error
	if err := l.refreshNodeConfig(ctx); err != nil {
		errs = append(errs, fmt.Errorf("同步节点配置: %w", err))
	}
	if err := l.pullUsers(ctx); err != nil {
		l.logger.WithError(err).Error("手动同步: 拉取用户失败")
		errs = append(errs, err)
	}
	if err := l.pushData(ctx); err != nil {
		l.logger.WithError(err).Error("手动同步: 上报数据失败")
		errs = append(errs, err)
	}
	if len(errs) > 0 {
		return errors.Join(errs...)
	}
	l.logger.Info("手动同步完成，兼容流量待发队列已获确认或为空；FlowCore 由独立进程同步")
	return nil
}

// pullUsers 拉取用户列表 → 必要时重新生成配置并重载核心 → 原子替换 UserTable
func (l *Loop) pullUsers(ctx context.Context) (applyErr error) {
	if l.config.NodeHeartbeat != nil {
		if l.desiredInitErr != nil {
			return l.desiredInitErr
		}
		return l.pullDesiredState(ctx)
	}
	users, err := l.apiClient.FetchUsers(ctx)
	if err != nil {
		// After an outage reconcile a complete list, even if the panel ETag is unchanged.
		l.apiClient.InvalidateUserETag()
		return err
	}
	defer func() {
		if applyErr != nil {
			l.apiClient.InvalidateUserETag()
		}
	}()
	if users == nil {
		// 304 未修改
		if !l.configDirty {
			return nil
		}
		cachedUsers := apiUsersFromEntries(l.userManager.GetAllUsers())
		if len(cachedUsers) == 0 {
			l.logger.WithField("reason", l.configDirtyWhy).Warn("节点配置已变化，但没有可用缓存用户，暂不重建核心配置")
			return nil
		}
		users = cachedUsers
		l.logger.WithFields(logrus.Fields{
			"count":  len(users),
			"reason": l.configDirtyWhy,
		}).Info("用户列表未变化但节点配置已变化，使用缓存用户重建核心配置")
	}

	if err := validateManagedUsers(users); err != nil {
		return err
	}

	existing := l.userManager.GetAllUsers()
	if l.shouldDeferEmptyUsers(existing, users) {
		l.apiClient.InvalidateUserETag()
		return nil
	}

	if managedUsersEqual(existing, users) && !l.configDirty {
		l.cacheUsers(users)
		l.logger.WithField("count", len(users)).Debug("用户列表未变化，跳过配置重载")
		return nil
	}

	if managedCoreUsersEqual(existing, users) && !l.configDirty {
		l.userManager.UpdateUsers(users)
		l.cacheUsers(users)
		l.logger.WithField("count", len(users)).Info("用户状态字段已更新，核心用户未变化，跳过配置重载")
		return nil
	}

	if l.configDirty {
		l.logger.WithField("reason", l.configDirtyWhy).Info("节点配置已变化，强制重建核心配置")
	}

	if err := l.applyManagedUsers(ctx, users); err != nil {
		l.MarkConfigDirty("previous core reload failed")
		return err
	}
	l.userManager.UpdateUsers(users)
	l.cacheUsers(users)
	l.emptyUserPulls = 0
	l.configDirty = false
	l.configDirtyWhy = ""

	l.logger.WithField("count", len(users)).Info("用户列表已同步")

	if l.auditLog != nil {
		_ = l.auditLog.Log(&audit.AuditEntry{
			Action:  "user_sync",
			Details: fmt.Sprintf("用户列表已同步，共 %d 用户", len(users)),
			Result:  "success",
			Source:  "syncloop",
		})
	}

	return nil
}

func (l *Loop) loadCachedUsersIntoManager() {
	if len(l.userManager.GetAllUsers()) > 0 {
		return
	}
	users, err := l.LoadCachedUsers()
	if err != nil {
		l.logger.WithError(err).Debug("未加载到托管用户缓存")
		return
	}
	if err := validateManagedUsers(users); err != nil {
		l.logger.WithError(err).Warn("托管用户缓存无效，已忽略")
		return
	}
	if len(users) == 0 {
		return
	}
	l.userManager.UpdateUsers(users)
	l.logger.WithField("count", len(users)).Info("已加载托管用户缓存，等待完整配置对账")
}

func (l *Loop) shouldDeferEmptyUsers(existing []*user.UserEntry, next []api.User) bool {
	threshold := l.config.Sync.EmptyUsersApplyThreshold
	if threshold <= 0 || len(existing) == 0 || len(next) > 0 {
		l.emptyUserPulls = 0
		return false
	}

	if l.emptyUserPulls < threshold {
		l.emptyUserPulls++
	}
	if l.emptyUserPulls < threshold {
		l.logger.WithFields(logrus.Fields{
			"existing_count": len(existing),
			"attempt":        l.emptyUserPulls,
			"threshold":      threshold,
		}).Warn("API 返回空用户列表，疑似临时异常，保留当前运行配置")
		return true
	}

	l.logger.WithFields(logrus.Fields{
		"existing_count": len(existing),
		"threshold":      threshold,
	}).Warn("API 连续返回空用户列表，达到阈值后应用空用户列表")
	return false
}

func (l *Loop) applyManagedUsers(ctx context.Context, users []api.User) error {
	writes, err := l.generateConfigWrites(users)
	if err != nil {
		return fmt.Errorf("generate managed config: %w", err)
	}
	if err := ctx.Err(); err != nil {
		return err
	}
	if err := l.collectCoreTraffic(false); err != nil {
		return fmt.Errorf("capture traffic before core restart: %w", err)
	}
	if err := ctx.Err(); err != nil {
		return err
	}
	rollback, err := applyConfigWrites(writes, l.coreManager.RuntimeConfigPaths())
	if err != nil {
		return err
	}
	return l.coreManager.RestartManaged(rollback)
}

// generateConfigWrites prepares all protocol configuration changes before writing any of them.
func (l *Loop) generateConfigWrites(users []api.User) ([]configWrite, error) {
	apiUsers := make([]*api.User, len(users))
	for i := range users {
		apiUsers[i] = &users[i]
	}

	var errs []error
	writes := make([]configWrite, 0, len(l.config.Protocols))
	writeTargets := make(map[string]struct{}, len(l.config.Protocols))
	hasXray := false
	hasSingbox := false

	// 按核心类型分组已安装协议
	for _, protoName := range l.config.Protocols {
		p, ok := l.registry.Get(protoName)
		if !ok {
			continue
		}

		domain := l.config.GetProtocolDomain(protoName)
		if domain == "" {
			domain = l.config.TLS.Domain
		}
		certFile := l.config.TLS.CertFile
		keyFile := l.config.TLS.KeyFile
		if domain != "" {
			certFile, keyFile = config.DetectCertPath(&config.TLSConfig{
				Domain:   domain,
				CertFile: certFile,
				KeyFile:  keyFile,
			})
			tls := l.config.TLS
			if p.CoreType() == "singbox" && p.Name() != "socks5" &&
				l.config.NodeHeartbeat != nil && l.config.NodeHeartbeat.FlowControl &&
				tls.CertFile != "" && tls.KeyFile != "" && (certFile != tls.CertFile || keyFile != tls.KeyFile) {
				errs = append(errs, fmt.Errorf("%s: configured TLS certificate or key is unavailable", protoName))
				continue
			}
		}
		if p.CoreType() == "singbox" && p.Name() != "socks5" && (certFile == "" || keyFile == "") {
			certPaths, err := security.EnsureSelfSignedCert("/etc/vasmax/tls")
			if err != nil {
				l.logger.WithError(err).Error("生成 sing-box 自签证书失败")
				errs = append(errs, fmt.Errorf("%s: generate self-signed cert: %w", protoName, err))
				continue
			}
			certFile = certPaths.CertFile
			keyFile = certPaths.KeyFile
		}

		params := &protocol.InboundParams{
			Port:          protocol.EffectiveInboundPort(p, l.config),
			Domain:        domain,
			CertFile:      certFile,
			KeyFile:       keyFile,
			Users:         apiUsers,
			Tag:           protoName,
			Path:          protocol.DefaultWSPath(p),
			ServiceName:   protocol.DefaultGRPCServiceName(p),
			TLSMinVersion: l.config.TLS.MinVersion,
			TLSMaxVersion: l.config.TLS.MaxVersion,
			ALPN:          l.config.ALPN.ALPNList(),
			KeepAlive:     l.config.Connection,
		}
		if l.nodeConfig != nil && p.Name() == "anytls" {
			params.PaddingScheme = l.nodeConfig.PaddingScheme
		}
		if l.config.Reality.PrivateKey != "" && isRealityProtocol(protoName) {
			params.Reality = &l.config.Reality
		}
		if protoName == "hysteria2" {
			params.Hysteria2 = &l.config.Hysteria2
		}
		if protoName == "tuic" {
			params.Tuic = &l.config.Tuic
		}

		inboundJSONs, err := protocol.GenerateInboundMessages(p, params)
		if err != nil {
			l.logger.WithError(err).Errorf("生成 %s 入站配置失败", protoName)
			errs = append(errs, fmt.Errorf("%s: generate inbound: %w", protoName, err))
			continue
		}

		// 包装为 inbounds 数组格式
		wrapper := map[string]interface{}{
			"inbounds": inboundJSONs,
		}

		var confDir string
		var fileName string
		switch p.CoreType() {
		case "xray":
			hasXray = true
			confDir = l.config.Paths.XrayConf
			fileName = fmt.Sprintf("05_%s_inbounds.json", protoName)
		case "singbox":
			hasSingbox = true
			confDir = l.config.Paths.SingBoxConf
			fileName = fmt.Sprintf("10_%s_inbounds.json", protoName)
		default:
			continue
		}

		confPath := filepath.Join(confDir, fileName)
		if _, exists := writeTargets[confPath]; exists {
			errs = append(errs, fmt.Errorf("%s: duplicate config target %s", protoName, confPath))
			continue
		}
		writeTargets[confPath] = struct{}{}

		data, err := json.MarshalIndent(wrapper, "", "  ")
		if err != nil {
			l.logger.WithError(err).Errorf("序列化 %s 配置失败", protoName)
			errs = append(errs, fmt.Errorf("%s: marshal %s: %w", protoName, confPath, err))
			continue
		}
		if !json.Valid(data) {
			errs = append(errs, fmt.Errorf("%s: marshaled config is not valid JSON: %s", protoName, confPath))
			continue
		}

		writes = append(writes, configWrite{path: confPath, data: data, perm: 0600})
	}

	if hasXray && l.nodeConfig != nil {
		data, err := routePkg.BuildXrayPanelRouting(l.nodeConfig.Routes)
		if err != nil {
			errs = append(errs, fmt.Errorf("xray panel routes: %w", err))
		} else {
			writes = append(writes, configWrite{
				path: filepath.Join(l.config.Paths.XrayConf, "04_routing.json"),
				data: data,
				perm: 0644,
			})
		}
	}

	if hasSingbox {
		statsPath := protocol.SingBoxStatsConfigPath(l.config.Paths.SingBoxConf)
		if l.config.NodeHeartbeat != nil && l.config.NodeHeartbeat.FlowControl {
			writes = append(writes, configWrite{path: statsPath, remove: true})
		} else {
			data, err := protocol.GenerateSingBoxStatsAPIConfigData(apiUsers)
			if err != nil {
				errs = append(errs, fmt.Errorf("sing-box stats config: %w", err))
			} else {
				writes = append(writes, configWrite{path: statsPath, data: data, perm: 0644})
			}
		}
		if l.nodeConfig != nil {
			routeData, err := routePkg.BuildSingBoxPanelRoute(l.nodeConfig.Routes)
			if err != nil {
				errs = append(errs, fmt.Errorf("sing-box panel routes: %w", err))
			} else {
				writes = append(writes, configWrite{
					path: filepath.Join(l.config.Paths.SingBoxConf, "04_xboard_route.json"),
					data: routeData,
					perm: 0644,
				})
			}
		}
	}

	if len(errs) > 0 {
		return nil, errors.Join(errs...)
	}
	return writes, nil
}

func managedUsersEqual(existing []*user.UserEntry, next []api.User) bool {
	if len(existing) != len(next) {
		return false
	}

	byID := make(map[int]*user.UserEntry, len(existing))
	for _, entry := range existing {
		if entry == nil {
			return false
		}
		if _, exists := byID[entry.ID]; exists {
			return false
		}
		byID[entry.ID] = entry
	}

	for _, apiUser := range next {
		entry, ok := byID[apiUser.ID]
		if !ok {
			return false
		}
		if entry.UUID != apiUser.UUID {
			return false
		}
		if entry.SpeedLimit != intPtrValue(apiUser.SpeedLimit) {
			return false
		}
		if entry.DeviceLimit != intPtrValue(apiUser.DeviceLimit) {
			return false
		}
	}

	return true
}

func managedCoreUsersEqual(existing []*user.UserEntry, next []api.User) bool {
	if len(existing) != len(next) {
		return false
	}

	byID := make(map[int]*user.UserEntry, len(existing))
	for _, entry := range existing {
		if entry == nil {
			return false
		}
		if _, exists := byID[entry.ID]; exists {
			return false
		}
		byID[entry.ID] = entry
	}

	for _, apiUser := range next {
		entry, ok := byID[apiUser.ID]
		if !ok {
			return false
		}
		if entry.UUID != apiUser.UUID {
			return false
		}
	}

	return true
}

func apiUsersFromEntries(entries []*user.UserEntry) []api.User {
	users := make([]api.User, 0, len(entries))
	for _, entry := range entries {
		if entry == nil {
			continue
		}
		u := api.User{
			ID:   entry.ID,
			UUID: entry.UUID,
		}
		if entry.SpeedLimit > 0 {
			limit := entry.SpeedLimit
			u.SpeedLimit = &limit
		}
		if entry.DeviceLimit > 0 {
			limit := entry.DeviceLimit
			u.DeviceLimit = &limit
		}
		users = append(users, u)
	}
	return users
}

type configWrite struct {
	path   string
	data   []byte
	perm   os.FileMode
	remove bool
}

type configWriteBackup struct {
	path   string
	exists bool
	data   []byte
	perm   os.FileMode
}

func applyConfigWrites(writes []configWrite, additionalPaths []string) (func() error, error) {
	paths := make([]string, 0, len(writes)+len(additionalPaths))
	seen := make(map[string]bool, cap(paths))
	for _, write := range writes {
		if write.path == "" || seen[write.path] {
			return nil, fmt.Errorf("missing or duplicate config write target: %q", write.path)
		}
		paths = append(paths, write.path)
		seen[write.path] = true
	}
	for _, path := range additionalPaths {
		if !seen[path] {
			paths = append(paths, path)
			seen[path] = true
		}
	}

	backups := make(map[string]configWriteBackup, len(paths))
	for _, path := range paths {
		backup := configWriteBackup{path: path}
		info, err := os.Lstat(path)
		switch {
		case err == nil:
			if !info.Mode().IsRegular() {
				return nil, fmt.Errorf("config target is not a regular file: %s", path)
			}
			data, readErr := os.ReadFile(path)
			if readErr != nil {
				return nil, fmt.Errorf("backup config %s: %w", path, readErr)
			}
			backup.exists = true
			backup.data = data
			backup.perm = info.Mode().Perm()
		case errors.Is(err, os.ErrNotExist):
		default:
			return nil, fmt.Errorf("stat config %s: %w", path, err)
		}
		backups[path] = backup
	}

	// A failed first deployment may restore the previous inbound contents,
	// but must not restore the world-readable mode used by old releases.
	for _, write := range writes {
		if write.perm == 0600 {
			backup := backups[write.path]
			backup.perm = write.perm
			backups[write.path] = backup
		}
	}

	for i, write := range writes {
		var err error
		if write.remove {
			err = os.Remove(write.path)
			if errors.Is(err, os.ErrNotExist) {
				err = nil
			}
		} else {
			err = security.AtomicWrite(write.path, write.data, write.perm)
		}
		if err != nil {
			rollbackErr := rollbackConfigWrites(paths[:i], backups)
			return nil, errors.Join(fmt.Errorf("update config %s: %w", write.path, err), rollbackErr)
		}
	}

	return func() error { return rollbackConfigWrites(paths, backups) }, nil
}

func rollbackConfigWrites(paths []string, backups map[string]configWriteBackup) error {
	var errs []error
	for i := len(paths) - 1; i >= 0; i-- {
		backup := backups[paths[i]]
		if backup.exists {
			if err := security.AtomicWrite(backup.path, backup.data, backup.perm); err != nil {
				errs = append(errs, fmt.Errorf("restore %s: %w", backup.path, err))
			}
			continue
		}
		if err := os.Remove(backup.path); err != nil && !errors.Is(err, os.ErrNotExist) {
			errs = append(errs, fmt.Errorf("remove new config %s: %w", backup.path, err))
		}
	}
	return errors.Join(errs...)
}

func validateManagedUsers(users []api.User) error {
	ids := make(map[int]struct{}, len(users))
	uuids := make(map[string]struct{}, len(users))
	for i, u := range users {
		if u.ID <= 0 {
			return fmt.Errorf("user[%d].id must be > 0, got %d", i, u.ID)
		}
		if _, ok := ids[u.ID]; ok {
			return fmt.Errorf("duplicate user id: %d", u.ID)
		}
		ids[u.ID] = struct{}{}

		if err := security.ValidateUUID(u.UUID); err != nil {
			return fmt.Errorf("user[%d].uuid invalid: %w", i, err)
		}
		if _, ok := uuids[u.UUID]; ok {
			return fmt.Errorf("user[%d].uuid duplicates an earlier user", i)
		}
		uuids[u.UUID] = struct{}{}
	}
	return nil
}

func intPtrValue(v *int) int {
	if v == nil {
		return 0
	}
	return *v
}

func isRealityProtocol(protoName string) bool {
	return protoName == "vless_reality_vision" ||
		protoName == "vless_reality_grpc" ||
		protoName == "vless_reality_xhttp"
}

// collectCoreTraffic reads cumulative counters and persists their delta with the next batch.
func (l *Loop) collectCoreTraffic(requireRunning bool) error {
	if l.config.NodeHeartbeat != nil && l.config.NodeHeartbeat.FlowControl {
		return nil
	}
	hasXray := false
	hasSingbox := false
	for _, protoName := range l.config.Protocols {
		if p, ok := l.registry.Get(protoName); ok {
			switch p.CoreType() {
			case "xray":
				hasXray = true
			case "singbox":
				hasSingbox = true
			}
		}
	}

	var errs []error
	collect := func(coreName string, collector *traffic.XrayStatsCollector) {
		epoch, err := l.coreManager.TrafficEpoch(coreName)
		if err != nil {
			errs = append(errs, err)
			return
		}
		if epoch == "" {
			if requireRunning {
				errs = append(errs, fmt.Errorf("%s 未运行，无法核对最新累计值", coreName))
			} else {
				l.logger.WithField("core", coreName).Warn("核心尚未运行，无法补采已停止进程的累计值")
			}
			return
		}
		stats, err := collector.CollectCumulative()
		if err != nil {
			errs = append(errs, fmt.Errorf("%s statistics: %w", coreName, err))
			return
		}
		after, err := l.coreManager.TrafficEpoch(coreName)
		if err != nil || after != epoch {
			errs = append(errs, fmt.Errorf("%s changed while capturing traffic", coreName))
			return
		}
		activeUsers, err := l.trafficReporter.Capture(coreName, epoch, stats)
		if err != nil {
			errs = append(errs, fmt.Errorf("%s traffic ledger: %w", coreName, err))
			return
		}
		if l.config.NodeHeartbeat == nil || !l.config.NodeHeartbeat.SignedTraffic {
			// Preserve the UniProxy activity estimate. The Stats API supplies no peer IP or connection count.
			for _, uid := range activeUsers {
				l.aliveTracker.Track(uid, "127.0.0.1")
			}
		}
	}
	if hasXray {
		collect("xray", l.xrayStats)
	}
	if hasSingbox {
		collect("singbox", l.singboxStats)
	}
	l.aliveTracker.CleanExpired(5 * time.Minute)
	return errors.Join(errs...)
}

// pushData 上报流量、在线用户、节点状态
func (l *Loop) pushData(ctx context.Context) error {
	if err := ctx.Err(); err != nil {
		return err
	}
	// 初始化静态信息（仅首次生效，内部使用 sync.Once）
	sysinfo.InitStaticInfo()

	var errs []error
	if err := l.collectCoreTraffic(true); err != nil {
		errs = append(errs, fmt.Errorf("流量采集或保存不完整: %w", err))
	}
	if err := l.FlushTraffic(ctx); err != nil {
		errs = append(errs, fmt.Errorf("待发流量尚未完成面板确认，将重试: %w", err))
	}

	if aliveSnapshot := l.aliveTracker.Snapshot(); len(aliveSnapshot) > 0 {
		if err := l.apiClient.PushAlive(ctx, aliveSnapshot); err != nil {
			errs = append(errs, fmt.Errorf("在线用户上报: %w", err))
		}
	}
	if l.config.MonitoringEnabled {
		status, err := sysinfo.CollectStatus()
		if err != nil {
			errs = append(errs, fmt.Errorf("采集节点状态: %w", err))
		} else if err := l.apiClient.PushStatus(ctx, status); err != nil {
			errs = append(errs, fmt.Errorf("节点状态上报: %w", err))
		}
	}

	return errors.Join(errs...)

}

// FlushTraffic sends previously captured traffic without reading or resetting core counters.
func (l *Loop) FlushTraffic(ctx context.Context) error {
	if l.trafficReporter == nil {
		return nil // FlowControl reports directly from the core journal.
	}
	return l.trafficReporter.Flush(ctx)
}

// userCache 用户缓存结构
type userCache struct {
	Timestamp int64      `json:"timestamp"`
	ETag      string     `json:"etag"`
	Users     []api.User `json:"users"`
}

// cacheUsers 缓存用户列表到本地文件
func (l *Loop) cacheUsers(users []api.User) {
	cachePath := filepath.Join(l.config.Paths.Cache, "users.json")
	cache := userCache{
		Timestamp: time.Now().Unix(),
		Users:     users,
	}
	if err := security.AtomicWriteJSON(cachePath, cache, 0600); err != nil {
		l.logger.WithError(err).Warn("缓存用户列表失败")
	}
}

// LoadCachedUsers 从缓存加载用户列表（API 不可达时使用）
func (l *Loop) LoadCachedUsers() ([]api.User, error) {
	cachePath := filepath.Join(l.config.Paths.Cache, "users.json")
	data, err := os.ReadFile(cachePath)
	if err != nil {
		return nil, err
	}
	var cache userCache
	if err := json.Unmarshal(data, &cache); err != nil {
		return nil, err
	}
	return cache.Users, nil
}
