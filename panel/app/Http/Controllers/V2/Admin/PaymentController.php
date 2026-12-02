<?php

namespace App\Http\Controllers\V2\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Auth\AdminAccess;
use App\Services\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PaymentController extends Controller
{
    public function getPaymentMethods(): JsonResponse
    {
        return $this->success(PaymentService::getAllPaymentMethodNames());
    }

    public function fetch(Request $request): JsonResponse
    {
        $methods = PaymentService::getAllPaymentMethodNames();
        $full = AdminAccess::isFull($request->user());
        $payments = Payment::query()->orderBy('sort')->orderBy('id')->get([
            'id', 'payment', 'uuid', 'name', 'icon', 'enable', 'sort', 'notify_domain', 'handling_fee_fixed',
            'handling_fee_percent', 'created_at', 'updated_at',
        ])->map(function (Payment $payment) use ($methods, $full): array {
            $notifyUrl = null;
            try {
                $notifyUrl = PaymentService::callbackUrl($payment->payment, $payment->uuid, $payment->notify_domain);
            } catch (ApiException) {
                // An invalid callback base is reported separately from the enabled flag.
            }
            $row = $payment->toArray();
            unset($row['uuid']);
            if (!$full) {
                $row['notify_domain'] = null;
            }
            return $row + [
                'notify_url' => $full ? $notifyUrl : null,
                'notify_ready' => $notifyUrl !== null,
                'runtime_available' => in_array($payment->payment, $methods, true),
            ];
        });

        return $this->success($payments)->header('Cache-Control', 'no-store, private');
    }

    public function getPaymentForm(Request $request): JsonResponse
    {
        $data = $request->validate([
            'payment' => ['required', 'string', 'max:16'],
            'id' => ['nullable', 'integer', 'min:1'],
        ]);
        $service = new PaymentService($data['payment'], $data['id'] ?? null);
        return $this->success($service->form())->header('Cache-Control', 'no-store, private');
    }

    public function show(Request $request): JsonResponse
    {
        $data = $request->validate(['id' => ['required', 'integer', 'min:1'], 'enable' => ['sometimes', 'boolean']]);
        DB::transaction(function () use ($data): void {
            $payment = Payment::lockForUpdate()->findOrFail($data['id']);
            $enable = array_key_exists('enable', $data) ? (bool) $data['enable'] : !$payment->enable;
            if ($enable) {
                $service = new PaymentService($payment->payment, $payment->id);
                PaymentService::callbackUrl($payment->payment, $payment->uuid, $payment->notify_domain);
                $this->requireConfiguredFields($service->form(), $payment->config);
            }
            $payment->enable = $enable;
            $payment->saveOrFail();
        });
        return $this->success(true);
    }

    public function save(Request $request): JsonResponse
    {
        $params = $request->validate([
            'id' => ['nullable', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:255'],
            'icon' => ['nullable', 'string', 'max:255'],
            'payment' => ['required', 'string', 'max:16'],
            'config' => ['sometimes', 'array', 'max:40'],
            'notify_domain' => ['nullable', 'string', 'max:128', 'url:http,https'],
            'handling_fee_fixed' => ['nullable', 'integer', 'between:0,100000000'],
            'handling_fee_percent' => ['nullable', 'numeric', 'between:0,100', 'decimal:0,2'],
        ]);

        DB::transaction(function () use ($params): void {
            $id = $params['id'] ?? null;
            $payment = $id ? Payment::lockForUpdate()->findOrFail($id) : new Payment();
            abort_if($payment->exists && $payment->payment !== $params['payment'], 422, '已有支付渠道的支付方式不能更改。');
            $service = new PaymentService($params['payment'], $id);
            $form = $service->form();
            $config = $payment->exists ? $payment->config : [];
            foreach ($params['config'] ?? [] as $key => $value) {
                abort_unless(isset($form[$key]), 422, '存在未注册的支付配置字段。');
                if ($value === null || $value === '') {
                    continue;
                }
                abort_unless(is_scalar($value)
                    && (!is_string($value) || strlen($value) <= 8192), 422, '支付配置字段格式无效。');
                $config[$key] = $value;
            }
            $this->requireConfiguredFields($form, $config);
            $payment->uuid ??= bin2hex(random_bytes(16));
            unset($params['id'], $params['config']);
            $payment->fill($params);
            PaymentService::callbackUrl($payment->payment, $payment->uuid, $payment->notify_domain);
            $payment->config = $config;
            $payment->saveOrFail();
        });

        return $this->success(true);
    }

    public function drop(Request $request): JsonResponse
    {
        $data = $request->validate(['id' => ['required', 'integer', 'min:1']]);
        DB::transaction(function () use ($data): void {
            $payment = Payment::lockForUpdate()->findOrFail($data['id']);
            abort_if($payment->enable || Order::where('payment_id', $payment->id)->exists(), 409,
                '有历史订单或仍在启用的支付渠道不能删除。');
            $payment->delete();
        });
        return $this->success(true);
    }

    public function sort(Request $request): JsonResponse
    {
        $data = $request->validate([
            'ids' => ['required', 'array', 'list', 'max:1000'],
            'ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ]);
        DB::transaction(function () use ($data): void {
            foreach ($data['ids'] as $index => $id) {
                $payment = Payment::findOrFail($id);
                $payment->sort = $index + 1;
                $payment->saveOrFail();
            }
        }, 3);
        return $this->success(true);
    }

    public function callbacks(Request $request): JsonResponse
    {
        $data = $request->validate([
            'page' => ['sometimes', 'integer', 'between:1,10000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'payment_id' => ['nullable', 'integer', 'min:1'],
            'trade_no' => ['nullable', 'string', 'max:36', 'regex:/\A[A-Za-z0-9_-]+\z/'],
            'status' => ['nullable', Rule::in(['accepted', 'duplicate', 'ignored', 'verification_failed', 'order_rejected', 'gateway_error'])],
        ]);
        $page = DB::table('v2_payment_callback_events')
            ->when(isset($data['payment_id']), fn ($query) => $query->where('payment_id', $data['payment_id']))
            ->when(isset($data['trade_no']), fn ($query) => $query->where('trade_no', $data['trade_no']))
            ->when(isset($data['status']), fn ($query) => $query->where('status', $data['status']))
            ->orderByDesc('id')->paginate((int) ($data['per_page'] ?? 30));

        return $this->success([
            'items' => $page->items(), 'total' => $page->total(),
            'page' => $page->currentPage(), 'per_page' => $page->perPage(),
        ])->header('Cache-Control', 'no-store, private');
    }

    private function requireConfiguredFields(array $form, #[\SensitiveParameter] array $config): void
    {
        foreach ($form as $key => $field) {
            abort_if($field['required'] && (!isset($config[$key]) || $config[$key] === ''), 422, '请填写所有必填支付配置项。');
        }
    }
}
