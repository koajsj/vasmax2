<?php

namespace App\Support;

use Illuminate\Support\Carbon;

final class PortalDisplay
{
    public static function bytes(int|string|null $bytes): string
    {
        if ($bytes === null) {
            return '未知';
        }
        if ((int) $bytes < 1024) {
            return $bytes . ' B';
        }

        $value = (float) $bytes;
        foreach (['KiB', 'MiB', 'GiB', 'TiB', 'PiB', 'EiB'] as $unit) {
            $value /= 1024;
            if ($value < 1024 || $unit === 'EiB') {
                return number_format($value, 2) . ' ' . $unit;
            }
        }
    }

    public static function timestamp(int|string|null $timestamp, string $empty = '未知'): string
    {
        return $timestamp ? Carbon::createFromTimestamp((int) $timestamp, 'UTC')->format('Y-m-d H:i') . ' UTC' : $empty;
    }

    public static function status(string $status): string
    {
        return match ($status) {
            'active' => '可用',
            'account_blocked' => '账号受限',
            'device_unavailable' => '所选设备已停用或不可用，请重新选择',
            'inactive' => '账号已停用',
            'banned' => '账号已封禁',
            'closed' => '账号已关闭',
            'no_subscription' => '尚未分配访问策略',
            'no_nodes' => '暂无可用节点',
            'expired' => '账号已到期',
            'device_pending' => '等待节点确认设备凭证',
            'quota_exhausted' => '流量配额已用尽',
            'quota_unattributed' => '本期流量待对账，订阅暂不可用',
            'https_required' => '订阅需要有效的 HTTPS 地址',
            'unavailable' => '暂不可用',
            'pending' => '等待节点应用',
            'applied' => '节点已应用',
            'partial' => '部分节点已应用',
            'failed' => '节点应用失败',
            default => '状态待确认',
        };
    }
}
