<?php

namespace Plugin\Mgate;

use App\Services\Plugin\AbstractPlugin;
use App\Contracts\PaymentInterface;
use App\Exceptions\ApiException;
use App\Services\PaymentGatewayHttp;

class Plugin extends AbstractPlugin implements PaymentInterface
{
    public function boot(): void
    {
        $this->filter('available_payment_methods', function ($methods) {
            if ($this->getConfig('enabled', true)) {
                $methods['MGate'] = [
                    'name' => $this->getConfig('display_name', 'MGate'),
                    'icon' => $this->getConfig('icon', '🏛️'),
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
            'mgate_url' => [
                'label' => 'API地址',
                'type' => 'string',
                'required' => true,
                'description' => 'MGate支付网关API地址'
            ],
            'mgate_app_id' => [
                'label' => 'APP ID',
                'type' => 'string',
                'required' => true,
                'description' => 'MGate应用标识符'
            ],
            'mgate_app_secret' => [
                'label' => 'App Secret',
                'type' => 'string',
                'required' => true,
                'description' => 'MGate应用密钥'
            ],
            'mgate_source_currency' => [
                'label' => '源货币',
                'type' => 'string',
                'description' => '默认CNY，源货币类型'
            ]
        ];
    }

    public function pay($order): array
    {
        $params = [
            'out_trade_no' => $order['trade_no'],
            'total_amount' => $order['total_amount'],
            'notify_url' => $order['notify_url'],
            'return_url' => $order['return_url']
        ];

        if ($this->getConfig('mgate_source_currency')) {
            $params['source_currency'] = $this->getConfig('mgate_source_currency');
        }

        $params['app_id'] = $this->getConfig('mgate_app_id');
        ksort($params);
        $str = http_build_query($params) . $this->getConfig('mgate_app_secret');
        $params['sign'] = md5($str);

        $result = PaymentGatewayHttp::request(
            rtrim((string) $this->getConfig('mgate_url'), '/') . '/v1/gateway/fetch',
            ['Content-Type: application/x-www-form-urlencoded', 'User-Agent: MGate'],
            http_build_query($params)
        );
        $payUrl = $result['data']['pay_url'] ?? null;
        if (!is_string($payUrl) || empty($result['data']['trade_no'])) {
            throw new ApiException('Payment gateway response was invalid', 503);
        }
        return ['type' => 1, 'data' => $payUrl];
    }

    public function notify($params): array|bool
    {
        $sign = $params['sign'] ?? null;
        $secret = (string) $this->getConfig('mgate_app_secret');
        if (!is_string($sign) || $secret === ''
            || (isset($params['app_id']) && $params['app_id'] !== (string) $this->getConfig('mgate_app_id'))) {
            return false;
        }
        unset($params['sign']);
        ksort($params);
        reset($params);
        $str = http_build_query($params) . $this->getConfig('mgate_app_secret');

        if (!hash_equals(md5($str), $sign)) {
            return false;
        }

        $result = ['trade_no' => $params['out_trade_no'] ?? null, 'callback_no' => $params['trade_no'] ?? null];
        if (array_key_exists('total_amount', $params)) {
            $amount = $params['total_amount'];
            if ((!is_int($amount) && !is_string($amount)) || !preg_match('/\A[0-9]{1,10}\z/', (string) $amount)) {
                return false;
            }
            $result['amount_minor'] = (int) $amount;
        }
        return $result;
    }
}