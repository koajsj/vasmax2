//go:build !linux

package flowcontrol

import (
	"errors"
	"net"
)

func peerPID(net.Conn) (int32, error) {
	return 0, errors.New("flow control requires Linux peer credentials")
}
