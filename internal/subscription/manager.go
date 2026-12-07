package subscription

import (
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"net"
	"os"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"syscall"

	"vasmax/internal/config"
	"vasmax/internal/protocol"
	"vasmax/internal/security"
	"vasmax/internal/sysinfo"
	"vasmax/internal/user"
)

const profileInputsFile = ".published-inputs.sha256"

var errPublicIPProbe = errors.New("failed to resolve public server IP; set subscription.server_ip manually")

// Manager 订阅管理器
type Manager struct {
	config   *config.Config
	registry *protocol.Registry
	users    *user.Manager
}

// NewManager 创建订阅管理器
func NewManager(cfg *config.Config, reg *protocol.Registry, um *user.Manager) *Manager {
	return &Manager{
		config:   cfg,
		registry: reg,
		users:    um,
	}
}

func (m *Manager) Salt() (string, error) {
	if m.config.Subscription.Salt != "" {
		return m.config.Subscription.Salt, nil
	}
	return LoadOrCreateSalt("/etc/vasmax")
}

// A source edit and publication must not interleave across the menu and daemon.
func lockSubscriptionPublication() (*os.File, error) {
	dir := filepath.Dir(filepath.Join(privateSubscriptionBase, remoteSubscriptionFile))
	if err := os.MkdirAll(dir, 0700); err != nil {
		return nil, err
	}
	if err := checkSubscriptionDirectory(dir); err != nil {
		return nil, err
	}
	lock, err := os.OpenFile(filepath.Join(dir, "publish.lock"),
		os.O_CREATE|os.O_RDWR|syscall.O_NOFOLLOW|syscall.O_NONBLOCK, 0600)
	if err != nil {
		return nil, err
	}
	info, err := lock.Stat()
	if err != nil || !info.Mode().IsRegular() || info.Mode().Perm() != 0600 ||
		int(info.Sys().(*syscall.Stat_t).Uid) != os.Geteuid() {
		lock.Close()
		return nil, errors.New("订阅发布锁必须由当前服务独占")
	}
	if err := syscall.Flock(int(lock.Fd()), syscall.LOCK_EX|syscall.LOCK_NB); err != nil {
		lock.Close()
		return nil, fmt.Errorf("订阅正在更新，请稍后重试: %w", err)
	}
	return lock, nil
}

func (m *Manager) ReplaceRemoteSubscriptions(previous, next []RemoteSubscription) error {
	lock, err := lockSubscriptionPublication()
	if err != nil {
		return err
	}
	defer lock.Close()
	current, err := LoadRemoteSubscriptions(m.config.Paths.Subscribe)
	if err != nil {
		return err
	}
	if !slices.Equal(current, previous) {
		return errors.New("远程订阅列表已变化，请重新打开菜单")
	}
	// Withdraw distributed profiles before changing source membership. Cached
	// links held by clients remain outside the publisher's control.
	if err := m.withdrawDefaultProfiles(); err != nil {
		return err
	}
	return saveRemoteSubscriptions(next)
}

func (m *Manager) withdrawDefaultProfiles() error {
	root := filepath.Clean(m.config.Paths.Subscribe)
	if err := checkSubscriptionRoot(root); err != nil {
		if os.IsNotExist(err) {
			return nil
		}
		return err
	}
	entries, err := os.ReadDir(root)
	if err != nil {
		return err
	}
	for _, entry := range entries {
		if entry.IsDir() && isGeneratedSubscribeDir(entry.Name()) {
			if err := withdrawProfiles(filepath.Join(root, entry.Name()), "default", profileInputsFile); err != nil {
				return err
			}
		}
	}
	return nil
}

func withdrawProfiles(dir string, profiles ...string) error {
	if err := checkSubscriptionDirectory(dir); err != nil {
		if os.IsNotExist(err) {
			return nil
		}
		return err
	}
	var errs []error
	for _, profile := range profiles {
		if err := os.Remove(filepath.Join(dir, profile)); err != nil && !os.IsNotExist(err) {
			errs = append(errs, err)
		}
	}
	return errors.Join(errors.Join(errs...), syncSubscriptionDir(dir))
}

func syncSubscriptionDir(dir string) error {
	file, err := os.Open(dir)
	if err != nil {
		return err
	}
	defer file.Close()
	return file.Sync()
}

