package protocol

import (
	"encoding/json"
	"fmt"
	"net"
	"net/url"

	"vasmax/internal/api"
)

// AnyTLS sing-box AnyTLS 协议
type AnyTLS struct{}

func (a *AnyTLS) Name() string          { return "anytls" }
func (a *AnyTLS) CoreType() string      { return "singbox" }
func (a *AnyTLS) DefaultPort() int      { return 31303 }
func (a *AnyTLS) TransportType() string { return "tcp" }

func (a *AnyTLS) GenerateInbound(params *InboundParams) (json.RawMessage, error) {
	inbound := singBoxInbound(params, "anytls", anyTLSUser)
	tls := singBoxInboundTLS(params)
	tls["server_name"] = params.Domain
	tls["alpn"] = inboundTLSALPN(params)
	inbound["tls"] = tls
	if len(params.PaddingScheme) > 0 {
		inbound["padding_scheme"] = params.PaddingScheme
	}
	applySingBoxTCPKeepAlive(inbound, params)
	return json.Marshal(inbound)
}

func anyTLSUser(user *api.User) singBoxUser {
	entry := namedUser(user)
	entry.Name += "-anytls"
	return entry
}

func (a *AnyTLS) GenerateURI(user *api.User, info *ServerInfo) string {
	params := url.Values{}
	params.Set("peer", info.Domain)
	// 自签证书（无域名模式，Domain 是 IP）需要 insecure=1
	if net.ParseIP(info.Domain) != nil {
		params.Set("insecure", "1")
	} else {
		params.Set("insecure", "0")
		params.Set("sni", info.Domain)
	}
	return fmt.Sprintf("anytls://%s@%s?%s#%s", user.UUID, shareAuthority(effectiveHost(info), info.Port), params.Encode(),
		url.PathEscape(fmt.Sprintf("%s-anytls", info.Domain)))
}

func (a *AnyTLS) GenerateClashProxy(user *api.User, info *ServerInfo) map[string]interface{} {
	proxy := map[string]interface{}{
		"name":               fmt.Sprintf("%s-anytls", info.Domain),
		"type":               "anytls",
		"server":             info.Host,
		"port":               info.Port,
		"password":           user.UUID,
		"sni":                info.Domain,
		"client-fingerprint": "chrome",
		"udp":                true,
		"alpn":               serverInfoTLSALPN(info),
	}
	markClashSkipCertVerify(proxy, info)
	return proxy
}

func (a *AnyTLS) GenerateSingBoxOutbound(user *api.User, info *ServerInfo) map[string]interface{} {
	outbound := map[string]interface{}{
		"type":        "anytls",
		"tag":         fmt.Sprintf("%s-anytls", info.Domain),
		"server":      info.Host,
		"server_port": info.Port,
		"password":    user.UUID,
		"tls": map[string]interface{}{
			"enabled":     true,
			"server_name": info.Domain,
			"alpn":        serverInfoTLSALPN(info),
		},
	}
	markSingBoxTLSInsecure(outbound, info)
	return outbound
}
