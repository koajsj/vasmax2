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
        return ($user->allowed_node_ids === null || in_array((int) $node->id, array_map('intval', $user->allowed_node_ids), true))
            && ($user->allowed_protocols === null || in_array(self::protocol($node), $user->allowed_protocols, true));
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