// RemoveLocalUser withdraws files before changing the local roster, while
// holding the same cross-process lock that gates publication.
func (m *Manager) RemoveLocalUser(u *user.UserEntry) error {
	lock, err := lockSubscriptionPublication()
	if err != nil {
		return err
	}
	defer lock.Close()

	users, _, err := m.users.LocalSubscriptionUsers()
	if err != nil {
		return err
	}
	if !slices.ContainsFunc(users, func(entry *user.UserEntry) bool { return entry.UUID == u.UUID && entry.Email == u.Email }) {
		return errors.New("本地账号已变化，请重新读取账号列表")
	}

	root := filepath.Clean(m.config.Paths.Subscribe)
	if err := checkSubscriptionRoot(root); err == nil {
		salt, err := m.Salt()
		if err != nil {
			return err
		}
		dir := filepath.Join(root, GenerateSubscribePath(u.Email, salt))
		if err := withdrawProfiles(dir, "default", "clash", "singbox", profileInputsFile); err != nil {
			return err
		}
	} else if !os.IsNotExist(err) {
		return err
	}
	return m.users.RemoveLocalUser(u.UUID)
}

// GenerateAll 为所有用户生成所有格式订阅文件
func (m *Manager) GenerateAll() error {
	lock, err := lockSubscriptionPublication()
	if err != nil {
		return err
	}
	defer lock.Close()

	allUsers := m.users.GetAllUsers()
	var unloaded []string
	if m.config.Standalone {
		allUsers, unloaded, err = m.users.LocalSubscriptionUsers()
		if err != nil {
			return fmt.Errorf("读取本地订阅账号: %w", err)
		}
	}
	expected := make(map[string]struct{}, len(allUsers)+len(unloaded))
	if len(allUsers) == 0 && len(unloaded) == 0 {
		return m.pruneStaleSubscriptionDirs(expected)
	}
	salt, err := m.Salt()
	if err != nil {
		return fmt.Errorf("读取订阅密钥: %w", err)
	}
	for _, user := range allUsers {
		expected[GenerateSubscribePath(user.Email, salt)] = struct{}{}
	}
	for _, email := range unloaded {
		expected[GenerateSubscribePath(email, salt)] = struct{}{}
	}
	pruneErr := m.pruneStaleSubscriptionDirs(expected)
	remote, aliases, sourceErr := m.fetchRemoteSubscriptions()
	// Compute the shared identity once even when there are many accounts.
	inputs := m.publicationInputs(remote, aliases, sourceErr)
	getServerIP := sync.OnceValues(m.resolveServerIP)
	var errs []error
	errs = append(errs, pruneErr, sourceErr)
	if len(unloaded) != 0 {
		errs = append(errs, errors.New("本地账号已变化，需重新载入账号后发布完整订阅"))
	}
	for _, u := range allUsers {
		if err := m.publishForUser(u, salt, remote, aliases, sourceErr, getServerIP, inputs); err != nil {
			errs = append(errs, fmt.Errorf("用户 %d: %w", u.ID, err))
		}
	}
	return errors.Join(errs...)
}

// GenerateForUser 为单个用户生成所有格式订阅文件
func (m *Manager) GenerateForUser(u *user.UserEntry) error {
	lock, err := lockSubscriptionPublication()
	if err != nil {
		return err
	}
	defer lock.Close()
	if m.config.Standalone {
		users, _, err := m.users.LocalSubscriptionUsers()
		if err != nil {
			return err
		}
		current := slices.IndexFunc(users, func(entry *user.UserEntry) bool { return entry.UUID == u.UUID && entry.Email == u.Email })
		if current == -1 {
			return errors.New("本地订阅账号已撤销")
		}
		u = users[current]
	}
	salt, err := m.Salt()
	if err != nil {
		return fmt.Errorf("读取订阅密钥: %w", err)
	}
	remote, aliases, sourceErr := m.fetchRemoteSubscriptions()
	return errors.Join(sourceErr, m.publishForUser(u, salt, remote, aliases, sourceErr, sync.OnceValues(m.resolveServerIP), m.publicationInputs(remote, aliases, sourceErr)))
}

