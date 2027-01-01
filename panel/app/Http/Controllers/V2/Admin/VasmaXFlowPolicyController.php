<?php

namespace App\Http\Controllers\V2\Admin;

use App\Models\AdminAuditLog;
use App\Models\User;
use App\Models\VasmaXDevice;
use App\Services\Auth\WebCredentials;
use App\Services\VasmaX\FlowPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class VasmaXFlowPolicyController
{
    private const RATES = ['upload_mbps', 'download_mbps', 'total_mbps'];
    private const CACHE_HEADERS = ['Cache-Control' => 'no-store'];

    public function account(int $userId, FlowPolicy $policy): JsonResponse
    {
        $user = User::query()->findOrFail($userId);

        return new JsonResponse(['data' => $policy->accountSummary($user, time())], 200, self::CACHE_HEADERS);
    }

    public function device(string $deviceId): JsonResponse
    {
        $device = VasmaXDevice::query()->whereNull('deleted_at')->findOrFail($deviceId);

        return $this->deviceResponse($device);
    }

    public function updateDevice(Request $request, string $deviceId): JsonResponse
    {
        $data = $request->validate(array_fill_keys(self::RATES, ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000']));
        abort_if($data === [], 422, '未指定设备限速字段');

        $device = DB::transaction(function () use ($request, $deviceId, $data): VasmaXDevice {
            WebCredentials::lockSessionUser($request->user());
            $ownerId = VasmaXDevice::query()->whereNull('deleted_at')->findOrFail($deviceId, ['user_id'])->user_id;
            $owner = User::query()->lockForUpdate()->findOrFail($ownerId);
            abort_if($owner->is_admin || $owner->is_staff || $owner->closed_at !== null, 403);
            $device = VasmaXDevice::query()->where('user_id', $ownerId)->whereNull('deleted_at')
                ->lockForUpdate()->findOrFail($deviceId);
            $device->fill($data);
            if ($device->isDirty()) {
                $device->saveOrFail();
                $now = time();
                AdminAuditLog::insert([
                    'admin_id' => $request->user()->id,
                    'action' => 'vasmax.device_flow_policy',
                    'method' => $request->method(),
                    'uri' => $request->getPathInfo(),
                    'request_data' => json_encode(['user_id' => $ownerId, 'device_id' => $deviceId] + $data, JSON_THROW_ON_ERROR),
                    'ip' => $request->getClientIp(),
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
            return $device;
        }, 3);

        return $this->deviceResponse($device);
    }

    private function deviceResponse(VasmaXDevice $device): JsonResponse
    {
        $rates = [];
        foreach (self::RATES as $axis) {
            $rates[$axis] = $device->{$axis} === null ? null : (int) $device->{$axis};
        }

        return new JsonResponse(['data' => [
            'device_id' => $device->id, 'user_id' => (int) $device->user_id,
        ] + $rates], 200, self::CACHE_HEADERS);
    }
}
