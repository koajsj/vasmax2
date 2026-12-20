package protocol

import (
	"encoding/json"
	"fmt"

	"vasmax/internal/api"
)

// Socks5 sing-box Socks5 协议
type Socks5 struct{}

func (s *Socks5) Name() string          { return "socks5" }
func (s *Socks5) CoreType() string      { return "singbox" }
func (s *Socks5) DefaultPort() int      { return 10082 }
func (s *Socks5) TransportType() string { return "tcp" }

func (s *Socks5) GenerateInbound(params *InboundParams) (json.RawMessage, error) {
	inbound := singBoxInbound(params, "socks", plainUser)
	applySingBoxTCPKeepAlive(inbound, params)
	return json.Marshal(inbound)
}

func (s *Socks5) GenerateURI(user *api.User, info *ServerInfo) string {
	host := effectiveHost(info)
	return fmt.Sprintf("socks5://%s:%s@%s#%s",
		user.PlainAuthName(), user.UUID,
		shareAuthority(host, info.Port),
		fmt.Sprintf("%s-socks5", host))
}

func (s *Socks5) GenerateClashProxy(user *api.User, info *ServerInfo) map[string]interface{} {
	proxy := map[string]interface{}{
		"name":     fmt.Sprintf("%s-socks5", info.Domain),
		"type":     "socks5",
		"server":   info.Host,
		"port":     info.Port,
		"username": user.PlainAuthName(),
		"password": user.UUID,
	}
	markClashUDP(proxy)
	return proxy
}

func (s *Socks5) GenerateSingBoxOutbound(user *api.User, info *ServerInfo) map[string]interface{} {
	return map[string]interface{}{
		"type":        "socks",
		"tag":         fmt.Sprintf("%s-socks5", info.Domain),
		"server":      info.Host,
		"server_port": info.Port,
		"username":    user.PlainAuthName(),
		"password":    user.UUID,
	}
}
