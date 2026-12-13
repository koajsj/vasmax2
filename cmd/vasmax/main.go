package main

import (
	"context"
	"encoding/json"
	"flag"
	"fmt"
	"os"
	"os/signal"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"sync/atomic"
	"syscall"
	"time"

	"github.com/sirupsen/logrus"

	"vasmax/flowcore"
	"vasmax/internal/alive"
	"vasmax/internal/api"
	"vasmax/internal/audit"
	internalConfig "vasmax/internal/config"
	"vasmax/internal/core"
	"vasmax/internal/firewall"
	"vasmax/internal/flowcontrol"
	"vasmax/internal/i18n"
	menuPkg "vasmax/internal/menu"
	"vasmax/internal/nginx"
	"vasmax/internal/nodeheartbeat"
	"vasmax/internal/protocol"
	"vasmax/internal/rollback"
	"vasmax/internal/route"
	"vasmax/internal/security"
	"vasmax/internal/subscription"
	internalSync "vasmax/internal/sync"
	"vasmax/internal/sysinfo"
	"vasmax/internal/traffic"
	"vasmax/internal/user"
	"vasmax/internal/xaudit"
)

var version = "dev"

func main() {
	exitCode := 0
	defer func() {
		if exitCode != 0 {
			os.Exit(exitCode)
		}
	}()
	// 命令行参数
	configPath := flag.String("c", internalConfig.DefaultConfigPath, "配置文件路径")
	showVersion := flag.Bool("version", false, "显示版本号")
	showMenu := flag.Bool("menu", false, "显示交互式菜单")
	runHealth := flag.Bool("health", false, "运行健康检查")
	validateConfig := flag.Bool("validate-config", false, "仅读取和校验配置，然后退出")
	inspectJournal := flag.String("inspect-flow-journal", "", "离线校验已停写的 FlowCore WAL 并输出水位")
	writeConfigReference := flag.Bool("write-config-reference", false, "写入配置参考文件")
	updateGeoData := flag.Bool("update-geodata", false, "更新 Xray GeoIP 和 GeoSite 数据")
	flag.Parse()

	if *showVersion {
		fmt.Printf("VasmaX %s\n", version)
		return
	}
	if *inspectJournal != "" {
		watermark, err := flowcore.InspectJournal(*inspectJournal)
		if err == nil {
			err = json.NewEncoder(os.Stdout).Encode(watermark)
		}
		if err != nil {
			fmt.Fprintln(os.Stderr, "无法读取已停写的 FlowCore WAL 水位")
			exitCode = 1
		}
		return
	}

	if *writeConfigReference {
		if err := internalConfig.WriteReferenceConfig(*configPath); err != nil {
			fmt.Fprintf(os.Stderr, "写入配置参考文件失败: %v\n", err)
			os.Exit(1)
		}
		return
	}

	if *runHealth {
		os.Exit(sysinfo.RunHealthCheck(*configPath))
	}

	// 加载配置
	cfg, err := internalConfig.LoadConfig(*configPath)
	if err != nil {
		fmt.Fprintf(os.Stderr, "加载配置失败: %v\n", err)
		os.Exit(1)
	}

	// 校验配置
	if err := cfg.Validate(); err != nil {
		fmt.Fprintf(os.Stderr, "配置校验失败: %v\n", err)
		os.Exit(1)
	}
	if *validateConfig {
		return
	}

	// 初始化日志
	logger, logCleanup, logErr := internalConfig.InitLogger(&cfg.Log)
	if logErr != nil {
		fmt.Fprintf(os.Stderr, "初始化日志失败: %v\n", logErr)
		os.Exit(1)
	}
	defer logCleanup()
	if err := internalConfig.WriteReferenceConfig(*configPath); err != nil {
		logger.WithError(err).Warn("写入配置参考文件失败")
	}

	if *updateGeoData {
		ctx, cancel := context.WithTimeout(context.Background(), 10*time.Minute)
		defer cancel()
		if err := core.NewManager(cfg, logger).UpdateGeoData(ctx); err != nil {
			logger.WithError(err).Error("GeoData 更新失败")
			os.Exit(1)
		}
		logger.Info("Xray GeoData 摘要校验与成对发布完成")
		return
	}

	// 设置语言
	i18n.SetLang(cfg.Lang)

	// 初始化审计日志
	var auditLog *audit.Logger
	if cfg.Audit.Enabled {
		auditLog, err = audit.NewLogger(cfg.Audit.FilePath, int64(cfg.Audit.MaxSize)*1024*1024, cfg.Audit.MaxFiles)
		if err != nil {
			logger.WithError(err).Warn("初始化审计日志失败")
		} else {
			defer auditLog.Close()
		}
	}

	userMgr, err := user.NewManager()
	if err != nil {
		logger.WithError(err).Error("无法读取本地用户文件，已保留原文件")
		exitCode = 1
		return
	}
	if cfg.Standalone {
		if err := userMgr.RecoverFromXrayConfigs(cfg.Paths.XrayConf); err != nil {
			logger.WithError(err).Error("从旧 Xray 配置恢复用户失败")
			exitCode = 1
			return
		}
	}

	// 交互式菜单模式
	if *showMenu {
		coreMgr := core.NewManager(cfg, logger)
		reg := protocol.DefaultRegistry()
		rbMgr := rollback.NewManager("/etc/vasmax/snapshots", logger)
		subMgr := subscription.NewManager(cfg, reg, userMgr)
		routeMgr := route.NewManager(cfg.Paths.XrayConf, cfg.Paths.SingBoxConf, logger)
		btMgr := route.NewBTManager(routeMgr)
		blMgr := route.NewBlacklistManager(routeMgr)
		warpMgr := route.NewWARPManager(logger)
		nginxMgr := nginx.NewManager(cfg.Paths.NginxConf, logger)
		fwMgr := firewall.NewManager(logger)

		mainMenu := menuPkg.NewMainMenu(
			cfg, coreMgr, reg, rbMgr,
			userMgr, subMgr,
			routeMgr, btMgr, blMgr, warpMgr,
			nginxMgr, fwMgr,
			logger,
		)
		mainMenu.Show()
		return
	}

	// 守护进程模式
	logger.WithField("version", version).Info("VasmaX 启动中")

	// 初始化各模块
	aliveTrk := alive.NewTracker(cfg.NodeID)
	coreMgr := core.NewManager(cfg, logger)
	reg := protocol.DefaultRegistry()
	subMgr := subscription.NewManager(cfg, reg, userMgr)

	// 设置上下文和信号处理
	ctx, cancel := signal.NotifyContext(context.Background(), syscall.SIGTERM, syscall.SIGINT)
	defer cancel()

	var syncLoop *internalSync.Loop
	var pullInterval = 60 * time.Second
	var pushInterval = 60 * time.Second

	// 托管模式：启动 SyncLoop
	if !cfg.Standalone && cfg.APIHost != "" {
		trafficLock, err := traffic.LockState(cfg.Paths.Cache)
		if err != nil {
			logger.WithError(err).Fatal("无法锁定流量台账")
		}
		defer trafficLock.Close()

		if _, err := os.Lstat(filepath.Join(cfg.Paths.Cache, "traffic.json")); err == nil {
			logger.Warn("旧流量快照缺少批次标识，已原样保留，请与面板账目人工核对")
		} else if !os.IsNotExist(err) {
			logger.WithError(err).Fatal("无法检查旧流量快照")
		}
		apiClient := api.NewClient(cfg.APIHost, cfg.APIToken, cfg.NodeID, cfg.NodeType, logger)
		if cfg.APIPrefix != "" {
			apiClient.SetAPIPrefix(cfg.APIPrefix)
		}

		// 确保 Xray Stats API 配置存在（托管模式需要采集流量）
		if err := protocol.EnsureStatsConfig(cfg.Paths.XrayConf, true); err != nil {
			logger.WithError(err).Warn("配置 Xray Stats API 失败")
		}

		// Signed nodes obtain listener and account settings from one snapshot.
		var nodeCfg *api.NodeConfig
		if cfg.NodeHeartbeat == nil {
			nodeCfg, err = fetchAndCacheConfig(ctx, apiClient, cfg, logger)
			if err != nil {
				logger.WithError(err).Warn("获取节点配置失败，使用默认间隔")
			}
		}

		nodeConfigChanged := false
		if nodeCfg != nil {
			if nodeCfg.BaseConfig.PullInterval > 0 {
				pullInterval = time.Duration(nodeCfg.BaseConfig.PullInterval) * time.Second
			}
			if nodeCfg.BaseConfig.PushInterval > 0 {
				pushInterval = time.Duration(nodeCfg.BaseConfig.PushInterval) * time.Second
			}
			if applyManagedNodeConfig(cfg, nodeCfg, reg, logger) {
				nodeConfigChanged = true
				if err := internalConfig.SaveConfig(*configPath, cfg); err != nil {
					logger.WithError(err).Warn("保存 Xboard 下发配置失败")
				}
			}
		}
		pullInterval = clampManagedInterval("pull_interval", pullInterval, cfg.Sync.MinPullIntervalSeconds, logger)
		pushInterval = clampManagedInterval("push_interval", pushInterval, cfg.Sync.MinPushIntervalSeconds, logger)

		syncLoop = internalSync.NewLoop(apiClient, userMgr, aliveTrk, coreMgr, reg, cfg, nodeCfg, logger, auditLog)
		flowTraffic := cfg.NodeHeartbeat != nil && cfg.NodeHeartbeat.FlowControl
		signedTraffic := cfg.NodeHeartbeat != nil && cfg.NodeHeartbeat.SignedTraffic
		legacyDir := filepath.Join(cfg.Paths.Cache, "legacy-traffic")
		signedDir := filepath.Join(cfg.Paths.Cache, "signed-traffic")
		for _, mode := range []struct {
			dir    string
			active bool
		}{
			{legacyDir, !flowTraffic && !signedTraffic},
			{signedDir, signedTraffic},
		} {
			if mode.active {
				continue
			}
			pending, err := traffic.HasPendingReports(mode.dir)
			if err != nil {
				logger.WithError(err).Fatal("无法检查待确认流量台账")
			}
			if pending {
				logger.Fatal("另一上报模式仍有待确认流量，请先核对并完成上报再切换")
			}
		}
		if flowTraffic {
			if len(cfg.Protocols) != 1 || !protocolMatchesNodeType(cfg.Protocols[0], cfg.NodeType) {
				logger.Fatal("flow_control 要求节点只配置面板指定的一种协议")
			}
			matchedCore := ""
			if p, ok := reg.Get(cfg.Protocols[0]); ok {
				matchedCore = p.CoreType()
			}
			if matchedCore == "" {
				logger.Fatal("flow_control 未找到对应节点协议的核心")
			}
			if signedTraffic {
				logger.Fatal("flow_control 与 signed_traffic 不能同时开启")
			}
			if err := coreMgr.VerifyManagedFlowCore(matchedCore); err != nil {
				logger.WithError(err).Fatal("受控核心安装校验失败")
			}
		} else if signedTraffic {
			signed, err := nodeheartbeat.New(cfg.APIHost, cfg.APIPrefix, cfg.NodeHeartbeat.KeyID, cfg.NodeHeartbeat.SecretFile)
			if err != nil {
				logger.WithError(err).Fatal("签名流量客户端初始化失败")
			}
			reporter, err := traffic.OpenReporter(signedDir, signed.AuditScope(cfg.NodeID, cfg.NodeType), signed.SendTraffic)
			if err != nil {
				logger.WithError(err).Fatal("签名流量缓存初始化失败")
			}
			syncLoop.SetTrafficReporter(reporter)
		} else {
			reporter, err := traffic.OpenLegacyReporter(legacyDir, apiClient.TrafficScope(), apiClient.PushTrafficBatch)
			if err != nil {
				logger.WithError(err).Fatal("兼容节点流量台账初始化失败")
			}
			syncLoop.SetTrafficReporter(reporter)
		}
		if nodeConfigChanged {
			syncLoop.MarkConfigDirty("xboard node config changed")
			if cfg.NodeHeartbeat == nil {
				if err := syncLoop.RunOnce(ctx); err != nil {
					logger.WithError(err).Warn("启动前同步失败，将继续启动现有核心配置")
				}
			}
		}
	}

	if ctx.Err() == nil {
		if changed, err := menuPkg.SyncRealityRuntime(nil, cfg); err != nil {
			logger.WithError(err).Warn("启动前同步 Reality 入站配置失败")
		} else if changed {
			logger.Info("启动前已根据 config.yaml 同步 Reality 入站配置")
		}
	}

	// A signed managed node starts stopped cores only after an authenticated snapshot.
	if ctx.Err() == nil && (syncLoop == nil || cfg.NodeHeartbeat == nil) {
		if err := coreMgr.StartAll(); err != nil {
			logger.WithError(err).Warn("启动核心失败")
		}
	}

	if ctx.Err() == nil && cfg.Standalone && subMgr != nil {
		if err := subMgr.GenerateAll(); err != nil {
			logger.WithError(err).Warn("启动时重新生成订阅失败")
		} else {
			logger.Info("启动时已根据当前配置重新生成订阅")
		}
	}

	var signedReportsDone <-chan struct{}
	var syncDone chan struct{}
	if ctx.Err() == nil && syncLoop != nil {
		var flowGate *flowcontrol.Gate
		if cfg.NodeHeartbeat != nil && cfg.NodeHeartbeat.FlowControl {
			var coreNames []string
			for _, name := range cfg.Protocols {
				if p, ok := reg.Get(name); ok {
					coreName := p.CoreType()
					if coreName == "singbox" {
						coreName = "sing-box"
					}
					if !slices.Contains(coreNames, coreName) {
						coreNames = append(coreNames, coreName)
					}
				}
			}
			flowGate = flowcontrol.NewGate(coreNames)
			syncLoop.SetFlowGate(flowGate)
		}
		signedReportsDone = startManagedSignedReports(ctx, cfg, logger, flowGate)
		syncDone = make(chan struct{})
		go func() {
			defer close(syncDone)
			defer func() {
				if r := recover(); r != nil {
					logger.Errorf("SyncLoop panic: %v", r)
				}
			}()
			syncLoop.Start(ctx, pullInterval, pushInterval)
		}()

		logger.Info("托管模式已启动")
	} else {
		logger.Info("独立模式运行中")
	}

	select {
	case <-ctx.Done():
		logger.Info("收到退出信号，开始优雅关闭")
	case <-syncDone:
		if ctx.Err() == nil {
			logger.Error("节点同步意外退出，正在保存流量并退出以便服务恢复")
			exitCode = 1
		}
	}

	// 优雅关闭
	cancel()
	if syncDone != nil {
		<-syncDone
	}
	if signedReportsDone != nil {
		<-signedReportsDone
	}

	// Pending Stats API batches are already on disk when shutdown begins.
	if syncLoop != nil {
		shutdownCtx, shutdownCancel := context.WithTimeout(context.Background(), 10*time.Second)
		if err := syncLoop.FlushTraffic(shutdownCtx); err != nil {
			logger.WithError(err).Warn("关闭时流量上报未完成，保留待上报数据")
		}
		shutdownCancel()
	}

	logger.Info("VasmaX 已退出")
}