// publicationInputs fingerprints the inputs only, never persisting credentials
// or remote URLs. A remote error cannot prove that an old default is current.
func (m *Manager) publicationInputs(contents [][]byte, aliases []string, sourceErr error) []byte {
	if sourceErr != nil {
		return nil
	}
	data, err := json.Marshal(m.config)
	if err != nil {
		return nil
	}
	names, err := json.Marshal(aliases)
	if err != nil {
		return nil
	}
	hash := sha256.New()
	for _, body := range append([][]byte{data, names}, contents...) {
		sum := sha256.Sum256(body)
		hash.Write(sum[:])
	}
	return hash.Sum(nil)
}

func profileInputs(shared []byte, u *user.UserEntry) string {
	if shared == nil {
		return ""
	}
	raw, err := json.Marshal(u)
	if err != nil {
		return ""
	}
	sum := sha256.Sum256(append(append([]byte(nil), shared...), raw...))
	return hex.EncodeToString(sum[:])
}

func hasPublishedInputs(dir, fingerprint string) bool {
	if fingerprint == "" || checkSubscriptionDirectory(dir) != nil {
		return false
	}
	path := filepath.Join(dir, profileInputsFile)
	info, err := os.Lstat(path)
	if err != nil || !info.Mode().IsRegular() || info.Mode().Perm() != 0600 || info.Size() != sha256.Size*2 {
		return false
	}
	owner, ok := info.Sys().(*syscall.Stat_t)
	if !ok || int(owner.Uid) != os.Geteuid() {
		return false
	}
	data, err := os.ReadFile(path)
	return err == nil && string(data) == fingerprint
}

func (m *Manager) publishForUser(u *user.UserEntry, salt string, contents [][]byte, aliases []string, sourceErr error, getServerIP func() (string, error), inputs []byte) error {
	root := filepath.Clean(m.config.Paths.Subscribe)
	dir := filepath.Join(root, GenerateSubscribePath(u.Email, salt))
	fingerprint := profileInputs(inputs, u)
	if err := m.generateForUser(u, salt, contents, aliases, sourceErr == nil, getServerIP, fingerprint); err != nil {
		if rootErr := checkSubscriptionRoot(root); rootErr != nil {
			return errors.Join(err, rootErr)
		}
		// A transient address lookup error is not a revocation. Keep only a
		// fully published generation for this exact account and input set.
		if m.config.Standalone && errors.Is(err, errPublicIPProbe) && hasPublishedInputs(dir, fingerprint) {
			return fmt.Errorf("保留上次完整订阅: %w", err)
		}
		return errors.Join(err, withdrawProfiles(dir, "default", "clash", "singbox", profileInputsFile))
	}
	return nil
}

func (m *Manager) generateForUser(u *user.UserEntry, salt string, remoteContents [][]byte, aliases []string, publishDefault bool, getServerIP func() (string, error), fingerprint string) error {
	protocols := m.getInstalledProtocols()
	apiUser := u.ToAPIUser()

	emailMd5 := GenerateSubscribePath(u.Email, salt)
	root := filepath.Clean(m.config.Paths.Subscribe)
	if err := checkSubscriptionRoot(root); err != nil {
		return err
	}
	subDir := filepath.Join(m.config.Paths.Subscribe, emailMd5)
	if err := os.Mkdir(subDir, 0750); err != nil && !os.IsExist(err) {
		return fmt.Errorf("failed to create subscribe dir: %w", err)
	}
	if err := checkSubscriptionDirectory(subDir); err != nil {
		return err
	}

	var uris []string
	var clashProxies []map[string]interface{}
	var sbOutbounds []map[string]interface{}
	for _, p := range protocols {
		infos, err := m.buildServerInfosForProtocol(p, getServerIP)
		if err != nil {
			return fmt.Errorf("%s server info: %w", p.Name(), err)
		}
		for _, info := range infos {
			uri := p.GenerateURI(apiUser, info)
			if uri != "" {
				uris = append(uris, uri)
			}
			if proxy := p.GenerateClashProxy(apiUser, info); proxy != nil {
				clashProxies = append(clashProxies, proxy)
			}
			if ob := p.GenerateSingBoxOutbound(apiUser, info); ob != nil {
				sbOutbounds = append(sbOutbounds, ob)
			}
		}
	}

	// 生成 Base64 URI 订阅
	base64Content := EncodeBase64Subscription(uris)

	// 合并远程订阅（如果有配置）
	if len(remoteContents) > 0 {
		merged, err := MergeRemote([]byte(base64Content), remoteContents, aliases)
		if err != nil {
			return err
		}
		base64Content = string(merged)
	}

	subDomain := m.config.Subscription.Domain
	if subDomain == "" {
		subDomain = m.config.TLS.Domain
	}
	profileOptions := ProfileOptionsFromConfig(m.config.Subscription)
	clashData, err := GenerateClashFullProfileWithOptions(clashProxies, subDomain, profileOptions)
	if err != nil {
		return fmt.Errorf("failed to generate clash profile: %w", err)
	}
	sbData, err := GenerateSingBoxFullProfileWithOptions(sbOutbounds, profileOptions)
	if err != nil {
		return fmt.Errorf("failed to generate singbox profile: %w", err)
	}
	// Invalidate the receipt before replacing any profile. An interrupted
	// generation must not make a mixed set eligible for fallback later.
	remove := []string{profileInputsFile}
	if !publishDefault {
		remove = append(remove, "default")
	}
	if err := withdrawProfiles(subDir, remove...); err != nil {
		return err
	}
	for _, profile := range []struct {
		name string
		data []byte
	}{{"default", []byte(base64Content)}, {"clash", clashData}, {"singbox", sbData}} {
		if profile.name == "default" && !publishDefault {
			continue
		}
		if err := security.AtomicWrite(filepath.Join(subDir, profile.name), profile.data, 0640); err != nil {
			return fmt.Errorf("failed to write %s subscription: %w", profile.name, err)
		}
	}
	if fingerprint != "" {
		if err := security.AtomicWrite(filepath.Join(subDir, profileInputsFile), []byte(fingerprint), 0600); err != nil {
			return err
		}
		return syncSubscriptionDir(subDir)
	}
	return nil
}

