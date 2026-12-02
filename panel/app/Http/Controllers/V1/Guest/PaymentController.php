<?php

namespace App\Http\Controllers\V1\Guest;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\Plugin\HookManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PaymentController extends Controller
{
    public function notify(string $method, string $uuid, Request $request)
    {
        abort_if(strlen($request->getContent()) > 262144, 413);
        abort_unless(preg_match('/\A[A-Za-z0-9_-]{1,16}\z/', $method)
            && preg_match('/\A[A-Za-z0-9]{8,32}\z/', $uuid), 404);
        $payment = Payment::where('payment', $method)->where('uuid', $uuid)->first(['id', 'payment', 'uuid']);
        abort_unless($payment && $payment->payment === $method && hash_equals($payment->uuid, $uuid), 404);

        $order = null;
        $tradeNo = null;
        try {
            HookManager::call('payment.notify.before', [$method, $uuid, $request]);
            $verify = (new PaymentService($method, $payment->id))->notify($request->input());
            if (is_string($verify) && $verify !== '') {
                $this->audit($payment, 'ignored');
                return $this->gatewayResponse($verify);
            }
            if (!is_array($verify) || !$this->isVerifiedResult($verify)) {
                $this->audit($payment, 'verification_failed');
                HookManager::call('payment.notify.failed', [$method, $uuid, $request]);
                return $this->fail([422, 'verify error']);
            }
            if (!empty($verify['ignored'])) {
                $this->audit($payment, 'ignored');
                return $this->gatewayResponse($verify['custom_result'] ?? 'success');
            }
            $tradeNo = $verify['trade_no'];
            $order = Order::where('trade_no', $tradeNo)->first();
            $status = $order && hash_equals($order->trade_no, $tradeNo)
                ? (new OrderService($order))->settleGateway($payment->id, $verify['callback_no'], $verify['amount_minor'] ?? null)
                : 'order_rejected';
            $this->audit($payment, $status, $order, $tradeNo);
            if ($status === 'accepted') {
                HookManager::call('payment.notify.verified', $verify);
                HookManager::call('payment.notify.success', $order->refresh());
            }
            if (in_array($status, ['accepted', 'duplicate'], true)) {
                return $this->gatewayResponse($verify['custom_result'] ?? 'success');
            }
            return $this->fail($status === 'gateway_error' ? [500, 'activation pending'] : [409, 'order rejected']);
        } catch (ApiException $error) {
            $status = in_array($error->getCode(), [400, 401, 403, 422], true) ? 'verification_failed' : 'gateway_error';
            $this->audit($payment, $status, $order, $tradeNo);
            return $this->fail($status === 'verification_failed' ? [422, 'verify error'] : [503, 'gateway unavailable']);
        } catch (\Throwable $error) {
            $this->audit($payment, 'gateway_error', $order, $tradeNo);
            Log::warning('Payment callback failed', ['payment_id' => $payment->id, 'exception' => $error::class]);
            return $this->fail([500, 'gateway unavailable']);
        }
    }

    private function gatewayResponse(string $message)
    {
        return response($message, 200, ['Content-Type' => 'text/plain; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    private function isVerifiedResult(#[\SensitiveParameter] array $result): bool
    {
        if (isset($result['custom_result']) && (!is_string($result['custom_result']) || strlen($result['custom_result']) > 1024)) {
            return false;
        }
        if (($result['ignored'] ?? false) === true) {
            return true;
        }
        return is_string($result['trade_no'] ?? null) && preg_match('/\A[A-Za-z0-9_-]{1,36}\z/', $result['trade_no'])
            && is_string($result['callback_no'] ?? null) && preg_match('/\A[A-Za-z0-9_.:-]{1,200}\z/', $result['callback_no'])
            && (!array_key_exists('amount_minor', $result) || (is_int($result['amount_minor']) && $result['amount_minor'] > 0));
    }

    private function audit(Payment $payment, string $status, ?Order $order = null, ?string $tradeNo = null): void
    {
        try {
            DB::table('v2_payment_callback_events')->insert([
                'payment_id' => $payment->id,
                'method' => $payment->payment,
                'order_id' => $order?->id,
                'trade_no' => $tradeNo,
                'status' => $status,
                'created_at' => time(),
            ]);
        } catch (\Throwable) {
            Log::warning('Payment callback audit unavailable', ['payment_id' => $payment->id]);
        }
    }
}