func startManagedSignedReports(ctx context.Context, cfg *internalConfig.Config, logger *logrus.Logger, flowGate *flowcontrol.Gate) <-chan struct{} {
	opts := cfg.NodeHeartbeat
	if opts == nil {
		if cfg.XrayAccessAudit != nil {
			logger.Warn("Xray 访问审计需要 node_heartbeat")
		}
		return nil
	}
	client, err := nodeheartbeat.New(cfg.APIHost, cfg.APIPrefix, opts.KeyID, opts.SecretFile)
	if err != nil {
		logger.WithError(err).Warn("Xboard-Plus 节点心跳配置无效")
		return nil
	}
	var workers sync.WaitGroup
	var auditActive atomic.Bool
	if auditOpts := cfg.XrayAccessAudit; auditOpts != nil {
		stateDir := filepath.Join(cfg.Paths.Cache, "xray-access-audit")
		scope := client.AuditScope(cfg.NodeID, cfg.NodeType)
		workers.Go(func() {
			bridge, err := xaudit.Open(auditOpts.AccessLog, stateDir, auditOpts.TimeZone, scope)
			if err != nil {
				logger.WithError(err).Warn("Xray 访问审计初始化失败")
				return
			}
			defer bridge.Close()
			auditActive.Store(bridge.SourceReady())
			defer auditActive.Store(false)
			if err := bridge.Run(ctx, client.SendAudit, logger); err != nil {
				logger.WithError(err).Warn("Xray 访问审计已停止，检查点已保留")
			}
		})
	}
	if opts.FlowControl {
		seen := make(map[string]bool)
		var engines []*flowcontrol.Client
		registry := protocol.DefaultRegistry()
		for _, name := range cfg.Protocols {
			p, ok := registry.Get(name)
			if !ok || seen[p.CoreType()] {
				continue
			}
			coreName := p.CoreType()
			engine, err := flowcontrol.New(coreName)
			if err != nil {
				logger.WithError(err).Error("flow core 配置无效")
				continue
			}
			seen[coreName] = true
			engines = append(engines, engine)
			wireName := coreName
			if wireName == "singbox" {
				wireName = "sing-box"
			}
			workers.Go(func() { client.RunFlowCore(ctx, logger, cfg.NodeID, wireName, engine, flowGate) })
			workers.Go(func() { client.RunFlowJournal(ctx, logger, wireName, engine) })
		}
		connectionPoll := 10 * time.Second
		if opts.ConnectionPollSeconds > 0 {
			connectionPoll = time.Duration(opts.ConnectionPollSeconds) * time.Second
		}
		workers.Go(func() {
			client.RunFlowConnections(ctx, logger, engines, filepath.Join(cfg.Paths.Cache, "flow-connection-receipt.json"), connectionPoll)
		})
	}
	workers.Go(func() { client.Run(ctx, logger, auditActive.Load) })
	if opts.SingBoxConnectionSecretFile != "" && !opts.FlowControl {
		nodeType := cfg.NodeType
		if slices.ContainsFunc(cfg.Protocols, func(name string) bool { return protocolMatchesNodeType(name, nodeType) }) {
			workers.Go(func() {
				client.RunConnections(ctx, logger, opts.SingBoxConnectionSecretFile, opts.SingBoxConnectionCAFile, nodeType)
			})
		} else {
			logger.Warn("sing-box 连接管理未找到与托管节点类型匹配的入站")
		}
	}
	done := make(chan struct{})
	go func() {
		defer close(done)
		workers.Wait()
	}()
	return done
}

