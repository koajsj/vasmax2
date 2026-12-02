package xaudit

import (
	"net"
	"net/netip"
	"regexp"
	"strconv"
	"strings"
	"time"

	"vasmax/internal/nodeheartbeat"
)

// Xray's native file logger adds local wall-clock microseconds, and accepted
// AccessMessage entries have an optional detour followed by the user's email.
const accessTimeLayout = "2006/01/02 15:04:05.000000"

var acceptedAccess = regexp.MustCompile(`^([0-9]{4}/[0-9]{2}/[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\.[0-9]{6}) from (?:\S+|(?:(?:tcp|udp):)?\[Masked IPv[46]\](?::[0-9]+)?) accepted (tcp|udp):(\S+)(?: \[[^\x00-\x1f\[\]]{1,256}\])? email: user_([1-9][0-9]{0,9})(?:-device_([0-9a-f]{32}))?(?:-credential_[0-9a-f]{16})?$`)

var hostnameLabel = regexp.MustCompile(`^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$`)
var hostnameASCII = regexp.MustCompile(`^[a-zA-Z0-9.-]+$`)

func parseAccessLine(line []byte, zone *time.Location) (nodeheartbeat.AuditEvent, bool) {
	var event nodeheartbeat.AuditEvent
	text := strings.TrimSuffix(strings.TrimSuffix(string(line), "\n"), "\r")
	match := acceptedAccess.FindStringSubmatch(text)
	if match == nil {
		return event, false
	}
	stamp, err := time.ParseInLocation(accessTimeLayout, match[1], zone)
	if err != nil || stamp.Unix() <= 0 {
		return event, false
	}
	// Go can normalize a local wall time that never occurred during a DST jump.
	if stamp.Format(accessTimeLayout) != match[1] {
		return event, false
	}
	// The native log contains no UTC offset, so a repeated fall-back time is ambiguous.
	_, offset := stamp.Zone()
	for _, nearby := range []time.Time{stamp.Add(-24 * time.Hour), stamp.Add(24 * time.Hour)} {
		_, otherOffset := nearby.Zone()
		if otherOffset != offset && stamp.Add(time.Duration(offset-otherOffset)*time.Second).Format(accessTimeLayout) == match[1] {
			return event, false
		}
	}
	userID, err := strconv.ParseUint(match[4], 10, 31)
	if err != nil {
		return event, false
	}
	host, port, err := net.SplitHostPort(match[3])
	if err != nil {
		return event, false
	}
	portNum, err := strconv.ParseUint(port, 10, 16)
	if err != nil || portNum == 0 {
		return event, false
	}
	if ip, err := netip.ParseAddr(host); err == nil && ip.Zone() == "" {
		value := ip.Unmap().String()
		event.TargetIP = &value
	} else {
		if !hostnameASCII.MatchString(host) {
			return event, false
		}
		domain := strings.ToLower(strings.TrimSuffix(host, "."))
		if !validDomain(domain) {
			return event, false
		}
		if _, err := netip.ParseAddr(domain); err == nil {
			return event, false
		}
		event.Domain = &domain
	}
	event.UserID = int(userID)
	if match[5] != "" {
		deviceID := match[5]
		event.DeviceID = &deviceID
	}
	event.RecordedAt = stamp.Unix()
	event.Network = match[2]
	event.TargetPort = int(portNum)
	return event, true
}

func validDomain(domain string) bool {
	if len(domain) > 253 || !strings.Contains(domain, ".") {
		return false
	}
	for _, label := range strings.Split(domain, ".") {
		if !hostnameLabel.MatchString(label) {
			return false
		}
	}
	return true
}
