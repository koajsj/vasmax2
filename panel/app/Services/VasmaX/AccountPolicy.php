<?php

namespace App\Services\VasmaX;

use App\Models\Server;
use App\Models\User;
use Illuminate\Validation\Rule;

final class AccountPolicy
{
    public const PROTOCOLS = [
        'vless', 'vmess', 'trojan', 'hysteria', 'hysteria2', 'tuic',
        'anytls', 'socks', 'naive', 'http', 'shadowsocks', 'mieru',
    ];

    public static function rules(): array
    {
        return [
            'daily_quota_bytes' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:9007199254740991'],
            'monthly_quota_bytes' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:9007199254740991'],
            'connection_limit' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
            'allowed_protocols' => ['sometimes', 'nullable', 'list', 'max:12'],
            'allowed_protocols.*' => ['distinct', Rule::in(self::PROTOCOLS)],
            'allowed_node_ids' => ['sometimes', 'nullable', 'list', 'max:500'],
            'allowed_node_ids.*' => ['integer', 'distinct', Rule::exists('v2_server', 'id')],
        ];
    }

    public static function permits(User $user, Server $node): bool
    {
        $plan = $user->plan;
        return $plan?->archived_at === null
            && self::permitsSelection($node, $user->allowed_node_ids, $user->allowed_protocols)
            && self::permitsSelection($node, $plan?->allowed_node_ids, $plan?->allowed_protocols);
    }

    private static function permitsSelection(Server $node, ?array $nodes, ?array $protocols): bool
    {
        return ($nodes === null || in_array((int) $node->id, array_map('intval', $nodes), true))
            && ($protocols === null || in_array(self::protocol($node), $protocols, true));
    }

    /**
     * A positive account or plan limit applies independently. Zero and null add no cap.
     *
     * @return array{upload_mbps: int, download_mbps: int, total_mbps: int}
     */
    public static function rateLimits(User $user): array
    {
        $plan = $user->plan;
        return [
            'upload_mbps' => self::positiveMinimum((int) $user->upload_mbps, (int) $plan?->upload_mbps),
            'download_mbps' => self::positiveMinimum((int) $user->download_mbps, (int) $plan?->download_mbps),
            'total_mbps' => self::positiveMinimum((int) $user->speed_limit, (int) $plan?->speed_limit),
        ];
    }

    private static function positiveMinimum(int $account, int $plan): int
    {
        return $account > 0 && $plan > 0 ? min($account, $plan) : max(0, $account, $plan);
    }

    public static function supportsDevice(string $protocol): bool
    {
        return in_array($protocol, ['vless', 'vmess', 'trojan', 'hysteria2', 'tuic', 'anytls', 'socks'], true);
    }

    public static function protocol(Server $node): string
    {
        return $node->type === 'hysteria' && (int) data_get($node->protocol_settings, 'version') === 2
            ? 'hysteria2' : $node->type;
    }
}
