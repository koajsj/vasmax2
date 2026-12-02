<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PlanSave;
use App\Models\GiftCardTemplate;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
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
                'order as orders_count',
                'users as active_users_count' => fn ($query) => $query
                    ->where('banned', false)->whereNull('suspended_at')->whereNull('closed_at')
                    ->where(fn ($account) => $account->where('expired_at', '>', time())->orWhereNull('expired_at')),
            ])->get();

        return $this->success($plans)->header('Cache-Control', 'no-store, private');
    }

    public function save(PlanSave $request): JsonResponse
    {
        $params = $request->validated();
        $id = $params['id'] ?? null;
        $force = (bool) ($params['force_update'] ?? false);
        unset($params['id'], $params['force_update']);

        DB::transaction(function () use ($id, $params, $force): void {
            if ($id === null) {
                Plan::create($params);
                return;
            }

            $plan = Plan::whereNull('archived_at')->lockForUpdate()->findOrFail($id);
            $plan->fill($params)->saveOrFail();

            if ($force) {
                User::where('plan_id', $plan->id)->update([
                    'group_id' => $plan->group_id,
                    'transfer_enable' => $plan->transfer_enable * 1073741824,
                    'speed_limit' => $plan->speed_limit,
                    'device_limit' => $plan->device_limit,
                ]);
            }
        }, 3);

        return $this->success(true);
    }

    public function drop(Request $request): JsonResponse
    {
        $data = $request->validate(['id' => ['required', 'integer', 'min:1']]);
        DB::transaction(function () use ($data): void {
            $plan = Plan::whereNull('archived_at')->lockForUpdate()->findOrFail($data['id']);
            abort_if(Order::where('plan_id', $plan->id)->exists(), 409, '该套餐存在关联订单。');
            abort_if(User::where('plan_id', $plan->id)->exists(), 409, '该套餐存在关联用户。');
            abort_if(GiftCardTemplate::where(fn ($query) => $query->where('rewards->plan_id', $plan->id)
                ->orWhere('rewards->plan_id', (string) $plan->id))->exists(), 409, '该套餐存在关联礼品卡模板。');

            $plan->fill(['show' => false, 'sell' => false, 'renew' => false]);
            $plan->archived_at = time();
            $plan->saveOrFail();
        }, 3);

        return $this->success(true);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'id' => ['required', 'integer', 'min:1'],
            'show' => ['sometimes', 'boolean'],
            'renew' => ['sometimes', 'boolean'],
            'sell' => ['sometimes', 'boolean'],
        ]);
        $id = $data['id'];
        unset($data['id']);
        abort_if($data === [], 422, '请选择需要更新的套餐状态。');
        DB::transaction(fn () => Plan::whereNull('archived_at')->lockForUpdate()->findOrFail($id)->update($data), 3);

        return $this->success(true);
    }

    public function sort(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'list', 'max:1000'],
            'ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        $ids = $data['ids'];

        DB::transaction(function () use ($ids): void {
            $plans = Plan::whereNull('archived_at')->whereIntegerInRaw('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            abort_unless($plans->count() === count($ids), 409, '套餐已变化，请刷新后重新排序。');
            foreach ($ids as $rank => $id) {
                $plans[$id]->sort = $rank + 1;
                $plans[$id]->saveOrFail();
            }
        }, 3);

        return $this->success(true);
    }
}
