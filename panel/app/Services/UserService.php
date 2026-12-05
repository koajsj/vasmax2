<?php

namespace App\Services;

use App\Jobs\StatServerJob;
use App\Jobs\StatUserJob;
use App\Jobs\TrafficFetchJob;
use App\Models\Plan;
use App\Models\Server;
use Illuminate\Support\Facades\DB;
use App\Models\User;
use App\Services\Plugin\HookManager;
use App\Services\VasmaX\LegacyTrafficLedger;
use App\Services\TrafficResetService;
use App\Models\TrafficResetLog;
use App\Utils\Helper;
use Illuminate\Support\Facades\Hash;

class UserService
{
    /**
     * Get the remaining days until the next traffic reset for a user.
     * This method reuses the TrafficResetService logic for consistency.
     */
    public function getResetDay(User $user): ?int
    {
        $nextResetAt = $user->next_reset_at ?? app(TrafficResetService::class)->calculateNextResetTime($user)?->timestamp;
        if ($nextResetAt === null) {
            return null;
        }
        return (int) ceil(max(0, $nextResetAt - time()) / 86400);
    }

    public function isAvailable(User $user)
    {
        return !$user->proxyAccessBlocked() && $user->getRemainingTraffic() > 0;
    }

    public function getAvailableUsers()
    {
        return User::whereRaw('u + d < transfer_enable')
            ->where(function ($query) {
                $query->where('expired_at', '>', time())
                    ->orWhere('expired_at', NULL);
            })
            ->where('banned', 0)
            ->whereNull('suspended_at')
            ->whereNull('closed_at')
            ->get();
    }

    public function getUnAvailbaleUsers()
    {
        return User::where(function ($query) {
            $query->where('expired_at', '<', time())
                ->orWhere('expired_at', 0);
        })
            ->where(function ($query) {
                $query->where('plan_id', NULL)
                    ->orWhere('transfer_enable', 0);
            })
            ->get();
    }

    public function getUsersByIds($ids)
    {
        return User::whereIn('id', $ids)->get();
    }

    public function getAllUsers()
    {
        return User::all();
    }

    public function trafficFetchRows(Server $server, string $protocol, mixed $rows): int
    {
        abort_unless(is_array($rows) && array_is_list($rows) && count($rows) <= 20000, 422, 'Invalid traffic rows');
        $data = [];
        foreach ($rows as $row) {
            abort_unless(is_array($row), 422, 'Invalid traffic row');
            $id = self::trafficInteger($row['user_id'] ?? null, 1, 4294967295);
            abort_if(isset($data[$id]), 422, 'Duplicate traffic account');
            $data[$id] = [$row['u'] ?? null, $row['d'] ?? null];
        }
        return $this->trafficFetch($server, $protocol, $data);
    }

