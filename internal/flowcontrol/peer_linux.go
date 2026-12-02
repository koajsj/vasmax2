//go:build linux

package flowcontrol

import (
	"errors"
	"golang.org/x/sys/unix"
	"net"
	"os"
)

func checkPeer(conn net.Conn) error {
	unixConn, ok := conn.(*net.UnixConn)
	if !ok {
		return errors.New("invalid flow socket connection")
	}
	raw, err := unixConn.SyscallConn()
	if err != nil {
		return err
	}
	var credential *unix.Ucred
	var peerErr error
	err = raw.Control(func(fd uintptr) {
		credential, peerErr = unix.GetsockoptUcred(int(fd), unix.SOL_SOCKET, unix.SO_PEERCRED)
	})
	if err != nil {
		return err
	}
	if peerErr != nil {
		return peerErr
	}
	if credential == nil || int(credential.Uid) != os.Geteuid() {
		return errors.New("flow socket peer identity mismatch")
	}
	return nil
}
