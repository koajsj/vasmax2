package protocol

import (
	"encoding/json"
	"fmt"
	"net/url"

	"vasmax/internal/api"
)

// Naive sing-box Naive 协议
type Naive struct{}

func (n *Naive) Name() string          { return "naive" }
func (n *Naive) CoreType() string      { return "singbox" }
func (n *Naive) DefaultPort() int      { return 31304 }
func (n *Naive) TransportType() string { return "tcp" }

func (n *Naive) GenerateInbound(params *InboundParams) (json.RawMessage, error) {
	inbound := singBoxInbound(params, "naive", plainUser)
	inbound["tls"] = singBoxInboundTLS(params)
	applySingBoxTCPKeepAlive(inbound, params)
	return json.Marshal(inbound)
}

func (n *Naive) GenerateURI(user *api.User, info *ServerInfo) string {
	username := user.PlainAuthName()
	return fmt.Sprintf("naive+https://%s:%s@%s#%s",
		url.PathEscape(username), url.PathEscape(user.UUID),
		shareAuthority(effectiveHost(info), info.Port),
		url.PathEscape(fmt.Sprintf("%s-naive", info.Domain)))
}

func (n *Naive) GenerateClashProxy(user *api.User, info *ServerInfo) map[string]interface{} {
	// ClashMeta 不原生支持 naive，返回基础信息
	proxy := map[string]interface{}{
		"name":     fmt.Sprintf("%s-naive", info.Domain),
		"type":     "naive",
		"server":   info.Host,
		"port":     info.Port,
		"username": user.PlainAuthName(),
		"password": user.UUID,
		"sni":      info.Domain,
	}
	markClashSkipCertVerify(proxy, info)
	return proxy
}

func (n *Naive) GenerateSingBoxOutbound(user *api.User, info *ServerInfo) map[string]interface{} {
	outbound := map[string]interface{}{
		"type":        "naive",
		"tag":         fmt.Sprintf("%s-naive", info.Domain),
		"server":      info.Host,
		"server_port": info.Port,
		"username":    user.PlainAuthName(),
		"password":    user.UUID,
		"tls": map[string]interface{}{
			"enabled":     true,
			"server_name": info.Domain,
		},
	}
	markSingBoxTLSInsecure(outbound, info)
	return outbound
}