func (m *Manager) fetchRemoteSubscriptions() ([][]byte, []string, error) {
	remoteSubs, err := LoadRemoteSubscriptions(m.config.Paths.Subscribe)
	if err != nil {
		return nil, nil, fmt.Errorf("读取远程订阅配置: %w", err)
	}
	var contents [][]byte
	var aliases []string
	for index, subscription := range remoteSubs {
		data, err := FetchRemote(&subscription)
		if err != nil {
			return nil, nil, fmt.Errorf("拉取第 %d 个远程订阅: %w", index+1, err)
		}
		contents = append(contents, data)
		aliases = append(aliases, subscription.Alias)
	}
	if _, err := MergeRemote(nil, contents, aliases); err != nil {
		return nil, nil, err
	}
	return contents, aliases, nil
}

func (m *Manager) pruneStaleSubscriptionDirs(expected map[string]struct{}) error {
	if m == nil || m.config == nil {
		return nil
	}
	subscribeDir := strings.TrimSpace(m.config.Paths.Subscribe)
	if subscribeDir == "" {
		return nil
	}
	clean := filepath.Clean(subscribeDir)
	if err := checkSubscriptionRoot(clean); err != nil {
		if os.IsNotExist(err) {
			return nil
		}
		return err
	}
	entries, err := os.ReadDir(clean)
	if err != nil {
		return err
	}
	var errs []error
	for _, entry := range entries {
		if !entry.IsDir() || !isGeneratedSubscribeDir(entry.Name()) {
			continue
		}
		if _, ok := expected[entry.Name()]; ok {
			continue
		}
		path := filepath.Join(clean, entry.Name())
		if err := os.RemoveAll(path); err != nil {
			errs = append(errs, fmt.Errorf("remove stale subscription directory: %w", err))
		}
	}
	return errors.Join(errs...)
}

func checkSubscriptionRoot(path string) error {
	resolved, err := filepath.EvalSymlinks(path)
	if err != nil {
		return err
	}
	if !filepath.IsAbs(path) || path == "/" || resolved != path {
		return errors.New("subscription directory must be absolute and must not contain symlinks")
	}
	return checkSubscriptionDirectory(path)
}

func checkSubscriptionDirectory(path string) error {
	info, err := os.Lstat(path)
	if err != nil {
		return err
	}
	owner, ok := info.Sys().(*syscall.Stat_t)
	if !ok || int(owner.Uid) != os.Geteuid() || !info.IsDir() || info.Mode().Perm()&0022 != 0 {
		return errors.New("subscription directory must be owned by the service and cannot be writable by others")
	}
	return nil
}