// fetchAndCacheConfig fetches node config from API and caches it locally.
// Falls back to cached config if API is unreachable.
func fetchAndCacheConfig(ctx context.Context, client *api.Client, cfg *internalConfig.Config, logger *logrus.Logger) (*api.NodeConfig, error) {
	nodeCfg, err := client.FetchConfig(ctx)
	if err != nil {
		// Try loading from cache.
		logger.WithError(err).Warn("API 不可达，尝试加载缓存配置")
		cached, cacheErr := loadCachedConfig(filepath.Join(cfg.Paths.Cache, "node_config.json"))
		if cacheErr != nil {
			return nil, fmt.Errorf("API 不可达且无缓存: %w", err)
		}
		return cached, nil
	}
	if nodeCfg == nil {
		// 304 not modified, load from cache.
		return loadCachedConfig(filepath.Join(cfg.Paths.Cache, "node_config.json"))
	}

	// Apply server_port override.
	if nodeCfg.ServerPort > 0 {
		logger.WithField("server_port", nodeCfg.ServerPort).Info("使用 API 下发端口")
	}

	// Cache the config.
	cacheNodeConfig(filepath.Join(cfg.Paths.Cache, "node_config.json"), nodeCfg, logger)

	return nodeCfg, nil
}

// nodeConfigCache wraps NodeConfig with timestamp for caching.
type nodeConfigCache struct {
	Timestamp int64           `json:"timestamp"`
	Config    *api.NodeConfig `json:"config"`
}

