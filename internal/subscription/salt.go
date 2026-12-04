package subscription

import (
	"crypto/md5"
	"crypto/rand"
	"encoding/hex"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"strings"
	"syscall"
	"vasmax/internal/security"
)

const (
	// SaltMinLength Salt 最小长度
	SaltMinLength = 8
	// SaltFilePath Salt 持久化文件相对路径
	SaltFilePath = "subscribe_local/subscribeSalt"
)

// GenerateSubscribePath 使用 MD5(email + salt) 生成订阅路径
func GenerateSubscribePath(email, salt string) string {
	h := md5.Sum([]byte(email + salt))
	return hex.EncodeToString(h[:])
}

// LoadOrCreateSalt 从文件加载 Salt，不存在则生成并保存
func LoadOrCreateSalt(baseDir string) (string, error) {
	saltPath := filepath.Join(baseDir, SaltFilePath)
	salt, err := readSalt(saltPath)
	if !errors.Is(err, os.ErrNotExist) {
		return salt, err
	}
	if err := os.MkdirAll(filepath.Dir(saltPath), 0700); err != nil {
		return "", err
	}
	lock, err := os.OpenFile(saltPath+".lock", os.O_CREATE|os.O_RDWR, 0600)
	if err != nil {
		return "", err
	}
	defer lock.Close()
	if err := syscall.Flock(int(lock.Fd()), syscall.LOCK_EX); err != nil {
		return "", err
	}
	salt, err = readSalt(saltPath)
	if !errors.Is(err, os.ErrNotExist) {
		return salt, err
	}
	salt = rand.Text()
	if err := security.AtomicWrite(saltPath, []byte(salt), 0600); err != nil {
		return "", err
	}
	return salt, nil
}

func readSalt(path string) (string, error) {
	data, err := os.ReadFile(path)
	if err != nil {
		return "", err
	}
	salt := strings.TrimSpace(string(data))
	if len(salt) < SaltMinLength {
		return "", fmt.Errorf("订阅密钥文件格式无效: %s", path)
	}
	return salt, nil
}

// SubscribeURL 生成完整订阅 URL
// 路径格式: /s/{emailMd5}/{format}，与 nginx location /s/ 配置一致
func SubscribeURL(domain, emailMd5, format string) string {
	return fmt.Sprintf("https://%s/s/%s/%s", domain, emailMd5, format)
}