func isGeneratedSubscribeDir(name string) bool {
	if len(name) != 32 {
		return false
	}
	for _, r := range name {
		if (r >= '0' && r <= '9') || (r >= 'a' && r <= 'f') {
			continue
		}
		return false
	}
	return true
}

func (m *Manager) buildServerInfosForProtocol(p protocol.Protocol, getIP func() (string, error)) ([]*protocol.ServerInfo, error) {
	info, err := m.buildServerInfoForProtocol(p, getIP)
	if err != nil {
		return nil, err
	}
	if p.Name() != "vless_reality_vision" || info.Reality == nil || len(m.config.Reality.Targets) == 0 {
		return []*protocol.ServerInfo{info}, nil
	}

	targets := m.config.Reality.EffectiveTargets(info.Port)
	infos := make([]*protocol.ServerInfo, 0, len(targets))
	for _, target := range targets {
		reality := m.config.Reality
		reality.ServerName = target.ServerName
		reality.Dest = target.Dest
		reality.Port = target.Port
		reality.Targets = nil

		next := *info
		next.Port = target.Port
		next.Reality = &reality
		next.Name = protocol.RealitySubscriptionName(info.Host, target, "reality")
		infos = append(infos, &next)
	}
	if len(infos) == 0 {
		return []*protocol.ServerInfo{info}, nil
	}
	return infos, nil
}

// buildServerInfoForProtocol 为指定协议构建正确的 ServerInfo
func (m *Manager) buildServerInfoForProtocol(p protocol.Protocol, getIP func() (string, error)) (*protocol.ServerInfo, error) {
	// 外部端口：Nginx 反代协议用 443，直连协议用配置端口或默认端口。
	port := protocol.ExternalPort(p, m.config)

	// 域名：优先使用协议独立域名，否则全局域名
	domain := m.config.GetProtocolDomain(p.Name())
	if domain == "" {
		domain = m.config.TLS.Domain
	}

	// 无域名模式（Reality / sing-box nodomain）
	mode := ""
	if m.config.ProtocolModes != nil {
		mode = m.config.ProtocolModes[p.Name()]
	}
	if mode == "" && strings.Contains(p.Name(), "reality") {
		mode = "nodomain"
	}

	host := domain
	if mode == "nodomain" {
		// 无域名模式：用服务器公网 IP 作为连接地址
		ip, err := getIP()
		if err != nil {
			return nil, err
		}
		host = ip
		domain = ip
	}

	// WS/HTTPUpgrade 路径
	path := ""
	switch p.TransportType() {
	case "ws", "httpupgrade", "xhttp":
		path = protocol.DefaultWSPath(p)
	}

	// gRPC serviceName
	serviceName := ""
	if p.TransportType() == "grpc" {
		serviceName = protocol.DefaultGRPCServiceName(p)
	}

	info := &protocol.ServerInfo{
		Host:        host,
		Port:        port,
		Domain:      domain,
		Path:        path,
		ServiceName: serviceName,
		ALPN:        m.config.ALPN.ALPNList(),
	}

	if m.config.CDN.Enabled && m.config.CDN.Address != "" {
		info.CDNHost = m.config.CDN.Address
	}
	if m.config.Reality.PrivateKey != "" {
		info.Reality = &m.config.Reality
	}
	if p.Name() == "tuic" {
		info.Tuic = &m.config.Tuic
	}

	return info, nil
}

// getInstalledProtocols 获取已安装的协议列表
func (m *Manager) getInstalledProtocols() []protocol.Protocol {
	var protocols []protocol.Protocol
	for _, name := range m.config.Protocols {
		if p, ok := m.registry.Get(name); ok {
			protocols = append(protocols, p)
		}
	}
	return protocols
}

// resolveServerIP 获取服务器公网 IP（用于无域名模式订阅链接）
func (m *Manager) resolveServerIP() (string, error) {
	if m.config != nil {
		configured := strings.TrimSpace(m.config.Subscription.ServerIP)
		if configured != "" {
			if net.ParseIP(configured) == nil {
				return "", fmt.Errorf("subscription.server_ip is invalid: %s", configured)
			}
			return configured, nil
		}
	}
	if ip := sysinfo.DetectPublicIP(); ip != "" {
		return ip, nil
	}
	return "", errPublicIPProbe
}
