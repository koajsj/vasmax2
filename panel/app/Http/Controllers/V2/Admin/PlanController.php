<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PlanSave;
use App\Models\Plan;
use App\Models\ServerGroup;
use App\Models\User;
use App\Services\Auth\WebCredentials;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PlanController extends Controller
{
    public function fetch(): JsonResponse
    {
        $plans = Plan::whereNull('archived_at')->orderBy('sort')->orderBy('id')
            ->with('group:id,name')
            ->withCount([
                'users',
                'users as active_users_count' => fn ($query) => $query->proxyEligible(),
            ])->get();

        return $this->success($plans)->header('Cache-Control', 'no-store, private');
    }

    public function save(PlanSave $request): JsonResponse
    {
        $params = $request->validated();
        $id = $params['id'] ?? null;
        $force = (bool) ($params['force_update'] ?? false);
        unset($params['id'], $params['force_update']);

        DB::transaction(function () use ($request, $id, $params, $force): void {
            abort_unless(ServerGroup::sharedLock()->find($params['group_id'], ['id']), 422, '权限组不存在，请重新选择。');
            if ($id === null) {
                WebCredentials::lockSessionUser($request->user());
                Plan::create($params);
                return;
            }

            $plan = Plan::whereNull('archived_at')->lockForUpdate()->findOrFail($id);
            WebCredentials::lockSessionUser($request->user());
            $plan->fill($params)->saveOrFail();

            if ($force) {
                // Model updates retain the old group for UserObserver's after-commit withdrawal.
                $limits = $plan->accountLimits();
                User::where('plan_id', $plan->id)->lockForUpdate()->chunkById(100, function ($users) use ($limits): void {
                    foreach ($users as $user) {
                        $user->fill($limits);
                        if ($user->isDirty()) {
                            $user->saveOrFail();
                        }
                    }
                });
            }
        }, 3);

        return $this->success(true);
    }

    public function drop(Request $request): JsonResponse
    {
        $data = $request->validate(['id' => ['required', 'integer', 'min:1']]);
        DB::transaction(function () use ($request, $data): void {
            $plan = Plan::whereNull('archived_at')->lockForUpdate()->findOrFail($data['id']);
            WebCredentials::lockSessionUser($request->user());
            abort_if(User::where('plan_id', $plan->id)->exists(), 409, '该访问策略仍分配给用户。');

            $plan->archived_at = time();
            $plan->saveOrFail();
        }, 3);

        return $this->success(true);
    }

    public function sort(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'list', 'max:1000'],
            'ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        $ids = $data['ids'];

        DB::transaction(function () use ($request, $ids): void {
            $plans = Plan::whereNull('archived_at')->whereIntegerInRaw('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            WebCredentials::lockSessionUser($request->user());
            abort_unless($plans->count() === count($ids), 409, '访问策略已变化，请刷新后重新排序。');
            foreach ($ids as $rank => $id) {
                $plans[$id]->sort = $rank + 1;
                $plans[$id]->saveOrFail();
            }
        }, 3);

        return $this->success(true);
    }
}
