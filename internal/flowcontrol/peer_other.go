//go:build !linux

package flowcontrol

import (
	"errors"
	"net"
)

func checkPeer(net.Conn) error { return errors.New("flow control requires Linux peer credentials") }
