<?php

namespace App\Http\Controllers\V2;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\VasmaXDevice;
use App\Services\VasmaX\DeviceRegistry;
use App\Services\VasmaX\DeviceTelemetry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class VasmaXDeviceController extends Controller
{
    public function __construct(private readonly DeviceRegistry $devices, private readonly DeviceTelemetry $telemetry)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $query = $request->validate([
            'page' => ['sometimes', 'integer', 'between:1,100000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);
        $page = $this->devices->list(
            $this->actor($request),
            $this->targetId($request),
            (int) ($query['page'] ?? 1),
            (int) ($query['per_page'] ?? 20),
        );

        return $this->success([
            'items' => $this->telemetry->forDevices($page->items(), includeNodes: $request->route('userId') !== null,
                includePeer: $request->route('userId') === null),
            'page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'has_more' => $page->hasMorePages(),
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', 'regex:/\A[^\p{Cc}]+\z/u'],
            'type' => ['required', 'string', 'max:32', 'regex:/\A[a-z0-9][a-z0-9_-]*\z/'],
        ]);
        $keys = $request->headers->all('idempotency-key');
        if (count($keys) !== 1 || !preg_match('/\A[A-Za-z0-9._:-]{1,128}\z/', $keys[0])) {
            throw new ApiException('请提供一个有效的 Idempotency-Key', 422);
        }

        return $this->deviceResponse($this->devices->register(
            $this->actor($request), $this->targetId($request), $data['name'], $data['type'], $keys[0],
        ));
    }

    public function rename(Request $request): JsonResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100', 'regex:/\A[^\p{Cc}]+\z/u']]);

        return $this->deviceResponse($this->devices->rename(
            $this->actor($request), $this->targetId($request), $request->route('deviceId'), $data['name'],
        ));
    }

    public function setEnabled(Request $request): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'expected_credential_version' => ['required', 'integer', 'min:1'],
        ]);

        return $this->deviceResponse($this->devices->setEnabled(
            $this->actor($request), $this->targetId($request), $request->route('deviceId'), (bool) $data['enabled'],
            (int) $data['expected_credential_version'],
        ));
    }

    public function destroy(Request $request): JsonResponse
    {
        return $this->deviceResponse($this->devices->remove(
            $this->actor($request), $this->targetId($request), $request->route('deviceId'),
        ));
    }

    public function rotate(Request $request): JsonResponse
    {
        $data = $request->validate(['expected_credential_version' => ['required', 'integer', 'min:1']]);

        return $this->deviceResponse($this->devices->rotate(
            $this->actor($request), $this->targetId($request), $request->route('deviceId'), (int) $data['expected_credential_version'],
        ));
    }

    private function actor(Request $request): User
    {
        $actor = $request->user('sanctum');
        if (!$actor instanceof User) {
            throw new ApiException('未登录或登陆已过期', 403);
        }

        return $actor;
    }

    private function targetId(Request $request): ?int
    {
        $id = $request->route('userId');
        if ($id === null) {
            return null;
        }

        $id = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
        if ($id === false) {
            abort(404);
        }

        return $id;
    }

    private function deviceResponse(VasmaXDevice $device): JsonResponse
    {
        return $this->success($this->telemetry->forDevices([$device])[0])->header('Cache-Control', 'no-store, private');
    }
}
