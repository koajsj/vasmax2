//go:build linux

package flowcontrol

import (
	"errors"
	"net"
	"os"

	"golang.org/x/sys/unix"
)

func peerPID(conn net.Conn) (int32, error) {
	unixConn, ok := conn.(*net.UnixConn)
	if !ok {
		return 0, errors.New("invalid flow socket connection")
	}
	raw, err := unixConn.SyscallConn()
	if err != nil {
		return 0, err
	}
	var credential *unix.Ucred
	var peerErr error
	err = raw.Control(func(fd uintptr) {
		credential, peerErr = unix.GetsockoptUcred(int(fd), unix.SOL_SOCKET, unix.SO_PEERCRED)
	})
	if err != nil {
		return 0, err
	}
	if peerErr != nil {
		return 0, peerErr
	}
	if credential == nil || int(credential.Uid) != os.Geteuid() || credential.Pid <= 0 {
		return 0, errors.New("flow socket peer identity mismatch")
	}
	return credential.Pid, nil
}
