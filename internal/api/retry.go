package api

import (
	"context"
	"fmt"
	"net/http"
	"time"

	"github.com/sirupsen/logrus"
)

// 重试间隔：2s, 4s, 8s（指数退避）
var retryDelays = []time.Duration{
	2 * time.Second,
	4 * time.Second,
	8 * time.Second,
}

// doWithRetry 带指数退避重试的请求执行
// 仅对 5xx 和网络错误重试，4xx（非 304）不重试
// HTTP 错误日志只包含状态码。
func doWithRetry(ctx context.Context, fn func() (*http.Response, error), logger *logrus.Logger) (*http.Response, error) {
	if ctx == nil {
		ctx = context.Background()
	}

	var lastErr error

	for attempt := 0; attempt <= len(retryDelays); attempt++ {
		if err := ctx.Err(); err != nil {
			return nil, err
		}

		resp, err := fn()
		if err != nil {
			if ctxErr := ctx.Err(); ctxErr != nil {
				return nil, ctxErr
			}
			// 网络错误，重试
			lastErr = err
			if attempt < len(retryDelays) {
				logger.WithFields(logrus.Fields{
					"attempt": attempt + 1,
					"delay":   retryDelays[attempt],
					"error":   err.Error(),
				}).Warn("请求网络错误，准备重试")
				if err := sleepWithContext(ctx, retryDelays[attempt]); err != nil {
					return nil, err
				}
				continue
			}
			return nil, fmt.Errorf("请求失败（已重试 %d 次）: %w", len(retryDelays), lastErr)
		}

		// 4xx 不重试（非 304）
		if resp.StatusCode >= 400 && resp.StatusCode < 500 {
			logger.WithField("status", resp.StatusCode).Error("API 返回客户端错误，不重试")
			return resp, nil
		}

		// 5xx 重试
		if resp.StatusCode >= 500 {
			resp.Body.Close()
			lastErr = fmt.Errorf("服务端错误: HTTP %d", resp.StatusCode)
			if attempt < len(retryDelays) {
				logger.WithFields(logrus.Fields{
					"status":  resp.StatusCode,
					"attempt": attempt + 1,
					"delay":   retryDelays[attempt],
				}).Warn("API 返回服务端错误，准备重试")
				if err := sleepWithContext(ctx, retryDelays[attempt]); err != nil {
					return nil, err
				}
				continue
			}
			return nil, fmt.Errorf("请求失败（已重试 %d 次）: %w", len(retryDelays), lastErr)
		}

		// 2xx/3xx 成功
		return resp, nil
	}

	return nil, fmt.Errorf("请求失败（已重试 %d 次）: %w", len(retryDelays), lastErr)
}

func sleepWithContext(ctx context.Context, delay time.Duration) error {
	if delay <= 0 {
		return ctx.Err()
	}
	timer := time.NewTimer(delay)
	defer timer.Stop()

	select {
	case <-ctx.Done():
		return ctx.Err()
	case <-timer.C:
		return nil
	}
}
