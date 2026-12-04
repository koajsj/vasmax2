<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\OrderAssign;
use App\Http\Requests\Admin\OrderUpdate;
use App\Models\AdminAuditLog;
use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PlanService;
use App\Services\UserService;
use App\Utils\Helper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class OrderController extends Controller
{
    private const SORT_FIELDS = [
        'id', 'trade_no', 'status', 'created_at', 'paid_at', 'total_amount', 'user_id', 'plan_id',
        'payment_id', 'commission_status', 'commission_balance', 'type',
    ];

    private const FILTER_FIELDS = [
        ...self::SORT_FIELDS, 'email', 'username', 'callback_no', 'invite_user_id',
    ];

    private const RELATIONS = [
        'user:id,username,email', 'plan:id,name', 'payment:id,name,payment',
    ];

    public function detail(Request $request)
    {
        $data = $request->validate(['id' => ['required', 'integer', 'min:1']]);
        $order = Order::with([...self::RELATIONS, 'commission_log', 'invite_user:id,username,email'])
            ->findOrFail($data['id']);
        $values = $this->present($order);
        $values['callback_no'] = $order->callback_no;
        if ($order->surplus_order_ids) {
            $values['surplus_orders'] = Order::where('user_id', $order->user_id)
                ->whereIn('id', $order->surplus_order_ids)->get(['id', 'trade_no', 'status', 'total_amount']);
        }
        $values['admin_operations'] = AdminAuditLog::query()
            ->whereIn('action', ['order.assign', 'order.cancel', 'order.update', 'order.paid'])
            ->where('request_data->trade_no', $order->trade_no)->orderByDesc('id')->limit(40)
            ->get(['id', 'action', 'admin_id', 'created_at']);
        return $this->success($values)->header('Cache-Control', 'no-store, private');
    }

    public function fetch(Request $request)
    {
        $data = $request->validate([
            'current' => ['sometimes', 'integer', 'between:1,10000'],
            'pageSize' => ['sometimes', 'integer', 'between:1,100'],
            'include_meta' => ['sometimes', 'boolean'],
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'integer', 'between:0,4'],
            'payment_status' => ['nullable', Rule::in(['paid', 'pending', 'cancelled', 'unknown'])],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'payment_id' => ['nullable', 'integer', 'min:1'],
            'plan_id' => ['nullable', 'integer', 'min:1'],
            'filter' => ['sometimes', 'array', 'max:12'],
            'filter.*' => ['required', 'array:id,value'],
            'filter.*.id' => ['required', Rule::in(self::FILTER_FIELDS)],
            'filter.*.value' => ['present', function ($attribute, $value, $fail): void {
                $values = is_array($value) ? $value : [$value];
                if (count($values) > 30 || collect($values)->contains(fn ($item) => !is_scalar($item) || strlen((string) $item) > 100)) {
                    $fail('筛选条件格式无效。');
                }
            }],
            'sort' => ['sometimes', 'array', 'max:3'],
            'sort.*' => ['required', 'array:id,desc'],
            'sort.*.id' => ['required', Rule::in(self::SORT_FIELDS)],
            'sort.*.desc' => ['required', 'boolean'],
        ]);
        $query = Order::with(self::RELATIONS);
        if ($request->boolean('is_commission')) {
            $query->whereNotNull('invite_user_id')->whereNotIn('status', [0, 2])->where('commission_balance', '>', 0);
        }
        foreach (['status', 'user_id', 'payment_id', 'plan_id'] as $field) {
            if (isset($data[$field])) {
                $query->where($field, $data[$field]);
            }
        }
        $search = trim($data['q'] ?? '');
        if ($search !== '') {
            $term = $this->contains($search);
            $query->where(fn (Builder $rows) => $rows->whereRaw("trade_no LIKE ? ESCAPE '!'", [$term])
                ->orWhereHas('user', fn (Builder $users) => $users->whereRaw("username LIKE ? ESCAPE '!'", [$term])
                    ->orWhereRaw("email LIKE ? ESCAPE '!'", [$term])));
        }
        match ($data['payment_status'] ?? null) {
            'paid' => $query->whereNotNull('paid_at')->where('paid_at', '>', 0),
            'pending' => $query->where('status', Order::STATUS_PENDING)->where(fn (Builder $rows) => $rows->whereNull('paid_at')->orWhere('paid_at', 0)),
            'cancelled' => $query->where('status', Order::STATUS_CANCELLED)->where(fn (Builder $rows) => $rows->whereNull('paid_at')->orWhere('paid_at', 0)),
            'unknown' => $query->whereNotIn('status', [Order::STATUS_PENDING, Order::STATUS_CANCELLED])
                ->where(fn (Builder $rows) => $rows->whereNull('paid_at')->orWhere('paid_at', 0)),
            default => null,
        };
        foreach ($data['filter'] ?? [] as ['id' => $field, 'value' => $value]) {
            if (in_array($field, ['email', 'username'], true)) {
                $query->whereHas('user', fn (Builder $users) => $this->filter($users, $field, $value));
            } else {
                $this->filter($query, $field, $value);
            }
        }
        foreach ($data['sort'] ?? [] as $sort) {
            $query->orderBy($sort['id'], $sort['desc'] ? 'desc' : 'asc');
        }

        $page = $query->orderByDesc('created_at')->orderByDesc('id')
            ->paginate(perPage: (int) ($data['pageSize'] ?? 10), page: (int) ($data['current'] ?? 1));
        $page->through(fn (Order $order) => $this->present($order));
        $response = !empty($data['include_meta']) ? $this->success([
            'items' => $page->items(), 'total' => $page->total(), 'current_page' => $page->currentPage(),
            'per_page' => $page->perPage(), 'last_page' => $page->lastPage(),
        ]) : $this->paginate($page);
        return $response->header('Cache-Control', 'no-store, private');
    }

    private function filter(Builder $query, string $field, mixed $value): void
    {
        if (is_array($value)) {
            $query->whereIn($field, $value);
            return;
        }
        [$prefix, $term] = array_pad(explode(':', (string) $value, 2), 2, null);
        if ($term !== null) {
            $compare = ['eq' => '=', 'gt' => '>', 'gte' => '>=', 'lt' => '<', 'lte' => '<='];
            if (isset($compare[$prefix])) {
                $query->where($field, $compare[$prefix], $term);
                return;
            }
            if ($prefix === 'null' || $prefix === 'notnull') {
                $query->whereNull($field, not: $prefix === 'notnull');
                return;
            }
        }
        if (!in_array($field, ['trade_no', 'callback_no', 'email', 'username'], true) && is_numeric($value)) {
            $query->where($field, $value);
            return;
        }
        $column = $query->getQuery()->getGrammar()->wrap($field);
        $operation = $prefix === 'notlike' ? 'NOT LIKE' : 'LIKE';
        $query->whereRaw("$column $operation ? ESCAPE '!'", [$this->contains($term ?? $prefix)]);
    }

    private function contains(string $value): string
    {
        return '%' . strtr($value, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
    }

    private function present(Order $order): array
    {
        $values = $order->toArray();
        unset($values['callback_no']);
        $values['period'] = PlanService::getLegacyPeriod((string) $order->period);
        $values['can_cancel'] = $order->canCancel();
        $values['payment_source'] = match (true) {
            !$order->paid_at => null,
            $order->callback_no === 'manual_operation' => 'manual_legacy',
            $order->payment_id !== null && $order->total_amount > 0 => 'gateway',
            $order->balance_amount > 0 => 'balance',
            $order->total_amount === 0 => 'free',
            default => 'unrecorded',
        };
        $values['payment_status'] = match (true) {
            $order->paid_at > 0 => 'paid',
            $order->status === Order::STATUS_PENDING => 'pending',
            $order->status === Order::STATUS_CANCELLED => 'cancelled',
            default => 'unknown',
        };
        return $values;
    }

    public function cancel(Request $request)
    {
        $data = $request->validate(['trade_no' => ['required', 'string', 'max:36']]);
        $order = Order::where('trade_no', $data['trade_no'])->firstOrFail();
        abort_unless((new OrderService($order))->cancel(), 409, '只有未绑定支付渠道的待支付订单可以取消。');
        return $this->success(true);
    }

    public function update(OrderUpdate $request)
    {
        $data = $request->validated();
        DB::transaction(function () use ($data): void {
            $order = Order::where('trade_no', $data['trade_no'])->lockForUpdate()->firstOrFail();
            abort_if($order->status !== Order::STATUS_COMPLETED || !$order->invite_user_id
                || $order->commission_status === 2, 409, '当前订单不可调整佣金状态。');
            $order->commission_status = $data['commission_status'];
            $order->saveOrFail();
        });
        return $this->success(true);
    }

    public function assign(OrderAssign $request)
    {
        $data = $request->validated();
        $tradeNo = DB::transaction(function () use ($data): string {
            $plan = Plan::whereNull('archived_at')->lockForUpdate()->findOrFail($data['plan_id']);
            $user = User::query()->lockForUpdate()
                ->when(isset($data['user_id']), fn ($query) => $query->whereKey($data['user_id']),
                    fn ($query) => $query->where('email', $data['email']))
                ->firstOrFail();
            abort_if(!$user->allowsWebLogin(), 409, '该账号目前无法下单。');
            abort_if(app(UserService::class)->isNotCompleteOrderByUserId($user->id), 409, '该用户仍有未完成的订单。');
            (new PlanService($plan))->validatePurchase($user, $data['period']);
            $period = PlanService::getPeriodKey($data['period']);
            $order = new Order([
                'user_id' => $user->id, 'plan_id' => $plan->id, 'period' => $period,
                'trade_no' => Helper::generateOrderNo(), 'total_amount' => (int) $data['total_amount'],
                'status' => Order::STATUS_PENDING,
                'type' => match (true) {
                    $period === Plan::PERIOD_RESET_TRAFFIC => Order::TYPE_RESET_TRAFFIC,
                    $user->plan_id !== null && $plan->id !== $user->plan_id => Order::TYPE_UPGRADE,
                    $plan->id === $user->plan_id && ($user->expired_at === null || $user->expired_at > time()) => Order::TYPE_RENEWAL,
                    default => Order::TYPE_NEW_PURCHASE,
                },
            ]);
            (new OrderService($order))->setInvite($user);
            $order->saveOrFail();
            return $order->trade_no;
        }, 3);
        app('request')->merge(['trade_no' => $tradeNo]);
        return $this->success($tradeNo);
    }
}