func loadCachedConfig(path string) (*api.NodeConfig, error) {
	data, err := os.ReadFile(path)
	if err != nil {
		return nil, err
	}
	var cache nodeConfigCache
	if err := json.Unmarshal(data, &cache); err != nil {
		return nil, err
	}
	if cache.Config != nil {
		if err := cache.Config.Validate(); err != nil {
			return nil, err
		}
	}
	return cache.Config, nil
}

func cacheNodeConfig(path string, cfg *api.NodeConfig, logger *logrus.Logger) {
	cache := nodeConfigCache{
		Timestamp: time.Now().Unix(),
		Config:    cfg,
	}
	if err := security.AtomicWriteJSON(path, cache, 0600); err != nil {
		logger.WithError(err).Warn("写入节点配置缓存失败")
	}
}

func applyManagedNodeConfig(cfg *internalConfig.Config, nodeCfg *api.NodeConfig, reg *protocol.Registry, logger *logrus.Logger) bool {
	if cfg == nil || nodeCfg == nil {
		return false
	}

	changed := false
	if nodeCfg.ServerName != "" && cfg.TLS.Domain != nodeCfg.ServerName {
		cfg.TLS.Domain = nodeCfg.ServerName
		changed = true
	}

	if nodeCfg.ServerPort <= 0 {
		return changed
	}

	matches := managedDirectProtocols(cfg, reg)
	if len(matches) != 1 {
		if len(matches) > 1 {
			logger.WithFields(logrus.Fields{
				"node_type": cfg.NodeType,
				"protocols": matches,
			}).Warn("Xboard 下发端口匹配到多个直连协议，跳过自动覆盖以避免端口冲突")
		}
		return changed
	}

	if cfg.ProtocolPorts == nil {
		cfg.ProtocolPorts = make(map[string]int)
	}
	if cfg.ProtocolPorts[matches[0]] != nodeCfg.ServerPort {
		cfg.ProtocolPorts[matches[0]] = nodeCfg.ServerPort
		logger.WithFields(logrus.Fields{
			"protocol": matches[0],
			"port":     nodeCfg.ServerPort,
		}).Info("已应用 Xboard 下发监听端口")
		changed = true
	}

	return changed
}

func managedDirectProtocols(cfg *internalConfig.Config, reg *protocol.Registry) []string {
	var matches []string
	for _, protoName := range cfg.Protocols {
		p, ok := reg.Get(protoName)
		if !ok || protocol.NeedsNginxProxy(p) {
			continue
		}
		if protocolMatchesNodeType(protoName, cfg.NodeType) {
			matches = append(matches, protoName)
		}
	}
	return matches
}

func protocolMatchesNodeType(protoName, nodeType string) bool {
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
