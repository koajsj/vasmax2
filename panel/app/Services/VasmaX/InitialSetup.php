<?php

namespace App\Services\VasmaX;

use App\Models\Plan;
use App\Models\Server;
use App\Models\User;
use App\Models\VasmaXDevice;
use App\Services\Auth\WebCredentials;
use App\Services\SubscriptionCatalog;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class InitialSetup
{
    private const ID = 1;
    private const TABLE = 'v2_vasmax_initial_setup';

    private function pending(): Builder
    {
        return DB::table(self::TABLE)->where('id', self::ID)->whereNull('completed_at');
    }

    public function register(int $serverId, int $planId): void
    {
        DB::table(self::TABLE)->insert([
            'id' => self::ID, 'server_id' => $serverId, 'plan_id' => $planId,
        ]);
    }

    public function issueCode(): ?string
    {
        $code = bin2hex(random_bytes(32));
        $updated = $this->pending()->update([
            'code_hash' => hash('sha256', $code), 'expires_at' => time() + 3600,
            'admin_id' => null, 'token_id' => null, 'source_ip' => null,
        ]);

        return $updated === 1 ? $code : null;
    }

    public function isPending(): bool
    {
        return $this->pending()->exists();
    }

    public function redeem(Request $request, #[\SensitiveParameter] string $code): void
    {
        $updated = DB::transaction(function () use ($request, $code): int {
            WebCredentials::lockSessionUser($request->user());
            return $this->pending()->where('expires_at', '>', time())
                ->where('code_hash', hash('sha256', $code))->whereNull('token_id')
                ->update($this->browser($request) + ['code_hash' => null]);
        });
        abort_unless($updated === 1, 403, '设置代码无效、已使用或过期。请从服务器终端获取新代码。');
    }

    public function status(Request $request, SubscriptionCatalog $catalog): array
    {
        $state = $this->pending()->first();
        if ($state === null) {
            return ['status' => 'closed'];
        }
        $browser = $this->browser($request);
        if ($state->expires_at <= time() || (int) $state->admin_id !== $browser['admin_id']
            || (int) $state->token_id !== $browser['token_id'] || $state->source_ip !== $browser['source_ip']) {
            return ['status' => 'code_required'];
        }

        $server = Server::find($state->server_id);
        $plan = Plan::whereNull('archived_at')->find($state->plan_id);
        $now = time();
        $receipt = DB::table('v2_vasmax_node_apply_state as state')
            ->join('v2_vasmax_node_credentials as node', 'node.server_id', '=', 'state.server_id')
            ->where('state.server_id', $state->server_id)->whereNull('node.revoked_at')
            ->whereBetween('node.last_seen_at', [$now - 180, $now])->first(['state.*']);
        $nodeReady = $server?->show && $server->vasmax_drained_at === null
            && $receipt?->status === 'applied' && $receipt->offered_managed_flow && $receipt->offered_version
            && $receipt->offered_version === $receipt->applied_version && FlowPolicy::hasCurrentReceipt($server, $now);
        $user = null;
        $deviceCount = 0;
        $subscriptionReady = false;
        $accounts = User::where('plan_id', $state->plan_id)->where('is_admin', false)->where('is_staff', false)
            ->proxyEligible();
        foreach ($accounts->lazyById() as $candidate) {
            if ($catalog->status($candidate) !== 'active') {
                continue;
            }
            $devices = VasmaXDevice::where('user_id', $candidate->id)->whereNull('deleted_at')->whereNull('revoked_at');
            $count = $devices->count();
            $ready = false;
            if ($nodeReady && !$candidate->must_change_password && $count > 0) {
                $servers = array_values(array_filter(
                    $catalog->serversFor($candidate, $request, forDevice: true),
                    fn (array $item): bool => (int) ($item['id'] ?? 0) === (int) $state->server_id,
                ));
                foreach ($devices->cursor() as $device) {
                    if ($catalog->forDeviceServers($candidate, $device, $servers) !== []) {
                        $ready = true;
                        break;
                    }
                }
            }
            if ($ready) {
                $user = $candidate;
                $deviceCount = $count;
                $subscriptionReady = true;
                break;
            }
            if ($user === null || ($deviceCount === 0 && $count > 0)) {
                $user = $candidate;
                $deviceCount = $count;
            }
        }

        return [
            'status' => 'open', 'node_name' => $server?->name, 'protocol' => $server ? AccountPolicy::protocol($server) : null,
            'node_status' => $nodeReady ? 'applied' : ($receipt?->status === 'failed' ? 'failed' : 'pending'),
            'plan' => $plan?->only(['id', 'name', 'transfer_enable', 'device_limit']),
            'user' => $user?->only(['username', 'must_change_password']),
            'device_count' => $deviceCount,
            'subscription_ready' => $subscriptionReady,
            'portal_url' => 'https://' . (config('app.web_user_domain') ?: config('app.web_domain')) . '/account?section=devices',
        ];
    }

    public function complete(Request $request, SubscriptionCatalog $catalog): void
    {
        $status = $this->status($request, $catalog);
        abort_unless(($status['subscription_ready'] ?? false) && $status['plan'] !== null
            && !$status['user']['must_change_password'], 409, '请先完成初始改密和设备订阅确认。');
        $updated = DB::transaction(function () use ($request): int {
            WebCredentials::lockSessionUser($request->user());
            return $this->pending()->where($this->browser($request))->where('expires_at', '>', time())
                ->update([
                    'completed_at' => time(), 'admin_id' => null, 'token_id' => null,
                    'source_ip' => null, 'expires_at' => null, 'code_hash' => null,
                ]);
        });
        abort_unless($updated === 1, 409, '设置会话已失效或已完成。');
    }

    private function browser(Request $request): array
    {
        $user = $request->user();

        return [
            'admin_id' => (int) $user->id,
            'token_id' => (int) $user->currentAccessToken()->id,
            'source_ip' => $request->ip(),
        ];
    }
}
