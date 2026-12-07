<?php

namespace App\Http\Controllers\V2;

use App\Models\User;
use App\Services\VasmaX\FlowStatistics;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class VasmaXFlowStatisticsController
{
    public function devices(Request $request, FlowStatistics $statistics): JsonResponse
    {
        $actor = $request->user('sanctum');
        $target = $request->route('userId');
        abort_unless($actor instanceof User && ($target === null || $actor->is_admin), 403);
        if ($target !== null) {
            $account = User::query()->findOrFail($target, ['id', 'is_admin', 'is_staff']);
            abort_if($account->is_admin || $account->is_staff, 403);
        }

        $input = $request->validate([
            'device_id' => ['sometimes', 'string', 'regex:/\A[0-9a-f]{32}\z/', 'prohibits:device_ids'],
            'device_ids' => ['sometimes', 'array', 'list', 'min:1', 'max:20'],
            'device_ids.*' => ['required', 'distinct:strict', 'string', 'regex:/\A[0-9a-f]{32}\z/'],
        ]);
        return $this->response($statistics->devices((int) ($target ?? $actor->id), time(),
            $input['device_id'] ?? null, $input['device_ids'] ?? null));
    }

    public function domains(Request $request, FlowStatistics $statistics): JsonResponse
    {
        $filters = $request->validate([
            'period' => ['sometimes', 'in:daily,monthly,total'],
            'core' => ['sometimes', 'in:xray,sing-box'],
            'server_id' => ['sometimes', 'integer', 'min:1'],
            'user_id' => ['sometimes', 'integer', 'between:1,2147483647'],
            'device_id' => ['sometimes', 'string', 'regex:/\A[0-9a-f]{32}\z/'],
            'page' => ['sometimes', 'integer', 'between:1,10000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ]);

        return $this->response($statistics->domains($filters, time()));
    }

    private function response(array $data): JsonResponse
    {
        return new JsonResponse(['data' => $data], 200, ['Cache-Control' => 'private, no-store']);
    }
}
