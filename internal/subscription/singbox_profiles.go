package subscription

import (
	"encoding/json"
	"fmt"
)

func GenerateSingBoxFullProfileWithOptions(outbounds []map[string]interface{}, options ProfileOptions) ([]byte, error) {
	tags := make([]string, 0, len(outbounds))
	for _, ob := range outbounds {
		if tag, ok := ob["tag"].(string); ok {
			tags = append(tags, tag)
		}
	}

	dns, err := options.DNS.singBoxDNS()
	if err != nil {
		return nil, err
	}
	choices := []string{"block"}
	if len(tags) > 0 {
		choices = append([]string{"自动选择", "direct"}, tags...)
	}
	allOutbounds := []map[string]interface{}{
		{
			"type":      "selector",
			"tag":       "手动切换",
			"outbounds": choices,
			"default":   choices[0],
		},
	}
	if len(tags) > 0 {
		allOutbounds = append(allOutbounds, map[string]interface{}{
			"type":      "urltest",
			"tag":       "自动选择",
			"outbounds": tags,
			"url":       normalizeTestURL(options.TestURL),
			"interval":  "3m",
		})
	}
	allOutbounds = append(allOutbounds, outbounds...)
	allOutbounds = append(allOutbounds,
		map[string]interface{}{"type": "direct", "tag": "direct"},
		map[string]interface{}{"type": "block", "tag": "block"},
	)

	config := map[string]interface{}{
		"log": map[string]interface{}{
			"level": "info",
		},
		"dns": dns,
		"inbounds": []map[string]interface{}{
			{
				"type":         "tun",
				"tag":          "tun-in",
				"address":      []string{"172.19.0.1/30"},
				"auto_route":   true,
				"strict_route": true,
			},
		},
		"outbounds": allOutbounds,
		"route": map[string]interface{}{
			"auto_detect_interface":   true,
			"default_domain_resolver": "bootstrap",
			"rules": []map[string]interface{}{
				{"action": "sniff"},
				{"protocol": "dns", "action": "hijack-dns"},
				{"ip_is_private": true, "outbound": "direct"},
				{"rule_set": []string{"geosite-cn", "geoip-cn"}, "outbound": "direct"},
			},
			"rule_set": []map[string]string{
				{"tag": "geosite-cn", "type": "remote", "format": "binary",
					"url": "https://raw.githubusercontent.com/SagerNet/sing-geosite/rule-set/geosite-cn.srs"},
				{"tag": "geoip-cn", "type": "remote", "format": "binary",
					"url": "https://raw.githubusercontent.com/SagerNet/sing-geoip/rule-set/geoip-cn.srs"},
			},
		},
	}

	if len(tags) == 0 {
		config = map[string]interface{}{"outbounds": allOutbounds}
	}
	data, err := json.MarshalIndent(config, "", "  ")
	if err != nil {
		return nil, fmt.Errorf("failed to marshal full singbox profile: %w", err)
	}
	return data, nil
}
