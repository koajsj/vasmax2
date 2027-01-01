<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAuditLog;
use App\Models\Plan;
use App\Models\Server;
use App\Models\User;
use App\Models\VasmaXAccessEvent;
use App\Models\VasmaXDevice;
use App\Models\VasmaXNodeCredential;
use App\Services\Auth\WebCredentials;
use App\Services\TrafficResetService;
use App\Services\SubscriptionCatalog;
use App\Services\VasmaX\AccountPolicy;
use App\Services\VasmaX\FlowPolicy;
use App\Services\VasmaX\TrafficLedger;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

final class VasmaXOperationsController extends Controller
{
    private const USER_FIELDS = [
        'id', 'username', 'email', 'plan_id', 'group_id', 'is_admin', 'is_staff', 'expired_at', 'u', 'd',
        'transfer_enable', 'daily_quota_bytes', 'monthly_quota_bytes', 'speed_limit', 'upload_mbps',
        'download_mbps', 'connection_limit', 'device_limit', 'remarks', 'allowed_protocols', 'allowed_node_ids',
        'created_at', 'last_login_at', 'password_changed_at', 'subscription_updated_at', 'reset_count',
    ];

    public function users(Request $request): JsonResponse
    {
        $states = ['active', 'expired', 'suspended', 'banned', 'closed'];
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', Rule::in(['all', ...$states])],
            'sort' => ['nullable', Rule::in(['id', 'username', 'email', 'expired_at', 'created_at', 'last_login_at', 'state'])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $now = time();
        $state = "(CASE WHEN closed_at IS NOT NULL THEN 'closed' WHEN banned = 1 THEN 'banned' "
            . "WHEN suspended_at IS NOT NULL THEN 'suspended' "
            . "WHEN expired_at <= ? AND is_admin = 0 AND COALESCE(is_staff, 0) = 0 THEN 'expired' ELSE 'active' END)";
        $query = User::query()->select(self::USER_FIELDS)->selectRaw("$state AS state", [$now]);
        if (isset($data['q'])) {
            $term = '%' . strtr($data['q'], ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $query->where(fn ($rows) => $rows->whereRaw("username LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("email LIKE ? ESCAPE '!'", [$term]));
        }
        if (in_array($data['state'] ?? null, $states, true)) {
            $query->whereRaw("$state = ?", [$now, $data['state']]);
        }
        $page = $query->orderBy($data['sort'] ?? 'id', $data['direction'] ?? 'desc')->orderBy('id')
            ->paginate($data['per_page'] ?? 20);
        return $this->secure($this->page($page));
    }

    public function user(int $id, TrafficLedger $ledger): JsonResponse
    {
        $user = User::query()->findOrFail($id);
        $data = $user->only(self::USER_FIELDS);
        $data['state'] = match (true) {
            $user->closed_at !== null => 'closed',
            $user->banned => 'banned',
            $user->suspended_at !== null => 'suspended',
            !$user->allowsWebLogin() => 'expired',
            default => 'active',
        };
        $data['quota_summary'] = $ledger->summary($user);
        $data['can_reset_traffic'] = app(TrafficResetService::class)->canReset($user);
        $data['node_operations'] = $this->accountOperations($user);
        $data['online_connections'] = null;
        return $this->secure($data);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        if (is_string($request->input('username'))) {
            $request->merge(['username' => strtolower($request->input('username'))]);
        }
        $data = $request->validate(AccountPolicy::rules() + [
            'username' => ['sometimes', 'nullable', 'string', 'regex:/^[a-z0-9][a-z0-9_.-]{2,63}$/D', Rule::unique('v2_user')->ignore($id)],
            'email' => ['sometimes', 'nullable', 'string', 'email:strict', 'max:64', Rule::unique('v2_user')->ignore($id)],
            'expired_at' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'plan_id' => ['sometimes', 'nullable', 'integer', Rule::exists('v2_plan', 'id')->whereNull('archived_at')],
            'transfer_enable' => ['sometimes', 'integer', 'min:0', 'max:9007199254740991'],
            'speed_limit' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
            'upload_mbps' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
            'download_mbps' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000'],
            'device_limit' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000'],
            'remarks' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        try {
            DB::transaction(function () use ($request, $id, $data): void {
                $plan = isset($data['plan_id'])
                    ? Plan::whereNull('archived_at')->lockForUpdate()->findOrFail($data['plan_id'])
                    : null;
                WebCredentials::lockSessionUser($request->user());
                $user = User::query()->lockForUpdate()->findOrFail($id);
                abort_if($user->closed_at || $user->is_admin || $user->is_staff, 403);
                $user->fill($data);
                abort_unless($user->username || $user->email, 422, '请保留用户名或邮箱作为登录凭证。');
                if ($user->isDirty('plan_id')) {
                    $user->group_id = $plan?->group_id;
                    if ($plan !== null) {
                        $user->fill(array_diff_key($plan->accountLimits(), $data));
                    }
                }
                if ($user->isDirty()) {
                    if ($user->isDirty(['username', 'email', 'expired_at'])) {
                        app(WebCredentials::class)->revoke($user);
                    } else {
                        $user->saveOrFail();
                    }
                    WebCredentials::record($user, $request->user()->id, 'account_policy_updated', $request->ip());
                }
            });
        } catch (UniqueConstraintViolationException) {
            return $this->fail([409, '用户名或邮箱已被使用']);
        }
        return $this->user($id, app(TrafficLedger::class));
    }

    public function resetTraffic(Request $request, int $id, TrafficResetService $service): JsonResponse
    {
        $data = $request->validate([
            'confirm' => ['required', 'accepted'],
            'expected_reset_count' => ['required', 'integer', 'min:0'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);
        $target = User::findOrFail($id);
        abort_if($target->is_admin || $target->is_staff || $target->closed_at, 403);
        abort_unless($service->manualReset($target, [
            'expected_reset_count' => (int) $data['expected_reset_count'],
            'reason' => $data['reason'] ?? null,
        ], $request->user()), 409, '流量状态已变化或该账号无法重置，请刷新后重试。');
        return $this->secure(['user_id' => $target->id, 'reset_count' => $target->reset_count]);
    }

    public function options(): JsonResponse
    {
        return $this->secure([
            'plans' => Plan::query()->whereNull('archived_at')->orderBy('id')->get(['id', 'name']),
            'nodes' => Server::query()->orderBy('id')->get(['id', 'name', 'type']),
            'protocols' => AccountPolicy::PROTOCOLS,
        ]);
    }

    public function nodes(): JsonResponse
    {
        $nodes = VasmaXNodeCredential::query()->get(['server_id', 'key_id', 'last_seen_at', 'revoked_at', 'capabilities', 'signed_traffic_at'])->keyBy('server_id');
        $applied = DB::table('v2_vasmax_node_apply_state')->get()->keyBy('server_id');
        $items = Server::query()->orderBy('id')->get(['id', 'name', 'type', 'show'])->map(function (Server $server) use ($nodes, $applied): array {
            $heartbeat = $nodes->get($server->id);
            $receipt = $applied->get($server->id);
            $available = $heartbeat !== null && $heartbeat->revoked_at === null;
            $now = time();
            $fresh = $available && $heartbeat->last_seen_at >= $now - 180 && $heartbeat->last_seen_at <= $now;
            return $server->only(['id', 'name', 'type', 'show']) + [
                'last_seen_at' => $heartbeat?->last_seen_at,
                'key_id' => $available ? $heartbeat->key_id : null,
                'healthy' => $fresh,
                'health' => !$available ? 'unmanaged' : ($fresh ? 'recent_heartbeat' : 'stale'),
                'capabilities' => $available ? $heartbeat->capabilities : [],
                'signed_traffic_at' => $heartbeat?->signed_traffic_at,
                'offered_at' => $receipt?->offered_at,
                'applied_at' => $receipt?->applied_at,
                'config_version' => $receipt?->applied_version,
                'sync_status' => !$available ? 'unmanaged' : (!$fresh ? 'offline' : match (true) {
                    !$receipt => 'awaiting_node',
                    $receipt->status === 'failed' => 'failed',
                    $receipt->status === 'applied' && $receipt->offered_version
                        && $receipt->offered_version === $receipt->applied_version => 'last_snapshot_applied',
                    default => 'awaiting_node',
                }),
                'error_code' => $receipt?->error_code,
            ];
        });
        return $this->secure(['items' => $items, 'online_connections' => null]);
    }

    private function accountOperations(User $user): array
    {
        $receipts = DB::table('v2_vasmax_node_account_apply')->where('user_id', $user->id)->get()->keyBy('server_id');
        $servers = Server::query()->where(function ($query) use ($user, $receipts): void {
            $query->whereIn('id', $receipts->keys()->all());
            if ($user->group_id !== null) {
                $query->orWhere(fn ($nodes) => $nodes->inGroup((int) $user->group_id));
            }
        })->get(['id', 'name', 'type', 'group_ids', 'protocol_settings', 'vasmax_drained_at']);
        $nodes = VasmaXNodeCredential::query()->whereIn('server_id', $servers->pluck('id'))
            ->get(['server_id', 'last_seen_at', 'revoked_at', 'flow_journal_from', 'capabilities'])->keyBy('server_id');
        $now = time();
        $leased = FlowPolicy::subscriptionCores($user, $now);
        $eligible = app(SubscriptionCatalog::class)->status($user) === 'active';
        $credentialHash = hash('sha256', $user->uuid);
        return $servers->map(function (Server $server) use ($user, $receipts, $nodes, $eligible, $credentialHash, $now, $leased): array {
            $node = $nodes->get($server->id);
            $strict = FlowPolicy::requiresManagedFlow($user);
            $managed = $node?->flow_journal_from !== null;
            $desired = $eligible && $node?->revoked_at === null && (!$strict || ($managed && FlowPolicy::supportsBoundLease($node)))
                && $server->vasmax_drained_at === null && in_array((int) $user->group_id, array_map('intval', $server->group_ids ?? []), true)
                && AccountPolicy::permits($user, $server);
            $receipt = $receipts->get($server->id);
            $matches = $receipt && (bool) $receipt->desired_enabled === $desired
                && (!$desired || $receipt->credential_hash === $credentialHash);
            $status = match (true) {
                !$node || $node->revoked_at !== null => 'unmanaged',
                $matches && $receipt->status === 'failed' => 'failed',
                $node->last_seen_at < $now - 180 || $node->last_seen_at > $now => 'offline',
                !$matches => 'awaiting_node',
                $desired && $managed && (!$leased->has($server->id) || $leased->get($server->id) !== FlowPolicy::requiredCore($server)) => 'pending',
                default => $receipt->status,
            };
            return [
                'server_id' => $server->id, 'name' => $server->name, 'desired_enabled' => $desired,
                'status' => $status, 'operation_id' => $matches ? $receipt->operation_id : null,
                'applied_at' => $status === 'applied' ? $receipt->applied_at : null,
            ];
        })->all();
    }

    public function operations(Request $request): JsonResponse
    {
        $data = $request->validate([
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'q' => ['nullable', 'string', 'max:100'],
            'method' => ['nullable', Rule::in(['POST', 'PUT', 'PATCH', 'DELETE'])],
            'direction' => ['nullable', Rule::in(['asc', 'desc'])],
        ]);
        $query = AdminAuditLog::query()->orderBy('id', $data['direction'] ?? 'desc');
        if (isset($data['q'])) {
            $term = '%' . strtr($data['q'], ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $query->whereRaw("action LIKE ? ESCAPE '!'", [$term]);
        }
        if (isset($data['method'])) {
            $query->where('method', $data['method']);
        }
        $page = $query->paginate($data['per_page'] ?? 30,
            ['id', 'admin_id', 'action', 'method', 'created_at']);
        return $this->secure($this->page($page));
    }

    public function devices(Request $request): JsonResponse
    {
        $data = $request->validate([
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'user_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $query = VasmaXDevice::query()->leftJoin('v2_user', 'v2_user.id', '=', 'v2_vasmax_devices.user_id')
            ->whereNull('v2_vasmax_devices.deleted_at')
            ->select([
                'v2_vasmax_devices.id', 'v2_vasmax_devices.user_id', 'v2_vasmax_devices.name',
                'v2_vasmax_devices.type', 'v2_vasmax_devices.revoked_at', 'v2_vasmax_devices.created_at',
                'v2_user.username',
            ]);
        if (isset($data['user_id'])) {
            $query->where('v2_vasmax_devices.user_id', $data['user_id']);
        }
        return $this->secure($this->page($query->orderByDesc('v2_vasmax_devices.created_at')
            ->orderBy('v2_vasmax_devices.id')->paginate(30)));
    }

    public function security(Request $request): JsonResponse
    {
        $data = $request->validate([
            'page' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'user_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $query = DB::table('v2_account_security_event')->whereIn('action', [
            'login', 'password_changed', 'password_reset_by_admin', 'password_reset_via_email',
            'account_created', 'account_registered_by_invitation', 'account_banned_and_revoked', 'account_policy_updated',
            'account_suspended', 'account_banned', 'account_closed', 'account_active', 'administrator_role_changed',
        ]);
        if (isset($data['user_id'])) {
            $query->where('user_id', $data['user_id']);
        }
        return $this->secure($this->page($query->orderByDesc('id')->paginate(30,
            ['id', 'user_id', 'actor_id', 'action', 'created_at'])));
    }

    public function settings(): JsonResponse
    {
        return $this->secure([
            'audit_retention_days' => (int) (VasmaXAccessEvent::retentionSeconds() / 86400),
            'aggregate_retention_days' => max(60, min(3650, (int) admin_setting('vasmax_aggregate_retention_days', 365))),
        ]);
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'audit_retention_days' => ['required', 'integer', 'min:1', 'max:365'],
            'aggregate_retention_days' => ['sometimes', 'integer', 'min:60', 'max:3650'],
        ]);
        $settings = ['vasmax_audit_retention_days' => (int) $data['audit_retention_days']];
        if (isset($data['aggregate_retention_days'])) {
            $settings['vasmax_aggregate_retention_days'] = (int) $data['aggregate_retention_days'];
        }
        DB::transaction(function () use ($request, $settings): void {
            WebCredentials::lockSessionUser($request->user());
            admin_setting($settings);
        }, 3);
        return $this->settings();
    }

    private function page(LengthAwarePaginator $page): array
    {
        return ['items' => $page->items(), 'total' => $page->total(), 'page' => $page->currentPage(), 'per_page' => $page->perPage()];
    }

    private function secure(array $data): JsonResponse
    {
        return $this->success($data)->header('Cache-Control', 'no-store');
    }
}
