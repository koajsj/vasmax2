<?php

namespace Plugin\Coinbase;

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
                $methods['Coinbase'] = [
                    'name' => $this->getConfig('display_name', 'Coinbase'),
                    'icon' => $this->getConfig('icon', '🪙'),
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
            'coinbase_url' => [
                'label' => '接口地址',
                'type' => 'string',
                'required' => true,
                'description' => 'Coinbase Commerce API地址'
            ],
            'coinbase_api_key' => [
                'label' => 'API KEY',
                'type' => 'string',
                'required' => true,
                'description' => 'Coinbase Commerce API密钥'
            ],
            'coinbase_webhook_key' => [
                'label' => 'WEBHOOK KEY',
                'type' => 'string',
                'required' => true,
                'description' => 'Webhook签名验证密钥'
            ],
        ];
    }

    public function pay($order): array
    {
        $params = [
            'name' => '订阅套餐',
            'description' => '订单号 ' . $order['trade_no'],
            'pricing_type' => 'fixed_price',
            'local_price' => [
                'amount' => sprintf('%.2f', $order['total_amount'] / 100),
                'currency' => 'CNY'
            ],
            'metadata' => [
                "outTradeNo" => $order['trade_no'],
            ],
        ];

        $result = PaymentGatewayHttp::request((string) $this->getConfig('coinbase_url'), [
            'X-CC-Api-Key: ' . $this->getConfig('coinbase_api_key'),
            'X-CC-Version: 2018-03-22',
            'Content-Type: application/json',
        ], json_encode($params, JSON_THROW_ON_ERROR));
        if (!is_string($result['data']['hosted_url'] ?? null)) {
            throw new ApiException('Payment gateway response was invalid', 503);
        }

        return ['type' => 1, 'data' => $result['data']['hosted_url']];
    }

    public function notify($params): array|bool
    {
        $payload = request()->getContent();
        $signature = request()->header('X-CC-Webhook-Signature');
        $secret = (string) $this->getConfig('coinbase_webhook_key');
        if (!is_string($signature) || $secret === '' || !hash_equals(hash_hmac('sha256', $payload, $secret), $signature)) {
            return false;
        }
        $event = json_decode($payload, true)['event'] ?? null;
        if (!is_array($event)) {
            return false;
        }
        if (($event['type'] ?? null) !== 'charge:confirmed') {
            return ['ignored' => true];
        }
        $price = $event['data']['pricing']['local'] ?? [];
        $amount = PaymentService::minorUnits($price['amount'] ?? null);
        if (($price['currency'] ?? null) !== 'CNY' || $amount === null) {
            return false;
        }

        // Keep the existing event reference so historical confirmed deliveries remain idempotent.
        return [
            'trade_no' => $event['data']['metadata']['outTradeNo'] ?? null,
            'callback_no' => $event['id'] ?? null,
            'amount_minor' => $amount,
        ];
    }
}
