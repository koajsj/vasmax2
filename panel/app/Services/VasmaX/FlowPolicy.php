<?php

namespace App\Services\VasmaX;

use App\Models\Server;
use App\Models\User;
use App\Models\VasmaXDevice;
use App\Models\VasmaXNodeCredential;
use App\Services\ServerService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class FlowPolicy
{
    private const STATE = 'v2_vasmax_flow_state';
    private const LEASES = 'v2_vasmax_flow_leases';
    private const GRANTS = 'v2_vasmax_flow_grants';
    private const TTL = 25;
    private const CLOCK_MARGIN = 4;
    private const MAX_GRANT = 268435456;
    private const REFILL_REMAINDER = 65536;
    private const RATE_SCALE = 100000;
    private const AXES = ['upload_mbps', 'download_mbps', 'total_mbps', 'connection_limit'];

    // Only the signed flow-state request made after local core inspection can set this capability.
    public const BOUND_LEASE = 'flow.bound_lease_v1';

    public static function supportsBoundLease(?VasmaXNodeCredential $node): bool
    {
        return in_array(self::BOUND_LEASE, $node?->capabilities ?? [], true);
    }

    public function offer(VasmaXNodeCredential $node, string $core, string $journalId, int $now, bool $bound): array
    {
        $serverId = (int) $node->server_id;
        $server = Server::query()->lockForUpdate()->findOrFail($serverId);
        abort_unless(self::requiredCore($server) === $core, 422, 'Core does not support this node protocol');
        TrafficCutover::requireReady($node, $server, $now);

        $scope = ['server_id' => $serverId, 'core' => $core];
        $previous = DB::table(self::STATE)->where($scope)->lockForUpdate()->first();
        abort_if($previous && $previous->offered_at > $now, 409, 'Flow policy clock moved backwards');
        // A delayed request from the old daemon must not lower the negotiated
        // enforcement level. Only an explicit key rotation resets negotiation.
        $negotiated = self::supportsBoundLease($node);
        abort_if($negotiated && !$bound, 409, 'Bound lease required for this node key');
        $changed = $bound && !$negotiated;
        if ($changed) {
            $node->capabilities = [...($node->capabilities ?? []), self::BOUND_LEASE];
            $node->saveOrFail();
        }
        // A receipt from before a lease upgrade cannot confirm this execution mode.
        $sameIdentity = !$changed && $previous && $previous->journal_id === $journalId && $previous->key_id === $node->key_id;
        if (!$sameIdentity) {
            NodeDesiredState::requireReconciliation($serverId);
        }
        $version = max($now * 1000, (int) ($previous?->offered_version ?? 0) + 1);
        $dayStart = intdiv($now, 86400) * 86400;
        $periodEnd = $dayStart + 86400 - self::CLOCK_MARGIN;
        $expiresAt = min($now + self::TTL, $periodEnd);
        $accounts = [];
        if ($now >= $dayStart + self::CLOCK_MARGIN && $expiresAt > $now) {
            $accounts = $this->allocate($server, $scope + ['journal_id' => $journalId], $version, $now, $expiresAt, $bound);
        } else {
            $expiresAt = $now + self::TTL;
        }

        DB::table(self::STATE)->updateOrInsert($scope, [
            'key_id' => $node->key_id,
            'journal_id' => $journalId,
            'offered_version' => $version,
            'offered_at' => $now,
            'expires_at' => $expiresAt,
            'applied_version' => $sameIdentity ? $previous->applied_version : null,
            'applied_at' => $sameIdentity ? $previous->applied_at : null,
            'applied_expires_at' => $sameIdentity ? $previous->applied_expires_at : null,
            'failed_version' => $sameIdentity ? $previous->failed_version : null,
            'pending_closures' => $sameIdentity ? $previous->pending_closures : null,
        ]);

        return ['node_id' => $serverId, 'core' => $core, 'journal_id' => $journalId,
            'issued_at' => $now, 'version' => $version, 'expires_at' => $expiresAt, 'accounts' => $accounts];
    }

    public function acknowledge(VasmaXNodeCredential $node, array $receipt, int $now): array
    {
        $scope = ['server_id' => $node->server_id, 'core' => $receipt['core']];
        $state = DB::table(self::STATE)->where($scope)->lockForUpdate()->first();
        abort_unless($state && $state->key_id === $node->key_id && $state->journal_id === $receipt['journal_id']
            && (int) $state->offered_version === $receipt['version'] && $state->offered_at <= $now && $state->expires_at > $now,
            409, 'Flow state was superseded or expired');

        if ($receipt['status'] === 'applied') {
            abort_if(self::supportsBoundLease($node) && !isset($receipt['pending_closures']), 422, 'Missing closure count');
            if ((int) $state->applied_version !== $receipt['version'] || $state->applied_expires_at === null) {
                DB::table(self::LEASES)->where($scope + [
                    'journal_id' => $receipt['journal_id'], 'version' => $receipt['version'],
                ])->update([
                    'applied_version' => $receipt['version'], 'applied_expires_at' => DB::raw('expires_at'),
                ]);
                DB::table(self::STATE)->where($scope)->update([
                    'applied_version' => $receipt['version'], 'applied_at' => $now,
                    'applied_expires_at' => $state->expires_at, 'failed_version' => null,
                    'pending_closures' => $receipt['pending_closures'] ?? null,
                ]);
            }
        } elseif ((int) $state->applied_version !== $receipt['version']) {
            DB::table(self::STATE)->where($scope)->update(['failed_version' => $receipt['version']]);
        }

        return ['version' => $receipt['version'], 'status' => $receipt['status']];
    }

    public static function enforcementMode(?VasmaXNodeCredential $credential, ?object $state): string
    {
        return $credential && $credential->revoked_at === null && $credential->flow_journal_from !== null
            && self::supportsBoundLease($credential)
            && $state && $state->key_id === $credential->key_id && $state->applied_version !== null
            && $state->pending_closures !== null ? 'STRICT_MANAGED' : 'LEGACY_COMPAT';
    }

    public function accountSummary(User $user, int $now): array
    {
        $history = DB::table(self::LEASES)->where('user_id', $user->id)->where('subject', '')->get()->groupBy('server_id');
        $servers = Server::query()->orderBy('id')->get()
            ->filter(fn (Server $server): bool => $history->has($server->id)
                || ($user->group_id !== null
                    && in_array((int) $user->group_id, array_map('intval', $server->group_ids ?? []), true)
                    && AccountPolicy::permits($user, $server)));
        $serverIds = $servers->pluck('id')->all();
        $states = DB::table(self::STATE)->whereIntegerInRaw('server_id', $serverIds)->get()->groupBy('server_id');
        $credentials = VasmaXNodeCredential::query()->whereIntegerInRaw('server_id', $serverIds)->whereNull('revoked_at')
            ->get(['server_id', 'key_id', 'revoked_at', 'flow_journal_from', 'last_seen_at', 'capabilities'])->keyBy('server_id');
        $grants = DB::table(self::GRANTS)->whereIn('id', $history->flatten(1)->pluck('grant_id')->filter()->unique()->all())
            ->get()->keyBy('id');

        $nodes = $servers->map(function (Server $server) use ($now, $history, $states, $credentials, $grants): array {
            $core = self::requiredCore($server);
            $state = $states->get($server->id, collect())->firstWhere('core', $core);
            $lease = $history->get($server->id, collect())
                ->first(fn (object $row): bool => $row->core === $core && $row->journal_id === $state?->journal_id);
            $grant = $lease ? $grants->get($lease->grant_id) : null;
            $matches = $lease && (int) $lease->version === (int) $state?->offered_version;
            $credential = $credentials->get($server->id);
            $current = $state && $state->key_id === $credential?->key_id;
            $mode = self::enforcementMode($credential, $state);
            $managed = $mode === 'STRICT_MANAGED';
            $online = $credential && $credential->last_seen_at >= $now - 180 && $credential->last_seen_at <= $now;
            $applied = $current && (int) $state->applied_version === (int) $state->offered_version;
            $status = match (true) {
                !$current || !$online => 'unavailable',
                $state->expires_at <= $now || ($matches && $lease->expires_at <= $now) => 'expired',
                (int) $state->failed_version === (int) $state->offered_version => 'failed',
                !$applied || !$managed || $state->applied_expires_at === null || $state->applied_at > $now => 'pending',
                (int) $state->pending_closures > 0 => 'closing',
                !$matches => 'blocked',
                default => 'applied',
            };

            return [
                'server_id' => (int) $server->id,
                'name' => $server->name,
                'mode' => $mode,
                'online' => $credential ? $online : null,
                'lease_status' => match (true) {
                    !$managed || !$lease || $lease->applied_expires_at === null => 'unknown',
                    $lease->applied_expires_at <= $now => 'expired',
                    $status !== 'applied' || (int) $lease->applied_version !== (int) $state->applied_version => 'unknown',
                    $lease->applied_expires_at <= $now + 5 => 'expiring',
                    default => 'valid',
                },
                'lease_expires_at' => $managed ? $lease?->applied_expires_at : null,
                'core' => $core,
                'status' => $status,
                'offered_version' => $current ? (int) $state->offered_version : null,
                'applied_version' => $current && $state->applied_version !== null ? (int) $state->applied_version : null,
                'expires_at' => $current ? (int) ($matches ? $lease->expires_at : $state->expires_at) : null,
                'grant_bytes' => $matches && $grant ? (int) $grant->grant_bytes : null,
                'applied_at' => $applied ? (int) $state->applied_at : null,
                'pending_closures' => $applied && $state->pending_closures !== null ? (int) $state->pending_closures : null,
                'error' => $status === 'failed' ? 'FLOW_APPLY_FAILED' : null,
            ] + ($matches ? $this->wireRates(array_intersect_key((array) $lease, array_flip(self::AXES)))
                : array_fill_keys(self::AXES, null));
        })->values();
        $statuses = $nodes->pluck('status');
        $status = match (true) {
            $statuses->isNotEmpty() && $statuses->every(fn (string $status): bool => $status === 'applied') => 'applied',
            $statuses->contains('applied') => 'partial',
            $statuses->contains('pending') || $statuses->contains('closing') => 'pending',
            $statuses->isNotEmpty() && $statuses->every(fn (string $status): bool => $status === 'blocked') => 'blocked',
            default => 'unavailable',
        };

        return ['user_id' => (int) $user->id, 'status' => $status, 'observed_at' => $now, 'nodes' => $nodes->all()];
    }

    public static function subscriptionCores(User $user, int $now, ?string $deviceId = null): Collection
    {
        $subjects = $deviceId === null ? [''] : ['', $deviceId];
        return self::subjectReceipts($user, $now, $subjects)
            ->groupBy('state.server_id', 'state.core')->havingRaw('COUNT(DISTINCT lease.subject) = ?', [count($subjects)])
            ->pluck('state.core', 'state.server_id');
    }

    public static function subjectReceipts(User $user, int $now, array $subjects)
    {
        return self::currentReceipts($now)
            ->when(self::requiresManagedFlow($user), fn ($query) => $query->whereJsonContains('credential.capabilities', self::BOUND_LEASE))
            ->join(self::LEASES . ' as lease', function ($join): void {
                $join->on('lease.server_id', '=', 'state.server_id')->on('lease.core', '=', 'state.core')
                    ->on('lease.journal_id', '=', 'state.journal_id')->on('lease.applied_version', '=', 'state.applied_version');
            })
            ->where('lease.user_id', $user->id)->whereIn('lease.subject', $subjects)->where('lease.applied_expires_at', '>', $now);
    }

    public static function hasCurrentReceipt(Server $server, int $now, bool $requireBound = true): bool
    {
        $core = self::requiredCore($server);
        return $core !== null && self::currentReceipts($now)
            ->when($requireBound, fn ($query) => $query->whereJsonContains('credential.capabilities', self::BOUND_LEASE))
            ->where('state.server_id', $server->id)->where('state.core', $core)->exists();
    }

    private static function currentReceipts(int $now)
    {
        return DB::table(self::STATE . ' as state')
            ->join('v2_vasmax_node_credentials as credential', function ($join): void {
                $join->on('credential.server_id', '=', 'state.server_id')->on('credential.key_id', '=', 'state.key_id');
            })
            ->whereNull('credential.revoked_at')->whereNotNull('credential.flow_journal_from')
            ->whereNotNull('state.applied_version')->where('state.pending_closures', 0)
            ->where('state.offered_at', '<=', $now)->whereBetween('state.applied_at', [$now - self::TTL + 1, $now])
            ->where('state.applied_expires_at', '>', $now);
    }

    private function allocate(Server $server, array $identity, int $version, int $now, int $expiresAt, bool $bound): array
    {
        $candidates = ServerService::getAvailableUsers($server, signedFlow: true)->pluck('id')->unique();
        abort_if($candidates->count() > 20000, 503, 'Too many flow policies for this core');
        if ($candidates->isEmpty()) {
            return [];
        }

        // Ledger ingestion, account resets and device changes use this same user row lock.
        $users = User::query()->with('plan:id,archived_at,allowed_protocols,allowed_node_ids,speed_limit,upload_mbps,download_mbps')->whereIntegerInRaw('id', $candidates->all())->orderBy('id')->lockForUpdate()->get()
            ->filter(fn (User $user): bool => ($bound || !self::requiresManagedFlow($user))
                && $this->eligible($user, $server, $now))->values();
        if ($users->isEmpty()) {
            return [];
        }
        $ids = $users->pluck('id')->all();
        $day = gmdate('Y-m-d', $now);
        $month = gmdate('Y-m', $now);
        $periods = DB::table(PeriodUsage::TABLE)->whereIntegerInRaw('user_id', $ids)
            ->whereIn('period', [$day, $month])->lockForUpdate()->get()->groupBy('user_id');
        $grants = DB::table(self::GRANTS)->whereIntegerInRaw('user_id', $ids)
            ->where(function ($query): void {
                $query->whereColumn('observed_bytes', '>', 'confirmed_bytes')
                    ->orWhere(fn ($rows) => $rows->whereNull('sealed_at')->whereColumn('confirmed_bytes', '<', 'grant_bytes'));
            })
            ->orderByDesc('issued_version')->lockForUpdate()->get()->groupBy('user_id');
        $leases = DB::table(self::LEASES)->whereIntegerInRaw('user_id', $ids)
            ->where('reserved_until', '>', $now - self::CLOCK_MARGIN)->lockForUpdate()->get()->groupBy('user_id');
        $devices = AccountPolicy::supportsDevice(AccountPolicy::protocol($server))
            ? VasmaXDevice::query()->whereIntegerInRaw('user_id', $ids)->whereNull('deleted_at')->whereNull('revoked_at')
                ->whereNotNull('credential_uuid')->orderBy('id')->lockForUpdate()->get()->groupBy('user_id')
            : collect();
        abort_if($devices->sum(fn (Collection $group): int => $group->count()) > 80000, 503, 'Too many device flow policies');

        $nodeIds = VasmaXNodeCredential::query()->whereNull('revoked_at')->pluck('server_id');
        $nodes = Server::query()->whereIntegerInRaw('id', $nodeIds->all())->get()
            ->filter(fn (Server $candidate): bool => self::requiredCore($candidate) !== null);
        $accounts = [];
        $offers = [];
        $authorizedUsers = [];
        $authorizedDevices = [];
        foreach ($users as $user) {
            $userId = (int) $user->id;
            if (!$user->uuid) {
                continue;
            }
            $accountExpiry = $user->expired_at === null
                ? $expiresAt : min($expiresAt, (int) $user->expired_at - self::CLOCK_MARGIN);
            $slotCount = max(1, $nodes->filter(fn (Server $candidate): bool => $this->eligible($user, $candidate, $now))->count());
            $userLeases = $leases->get($userId, collect())->groupBy('subject');
            $userRates = $userLeases->get('', collect());
            $rates = $this->allocateRates($userRates, $identity, AccountPolicy::rateLimits($user) + [
                'connection_limit' => (int) $user->connection_limit,
            ], $slotCount);
            if ($rates === null) {
                continue;
            }
            $grant = $this->allocateGrant($user, $grants->get($userId, collect()), $periods->get($userId, collect()),
                $identity, $slotCount, $day, $month, $version, $now, $accountExpiry);
            if ($grant === null) {
                continue;
            }

            $offer = $identity + ['user_id' => $userId, 'version' => $version, 'expires_at' => $accountExpiry];
            $offers[] = $offer + ['subject' => '', 'grant_id' => $grant['id'],
                'reserved_until' => $this->reservationExpiry($userRates, $identity, $accountExpiry)] + $rates;
            $authorizedUsers[] = [
                'server_id' => $identity['server_id'], 'user_id' => $userId,
                'first_offered_at' => $now, 'last_offered_at' => $now,
            ];
            $account = $this->wireRates($rates) + [
                'user_id' => $userId,
                'credential_tag' => self::credentialTag($user->uuid),
                'credential_version' => hash('sha256', $user->uuid),
                'grant_id' => $grant['id'],
                'grant_bytes' => $grant['bytes'],
                'devices' => [],
            ];
            if ($accountExpiry < $expiresAt) {
                $account['expires_at'] = $accountExpiry;
            }
            foreach ($devices->get($userId, collect()) as $device) {
                $deviceLeases = $userLeases->get($device->id, collect());
                $deviceRates = $this->allocateRates($deviceLeases, $identity, [
                    'upload_mbps' => (int) $device->upload_mbps,
                    'download_mbps' => (int) $device->download_mbps,
                    'total_mbps' => (int) $device->total_mbps,
                    'connection_limit' => 0,
                ], $slotCount);
                if ($deviceRates === null) {
                    continue;
                }
                $offers[] = $offer + ['subject' => $device->id, 'grant_id' => null,
                    'reserved_until' => $this->reservationExpiry($deviceLeases, $identity, $accountExpiry)] + $deviceRates;
                $wire = $this->wireRates($deviceRates);
                unset($wire['connection_limit']);
                $account['devices'][] = $wire + [
                    'device_id' => $device->id,
                    'credential_tag' => self::credentialTag($device->credential_uuid),
                    'credential_version' => (int) $device->credential_version,
                ];
                $authorizedDevices[] = [
                    'server_id' => $identity['server_id'], 'device_id' => $device->id,
                    'operation_id' => bin2hex(random_bytes(32)), 'desired_version' => hash('sha256', 'flow:' . $version),
                    'desired_enabled' => true, 'credential_version' => $device->credential_version,
                    'status' => 'pending', 'offered_at' => $now,
                ];
            }
            $accounts[] = $account;
        }
        foreach (array_chunk($offers, 500) as $chunk) {
            DB::table(self::LEASES)->upsert($chunk, ['user_id', 'subject', 'server_id', 'core', 'journal_id'], [
                'version', 'expires_at', 'reserved_until', 'grant_id', ...self::AXES,
            ]);
        }
        foreach (array_chunk($authorizedUsers, 500) as $chunk) {
            DB::table('v2_vasmax_node_authorized_users')->upsert($chunk, ['server_id', 'user_id'], ['last_offered_at']);
        }
        // A flow-only offer is historical attribution, not a credential
        // configuration receipt. Leave any existing desired-state row intact.
        foreach (array_chunk($authorizedDevices, 500) as $chunk) {
            DB::table('v2_vasmax_node_device_apply')->insertOrIgnore($chunk);
        }

        return $accounts;
    }

    private function allocateRates(Collection $leases, array $identity, array $limits, int $slots): ?array
    {
        $own = $leases->first(fn (object $row): bool => $this->boundTo($row, $identity));
        $others = $leases->reject(fn (object $row): bool => $this->boundTo($row, $identity));
        $shares = [];
        foreach ($limits as $axis => $limit) {
            if ($limit <= 0) {
                $shares[$axis] = 0;
                continue;
            }
            $scale = $axis === 'connection_limit' ? 1 : self::RATE_SCALE;
            $capacity = $limit * $scale;
            $target = $scale === 1 ? intdiv($capacity + $slots - 1, $slots) : intdiv($capacity, $slots);
            foreach ($others as $other) {
                if ((int) $other->{$axis} === 0) {
                    return null;
                }
                $capacity -= (int) $other->{$axis};
            }
            $share = min($target, $capacity);
            // An old response can remain in force until expiry. Shrinking an
            // active reservation here could allow a different core to claim it.
            if ($share <= 0 || ($own && ((int) $own->{$axis} === 0 || (int) $own->{$axis} > $share))) {
                return null;
            }
            $shares[$axis] = $share;
        }

        return $shares;
    }

    private function reservationExpiry(Collection $leases, array $identity, int $expiresAt): int
    {
        $previous = $leases->first(fn (object $row): bool => $this->boundTo($row, $identity));
        return max((int) ($previous?->reserved_until ?? 0), $expiresAt);
    }

    private function allocateGrant(
        User $user,
        Collection $grants,
        Collection $usage,
        array $identity,
        int $slots,
        string $day,
        string $month,
        int $version,
        int $now,
        int $expiresAt,
    ): ?array {
        $current = $grants->first(fn (object $row): bool => $row->day === $day && $row->month === $month
            && $row->sealed_at === null && (int) $row->observed_bytes < (int) $row->grant_bytes && $this->boundTo($row, $identity));
        $outstandingTotal = 0;
        $outstandingDay = 0;
        $outstandingMonth = 0;
        foreach ($grants as $row) {
            $reserved = (int) ($row->sealed_at === null ? $row->grant_bytes : $row->observed_bytes);
            $pending = $reserved - (int) $row->confirmed_bytes;
            $outstandingTotal = $this->addBytes($outstandingTotal, $pending);
            if ($row->day === $day) {
                $outstandingDay = $this->addBytes($outstandingDay, $pending);
            }
            if ($row->month === $month) {
                $outstandingMonth = $this->addBytes($outstandingMonth, $pending);
            }
        }

        $remaining = (int) $user->transfer_enable - $this->addBytes((int) $user->u, (int) $user->d) - $outstandingTotal;
        foreach (['daily' => [$day, $outstandingDay], 'monthly' => [$month, $outstandingMonth]] as $key => [$period, $outstanding]) {
            $limit = $user->{$key . '_quota_bytes'};
            if ($limit !== null) {
                $summary = $usage->firstWhere('period', $period);
                if (TrafficLedger::hasUnattributedUsage($summary)) {
                    return null;
                }
                $spent = $this->addBytes((int) ($summary?->upload_bytes ?? 0), (int) ($summary?->download_bytes ?? 0));
                $remaining = min($remaining, (int) $limit - $spent - $outstanding);
            }
        }
        if ($remaining < 0) {
            return null;
        }
        $bytes = min(self::MAX_GRANT, intdiv($remaining, $slots) + (int) ($remaining % $slots !== 0));
        $currentRemaining = $current ? (int) $current->grant_bytes - (int) $current->observed_bytes : 0;
        $needsRefill = $current && (int) $current->observed_bytes > 0 && $currentRemaining < self::REFILL_REMAINDER
            && $bytes > $currentRemaining;
        if ($current && !$needsRefill) {
            DB::table(self::GRANTS)->where('id', $current->id)->update(['valid_until' => max($current->valid_until, $expiresAt)]);
            return ['id' => $current->id, 'bytes' => (int) $current->grant_bytes];
        }

        if ($bytes === 0) {
            return null;
        }
        $id = bin2hex(random_bytes(16));
        DB::table(self::GRANTS)->insert($identity + [
            'id' => $id, 'user_id' => $user->id, 'day' => $day, 'month' => $month, 'grant_bytes' => $bytes,
            'issued_version' => $version, 'issued_at' => $now, 'valid_until' => $expiresAt,
        ]);

        return ['id' => $id, 'bytes' => $bytes];
    }

    public function creditGrant(int $serverId, string $core, string $journalId, int $userId, ?string $grantId,
        int $recordedAt, int $bytes, bool $uncertain): void
    {
        $grant = $this->lockedGrant($serverId, $core, $journalId, $userId, $grantId);
        abort_unless($grant && $grant->sealed_at === null && $bytes >= 0
            && $recordedAt >= (int) $grant->issued_at - self::CLOCK_MARGIN
            && $recordedAt <= (int) $grant->valid_until + self::CLOCK_MARGIN
            && gmdate('Y-m-d', $recordedAt) === $grant->day
            && $bytes <= (int) $grant->grant_bytes - (int) $grant->observed_bytes, 409, 'Flow event exceeds its grant');

        DB::table(self::GRANTS)->where('id', $grantId)->update([
            'observed_bytes' => (int) $grant->observed_bytes + $bytes,
            // Keep uncertain reservations deducted from every relevant quota.
            'confirmed_bytes' => (int) $grant->confirmed_bytes + ($uncertain ? 0 : $bytes),
        ]);
    }

    public function sealGrant(int $serverId, string $core, string $journalId, int $userId, string $grantId, int $recordedAt): void
    {
        $grant = $this->lockedGrant($serverId, $core, $journalId, $userId, $grantId);
        abort_unless($grant && $grant->sealed_at === null && gmdate('Y-m-d', $recordedAt) > $grant->day
            && $recordedAt >= (int) $grant->valid_until + self::CLOCK_MARGIN, 409, 'Flow grant cannot be sealed');

        DB::table(self::GRANTS)->where('id', $grantId)->update(['sealed_at' => $recordedAt]);
    }

    private function lockedGrant(int $serverId, string $core, string $journalId, int $userId, ?string $grantId): ?object
    {
        return DB::table(self::GRANTS)->where([
            'id' => $grantId, 'user_id' => $userId, 'server_id' => $serverId, 'core' => $core, 'journal_id' => $journalId,
        ])->lockForUpdate()->first();
    }

    private function wireRates(array $rates): array
    {
        foreach (['upload_mbps', 'download_mbps', 'total_mbps'] as $axis) {
            $rates[$axis] /= self::RATE_SCALE;
        }
        return $rates;
    }

    private function eligible(User $user, Server $server, int $now): bool
    {
        return $server->vasmax_drained_at === null && !$user->proxyAccessBlocked() && ($user->expired_at === null || (int) $user->expired_at > $now + self::CLOCK_MARGIN)
            && $user->group_id !== null && in_array((int) $user->group_id, array_map('intval', $server->group_ids ?? []), true)
            && AccountPolicy::permits($user, $server);
    }

    private function boundTo(object $row, array $identity): bool
    {
        return (int) $row->server_id === $identity['server_id'] && $row->core === $identity['core']
            && $row->journal_id === $identity['journal_id'];
    }

    private function addBytes(int $left, int $right): int
    {
        return $left > PHP_INT_MAX - $right ? PHP_INT_MAX : $left + $right;
    }

    public static function requiresManagedFlow(User $user): bool
    {
        return config('vasmax.require_flow_core') || $user->daily_quota_bytes !== null || $user->monthly_quota_bytes !== null;
    }

    public static function requiredCore(Server $server): ?string
    {
        return match (AccountPolicy::protocol($server)) {
            'vless', 'vmess', 'trojan' => 'xray',
            'hysteria2', 'tuic', 'anytls', 'socks', 'naive' => 'sing-box',
            default => null,
        };
    }

    private static function credentialTag(string $credential): string
    {
        return substr(hash('sha256', $credential), 0, 16);
    }
}
