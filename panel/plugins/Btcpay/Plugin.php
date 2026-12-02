<?php

namespace Plugin\Btcpay;

use App\Services\Plugin\AbstractPlugin;
use App\Contracts\PaymentInterface;
use App\Exceptions\ApiException;
use App\Services\PaymentGatewayHttp;
use App\Services\PaymentService;

class Plugin extends AbstractPlugin implements PaymentInterface
{
    public function boot(): void
    {
        $this->filter('available_payment_methods', function($methods) {
            if ($this->getConfig('enabled', true)) {
                $methods['BTCPay'] = [
                    'name' => $this->getConfig('display_name', 'BTCPay'),
                    'icon' => $this->getConfig('icon', '₿'),
                    'plugin_code' => $this->getPluginCode(),
                    'type' => 'plugin'
                ];
            }
            return $methods;
        });
    }

    public function form(): array
    {
        return [
            'btcpay_url' => [
                'label' => 'API接口所在网址',
                'type' => 'string',
                'required' => true,
                'description' => '包含最后的斜杠，例如：https://your-btcpay.com/'
            ],
            'btcpay_storeId' => [
                'label' => 'Store ID',
                'type' => 'string',
                'required' => true,
                'description' => 'BTCPay商店标识符'
            ],
            'btcpay_api_key' => [
                'label' => 'API KEY',
                'type' => 'string',
                'required' => true,
                'description' => '个人设置中的API KEY(非商店设置中的)'
            ],
            'btcpay_webhook_key' => [
                'label' => 'WEBHOOK KEY',
                'type' => 'string',
                'required' => true,
                'description' => 'Webhook通知密钥'
            ],
        ];
    }

    public function pay($order): array
    {
        $params = [
            'jsonResponse' => true,
            'amount' => sprintf('%.2f', $order['total_amount'] / 100),
            'currency' => 'CNY',
            'metadata' => [
                'orderId' => $order['trade_no']
            ]
        ];

        $result = PaymentGatewayHttp::request($this->invoiceUrl(), $this->headers(), json_encode($params, JSON_THROW_ON_ERROR));
        if (!is_string($result['checkoutLink'] ?? null)) {
            throw new ApiException('Payment gateway response was invalid', 503);
        }

        return ['type' => 1, 'data' => $result['checkoutLink']];
    }

    public function notify($params): array|bool
    {
        $payload = request()->getContent();
        $signature = request()->header('BTCPay-Sig');
        $secret = (string) $this->getConfig('btcpay_webhook_key');
        if (!is_string($signature) || $secret === ''
            || !hash_equals('sha256=' . hash_hmac('sha256', $payload, $secret), $signature)) {
            return false;
        }

        $event = json_decode($payload, true);
        if (!is_array($event) || ($event['storeId'] ?? null) !== (string) $this->getConfig('btcpay_storeId')) {
            return false;
        }
        if (($event['type'] ?? null) !== 'InvoiceSettled') {
            return ['ignored' => true];
        }
        $id = $event['invoiceId'] ?? null;
        if (!is_string($id) || !preg_match('/\A[A-Za-z0-9_-]{1,100}\z/', $id)) {
            return false;
        }
        $invoice = PaymentGatewayHttp::request($this->invoiceUrl() . '/' . rawurlencode($id), $this->headers());
        $amount = PaymentService::minorUnits($invoice['amount'] ?? null);
        if (($invoice['id'] ?? null) !== $id || ($invoice['status'] ?? null) !== 'Settled'
            || ($invoice['currency'] ?? null) !== 'CNY' || $amount === null) {
            return false;
        }
        return ['trade_no' => $invoice['metadata']['orderId'] ?? null, 'callback_no' => $id, 'amount_minor' => $amount];
    }

    private function invoiceUrl(): string
    {
        return rtrim((string) $this->getConfig('btcpay_url'), '/') . '/api/v1/stores/'
            . rawurlencode((string) $this->getConfig('btcpay_storeId')) . '/invoices';
    }

    private function headers(): array
    {
        return ['Authorization: token ' . $this->getConfig('btcpay_api_key'), 'Content-Type: application/json'];
    }
}
