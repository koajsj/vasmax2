<?php

namespace App\Http\Controllers\V1\User;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\User\OrderSave;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Services\OrderService;
use App\Services\PaymentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OrderController extends Controller
{
    public function fetch(Request $request)
    {
        $request->validate([
            'status' => 'nullable|integer|in:0,1,2,3',
        ]);
        $orders = Order::with('plan')
            ->where('user_id', $request->user()->id)
            ->when($request->input('status') !== null, function ($query) use ($request) {
                $query->where('status', $request->input('status'));
            })
            ->orderBy('created_at', 'DESC')
            ->get();

        return $this->success(OrderResource::collection($orders));
    }

    public function detail(Request $request)
    {
        $request->validate([
            'trade_no' => ['required', 'string', 'max:36'],
        ]);
        $order = Order::with(['payment:id,name,payment,icon,enable,sort,handling_fee_fixed,handling_fee_percent,created_at,updated_at', 'plan'])
            ->where('user_id', $request->user()->id)
            ->where('trade_no', $request->input('trade_no'))
            ->first();
        if (!$order) {
            return $this->fail([400, __('Order does not exist or has been paid')]);
        }
        $order['try_out_plan_id'] = (int) admin_setting('try_out_plan_id');
        if (!$order->plan) {
            return $this->fail([400, __('Subscription plan does not exist')]);
        }
        if ($order->surplus_order_ids) {
            $order['surplus_orders'] = Order::where('user_id', $request->user()->id)->whereIn('id', $order->surplus_order_ids)->get();
        }
        return $this->success(OrderResource::make($order));
    }

    public function save(OrderSave $request)
    {
        $data = $request->validated();
        $order = OrderService::createFromRequest(
            $request->user(),
            Plan::findOrFail($data['plan_id']),
            $data['period'],
            $data['coupon_code'] ?? null
        );

        return $this->success($order->trade_no);
    }

    public function checkout(Request $request)
    {
        $data = $request->validate([
            'trade_no' => ['required', 'string', 'max:36'],
            'method' => ['nullable', 'integer', 'min:1'],
            'token' => ['nullable', 'string', 'max:2048'],
        ]);
        $methods = isset($data['method']) ? PaymentService::getAllPaymentMethodNames() : [];
        [$order, $payment] = DB::transaction(function () use ($request, $data, $methods): array {
            $order = Order::where('trade_no', $data['trade_no'])->where('user_id', $request->user()->id)
                ->where('status', Order::STATUS_PENDING)->lockForUpdate()->first();
            if (!$order) {
                throw new ApiException(__('Order does not exist or has been paid'));
            }
            if ($order->total_amount === 0) {
                return [$order, null];
            }
            $method = (int) ($data['method'] ?? 0);
            if ($method <= 0 || ($order->payment_id !== null && $order->payment_id !== $method)) {
                throw new ApiException('请选择此订单已绑定的支付渠道。', 409);
            }
            $payment = Payment::lockForUpdate()->find($method);
            if (!$payment || !$payment->enable || !in_array($payment->payment, $methods, true)) {
                throw new ApiException(__('Payment method is not available'));
            }
            if ($order->payment_id === null) {
                $order->payment_id = $method;
                $order->handling_amount = (int) round(
                    ($order->total_amount * ((float) $payment->handling_fee_percent / 100)) + (int) $payment->handling_fee_fixed
                );
                $order->saveOrFail();
            }
            return [$order, $payment];
        }, 3);

        if (!$payment) {
            if (!(new OrderService($order))->paid($order->trade_no)) {
                return $this->fail([409, '订单已发生变化，无需重复付款。']);
            }
            return response(['type' => -1, 'data' => true])->header('Cache-Control', 'no-store');
        }

        $paymentService = new PaymentService($payment->payment, $payment->id);
        $result = $paymentService->pay([
            'trade_no' => $order->trade_no,
            'total_amount' => $order->total_amount + ($order->handling_amount ?? 0),
            'user_id' => $order->user_id,
            'stripe_token' => $data['token'] ?? null,
        ]);
        return response(['type' => $result['type'], 'data' => $result['data']])->header('Cache-Control', 'no-store');
    }

    public function check(Request $request)
    {
        $data = $request->validate(['trade_no' => ['required', 'string', 'max:36']]);
        $order = Order::where('trade_no', $data['trade_no'])
            ->where('user_id', $request->user()->id)
            ->first();
        if (!$order) {
            return $this->fail([400, __('Order does not exist')]);
        }
        return $this->success($order->status);
    }

    public function getPaymentMethod()
    {
        $methods = Payment::select([
            'id',
            'name',
            'payment',
            'icon',
            'handling_fee_fixed',
            'handling_fee_percent'
        ])
            ->where('enable', 1)
            ->whereIn('payment', PaymentService::getAllPaymentMethodNames())
            ->orderBy('sort', 'ASC')
            ->get();

        return $this->success($methods);
    }

    public function cancel(Request $request)
    {
        $data = $request->validate(['trade_no' => ['required', 'string', 'max:36']]);
        $order = Order::where('trade_no', $data['trade_no'])
            ->where('user_id', $request->user()->id)
            ->first();
        if (!$order) {
            return $this->fail([400, __('Order does not exist')]);
        }
        $orderService = new OrderService($order);
        if (!$orderService->cancel()) {
            return $this->fail([409, '只有未绑定支付渠道的待支付订单可以取消。']);
        }
        return $this->success(true);
    }
}