    private static function trafficInteger(mixed $value, int $minimum, int $maximum): int
    {
        $number = is_int($value) || (is_string($value) && ctype_digit($value))
            ? filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => $minimum, 'max_range' => $maximum]])
            : false;
        abort_if($number === false, 422, 'Invalid traffic integer');
        return $number;
    }

    public function trafficFetch(Server $server, string $protocol, array $data): int
    {
        abort_if(config('vasmax.require_flow_core'), 409, 'The flow journal is required');
        abort_if(count($data) > 20000, 422, 'Too many traffic accounts');
        foreach ($data as $id => $bytes) {
            self::trafficInteger($id, 1, 4294967295);
            abort_unless(is_array($bytes) && array_is_list($bytes) && count($bytes) === 2, 422, 'Invalid traffic counters');
            $data[$id] = [
                self::trafficInteger($bytes[0], 0, 9000000000000),
                self::trafficInteger($bytes[1], 0, 9000000000000),
            ];
        }
        if ($data === []) {
            return 0;
        }
        return DB::transaction(function () use ($server, $protocol, $data): int {
            $ledger = app(LegacyTrafficLedger::class);
            [$server, $credential] = $ledger->lockTrafficNode($server);
            $ledger->requireUnversionedMode($server, $credential);
            // Older clients still have no stable batch identifier. Keep their
            // existing queues isolated from the versioned endpoint.
            $allowed = $ledger->authorizedUsers($server, array_keys($data));
            $data = array_intersect_key($data, $allowed->all());
            if ($data === []) {
                return 0;
            }
            $count = count($data);
            $server->rate = $server->getCurrentRate();
            abort_if(!is_finite($server->rate) || $server->rate < 0, 409, 'Invalid node traffic multiplier');
            $details = $server->toArray();
            [$details, $protocol, $data] = HookManager::filter('traffic.process.before', [$details, $protocol, $data]);
            [$details, $protocol, $data] = HookManager::filter('traffic.before_process', [$details, $protocol, $data]);
            $timestamp = strtotime(date('Y-m-d'));
            collect($data)->chunk(1000)->each(function ($chunk) use ($timestamp, $details, $protocol) {
                TrafficFetchJob::dispatch($details, $chunk->toArray(), $protocol, $timestamp)->afterCommit();
                StatUserJob::dispatch($details, $chunk->toArray(), $protocol, 'd')->afterCommit();
                StatServerJob::dispatch($details, $chunk->toArray(), $protocol, 'd')->afterCommit();
            });
            return $count;
        }, 3);
    }

    /**
     * 获取用户流量信息（增加重置检查）
     */
    public function getUserTrafficInfo(User $user): array
    {
        // 检查是否需要重置流量
        app(TrafficResetService::class)->checkAndReset($user, TrafficResetLog::SOURCE_USER_ACCESS);

        // 重新获取用户数据（可能已被重置）
        $user->refresh();

        return [
            'upload' => $user->u ?? 0,
            'download' => $user->d ?? 0,
            'total_used' => $user->getTotalUsedTraffic(),
            'total_available' => $user->transfer_enable ?? 0,
            'remaining' => $user->getRemainingTraffic(),
            'usage_percentage' => $user->getTrafficUsagePercentage(),
            'next_reset_at' => $user->next_reset_at,
            'last_reset_at' => $user->last_reset_at,
            'reset_count' => $user->reset_count,
        ];
    }

    /**
     * 创建用户
     */
    public function createUser(array $data): User
    {
        $user = new User();

        // 基本信息
        $user->email = $data['email'] ?? null;
        $user->password = Hash::driver('argon2id')->make($data['password']);
        $user->uuid = Helper::guid(true);
        $user->token = bin2hex(random_bytes(16));

        // 默认设置
        $user->remind_expire = $user->email && admin_setting('default_remind_expire', 1);
        $user->remind_traffic = $user->email && admin_setting('default_remind_traffic', 1);
        $user->expired_at = null;

        // 可选字段
        $this->setOptionalFields($user, $data);

        // 处理计划
        if (isset($data['plan_id'])) {
            $this->setPlanForUser($user, $data['plan_id'], $data);
        }

        return $user;
    }

    /**
     * 设置可选字段
     */
    private function setOptionalFields(User $user, array $data): void
    {
        $optionalFields = [
            'telegram_id',
            'group_id',
            'speed_limit',
            'expired_at',
            'transfer_enable'
        ];

        foreach ($optionalFields as $field) {
            if (array_key_exists($field, $data)) {
                $user->{$field} = $data[$field];
            }
        }
    }

    /**
     * 为用户设置计划
     */
    private function setPlanForUser(User $user, int $planId, array $data): void
    {
        $plan = Plan::whereNull('archived_at')->lockForUpdate()->findOrFail($planId);
        $user->plan_id = $plan->id;
        $user->fill($plan->accountLimits());
        $user->expired_at = array_key_exists('expired_at', $data)
            ? $data['expired_at']
            : ($plan->validity_days === null ? null : time() + $plan->validity_days * 86400);
    }
}
