<?php

namespace App\Services\VasmaX;

use App\Exceptions\ApiException;
use App\Models\User;
use App\Models\VasmaXDevice;
use App\Services\Auth\WebCredentials;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DeviceRegistry
{
    public function list(User $actor, ?int $targetId, int $page, int $perPage): Paginator
    {
        $account = $this->account($actor, $targetId);

        return $this->devices($account)->whereNull('deleted_at')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->simplePaginate($perPage, [
                'id', 'user_id', 'name', 'type', 'credential_version', 'created_at', 'revoked_at', 'deleted_at',
            ], 'page', $page);
    }

    public function register(User $actor, ?int $targetId, string $name, string $type, string $idempotencyKey): VasmaXDevice
    {
        $keyHash = hash('sha256', $idempotencyKey);
        $payloadHash = hash('sha256', json_encode([$name, $type], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($actor, $targetId, $name, $type, $keyHash, $payloadHash): VasmaXDevice {
            $account = $this->account($actor, $targetId, lock: true);
            $previous = $this->devices($account)->where('create_key_hash', $keyHash)->first();
            if ($previous) {
                if (!hash_equals($previous->create_payload_hash, $payloadHash)) {
                    throw new ApiException('此 Idempotency-Key 已被用于不同的设备登记内容', 409);
                }

                return $previous;
            }

            $this->assertEligible($account);
            $this->assertSlot($account);

            $device = new VasmaXDevice();
            $device->id = bin2hex(random_bytes(16));
            $device->user_id = $account->id;
            $device->name = $name;
            $device->type = $type;
            $device->credential_uuid = (string) Str::uuid();
            $device->credential_version = 1;
            $device->create_key_hash = $keyHash;
            $device->create_payload_hash = $payloadHash;
            $device->created_at = time();
            $device->saveOrFail();

            return $device;
        }, 3);
    }

    public function rename(User $actor, ?int $targetId, string $deviceId, string $name): VasmaXDevice
    {
        return $this->mutate($actor, $targetId, $deviceId, function (VasmaXDevice $device) use ($name): void {
            $device->name = $name;
        });
    }

    public function setEnabled(User $actor, ?int $targetId, string $deviceId, bool $enabled, int $expectedVersion): VasmaXDevice
    {
        return $this->mutate($actor, $targetId, $deviceId, function (VasmaXDevice $device, User $account) use ($enabled, $expectedVersion): void {
            $this->assertCredentialVersion($device, $expectedVersion);
            if ($enabled) {
                $this->assertEligible($account);
                if ($device->revoked_at !== null) {
                    $this->assertSlot($account);
                    $device->credential_uuid = (string) Str::uuid();
                    $device->credential_version++;
                    $device->revoked_at = null;
                }

                return;
            }

            if ($device->revoked_at === null) {
                $device->revoked_at = time();
                $device->credential_uuid = null;
                $device->credential_version++;
            }
        });
    }

    public function remove(User $actor, ?int $targetId, string $deviceId): VasmaXDevice
    {
        return $this->mutate($actor, $targetId, $deviceId, function (VasmaXDevice $device): void {
            if ($device->deleted_at === null) {
                $device->deleted_at = time();
                $device->revoked_at ??= $device->deleted_at;
                $device->credential_uuid = null;
            }
        }, includeDeleted: true);
    }

    public function rotate(User $actor, ?int $targetId, string $deviceId, int $expectedVersion): VasmaXDevice
    {
        return $this->mutate($actor, $targetId, $deviceId, function (VasmaXDevice $device, User $account) use ($expectedVersion): void {
            $this->assertEligible($account);
            $this->assertCredentialVersion($device, $expectedVersion);
            if ($device->revoked_at !== null) {
                throw new ApiException('设备已停用，恢复时将签发新凭证', 409);
            }

            $device->credential_uuid = (string) Str::uuid();
            $device->credential_version++;
        });
    }

    private function assertCredentialVersion(VasmaXDevice $device, int $expectedVersion): void
    {
        if ($device->credential_version !== $expectedVersion) {
            throw new ApiException('设备凭证版本已变更，请刷新设备信息', 409);
        }
    }

    private function account(User $actor, ?int $targetId, bool $lock = false): User
    {
        if (!$actor->allowsWebLogin() || $actor->must_change_password || ($targetId !== null && !$actor->is_admin)) {
            throw new ApiException('无权管理此设备', 403);
        }

        if ($lock) {
            // Authenticate the writer again before locking the device owner's account.
            $current = WebCredentials::lockSessionUser($actor);
            if ($targetId === null) {
                return $current;
            }
            $account = User::lockForUpdate()->findOrFail($targetId);
        } else {
            $account = User::findOrFail($targetId ?? $actor->id);
        }

        if ($targetId === null && (!$account->allowsWebLogin() || $account->must_change_password
            || $account->web_session_version !== $actor->web_session_version)) {
            throw new ApiException('无权管理此设备', 403);
        }
        if ($targetId !== null && ($account->is_admin || $account->is_staff)) {
            throw new ApiException('此接口仅管理普通账户的设备', 403);
        }

        return $account;
    }

    private function devices(User $account): Builder
    {
        return VasmaXDevice::query()->where('user_id', $account->id);
    }

    private function assertEligible(User $account): void
    {
        if ($account->proxyAccessBlocked()) {
            throw new ApiException('账户当前无法新增、启用或轮换设备凭证', 403);
        }
    }

    private function assertSlot(User $account): void
    {
        if ((int) $account->device_limit <= 0) {
            return;
        }

        $active = $this->devices($account)->whereNull('deleted_at')->whereNull('revoked_at')->count();
        if ($active >= (int) $account->device_limit) {
            throw new ApiException('已达到当前账户的启用设备上限', 409);
        }
    }

    private function mutate(
        User $actor,
        ?int $targetId,
        string $deviceId,
        Closure $operation,
        bool $includeDeleted = false,
    ): VasmaXDevice {
        return DB::transaction(function () use ($actor, $targetId, $deviceId, $operation, $includeDeleted): VasmaXDevice {
            $account = $this->account($actor, $targetId, lock: true);
            $query = $this->devices($account);
            if (!$includeDeleted) {
                $query->whereNull('deleted_at');
            }
            $device = $query->find($deviceId);
            if ($device === null) {
                throw new ApiException('设备不存在', 404);
            }
            $operation($device, $account);
            if ($device->isDirty()) {
                $device->saveOrFail();
            }

            return $device;
        }, 3);
    }
}
