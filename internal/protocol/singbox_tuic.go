package protocol

import (
	"encoding/json"
	"fmt"
	"net"
	"net/url"

	"vasmax/internal/api"
)

// Tuic sing-box Tuic 协议
type Tuic struct{}

func (t *Tuic) Name() string          { return "tuic" }
func (t *Tuic) CoreType() string      { return "singbox" }
func (t *Tuic) DefaultPort() int      { return 10081 }
func (t *Tuic) TransportType() string { return "quic" }

func (t *Tuic) GenerateInbound(params *InboundParams) (json.RawMessage, error) {
	inbound := singBoxInbound(params, "tuic", tuicUser)
	tls := singBoxInboundTLS(params)
	tls["alpn"] = []string{"h3"}
	cc := "bbr"
	if params.Tuic != nil && params.Tuic.CongestionControl != "" {
		cc = params.Tuic.CongestionControl
	}
	inbound["congestion_control"] = cc
	inbound["tls"] = tls
	return json.Marshal(inbound)
}

func tuicUser(user *api.User) singBoxUser {
	entry := namedUser(user)
	entry.UUID = user.UUID
	return entry
}

func (t *Tuic) GenerateURI(user *api.User, info *ServerInfo) string {
	params := url.Values{}
	params.Set("sni", info.Domain)
	params.Set("congestion_control", tuicCongestionControl(info))
	params.Set("alpn", "h3")
	params.Set("udp_relay_mode", "native")
	// 自签证书（无域名模式，Domain 是 IP）需要 insecure=1
	if net.ParseIP(info.Domain) != nil {
		params.Set("insecure", "1")
	}
	return fmt.Sprintf("tuic://%s:%s@%s?%s#%s", user.UUID, user.UUID, shareAuthority(effectiveHost(info), info.Port),
		params.Encode(), url.PathEscape(fmt.Sprintf("%s-tuic", info.Domain)))
}

func (t *Tuic) GenerateClashProxy(user *api.User, info *ServerInfo) map[string]interface{} {
	proxy := map[string]interface{}{
		"name":                  fmt.Sprintf("%s-tuic", info.Domain),
		"type":                  "tuic",
		"server":                info.Host,
		"port":                  info.Port,
		"uuid":                  user.UUID,
		"password":              user.UUID,
		"sni":                   info.Domain,
		"alpn":                  []string{"h3"},
		"congestion-controller": tuicCongestionControl(info),
		"udp-relay-mode":        "native",
		"client-fingerprint":    "chrome",
	}
	markClashUDP(proxy)
	markClashSkipCertVerify(proxy, info)
	return proxy
}

func (t *Tuic) GenerateSingBoxOutbound(user *api.User, info *ServerInfo) map[string]interface{} {
	outbound := map[string]interface{}{
		"type":               "tuic",
		"tag":                fmt.Sprintf("%s-tuic", info.Domain),
		"server":             info.Host,
		"server_port":        info.Port,
		"uuid":               user.UUID,
		"password":           user.UUID,
		"congestion_control": tuicCongestionControl(info),
		"udp_relay_mode":     "native",
		"tls": map[string]interface{}{
			"enabled":     true,
			"server_name": info.Domain,
			"alpn":        []string{"h3"},
		},
	}
	markSingBoxTLSInsecure(outbound, info)
	return outbound
}

func tuicCongestionControl(info *ServerInfo) string {
	if info != nil && info.Tuic != nil && info.Tuic.CongestionControl != "" {
		return info.Tuic.CongestionControl
	}
	return "bbr"
}
