package sysinfo

import (
	"io"
	"net/http"
	"net/netip"
	"strings"
	"time"
)

// DetectPublicIP returns a bounded public-address lookup, preferring IPv4.
func DetectPublicIP() string {
	if ip := detectPublicIPv4(); ip != "" {
		return ip
	}
	return detectPublicIPv6()
}

func detectPublicIPv4() string {
	return detectPublicAddress(true, []string{
		"https://api.ipify.org",
		"https://ifconfig.me/ip",
		"https://icanhazip.com",
	})
}

func detectPublicIPv6() string {
	return detectPublicAddress(false, []string{"https://api6.ipify.org"})
}

func detectPublicAddress(ipv4 bool, endpoints []string) string {
	client := &http.Client{Timeout: 5 * time.Second}
	for _, endpoint := range endpoints {
		resp, err := client.Get(endpoint)
		if err != nil {
			continue
		}
		// A textual IP and its whitespace fit in this limit. Reject longer
		// responses instead of accepting a valid-looking prefix.
		const maxResponse = 64
		body, err := io.ReadAll(io.LimitReader(resp.Body, maxResponse+1))
		resp.Body.Close()
		if err != nil || resp.StatusCode != http.StatusOK || len(body) > maxResponse {
			continue
		}
		address, err := netip.ParseAddr(strings.TrimSpace(string(body)))
		if err == nil && address.Zone() == "" && address.Unmap().Is4() == ipv4 {
			return address.Unmap().String()
		}
	}
	return ""
}
