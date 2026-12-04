<?php

namespace App\Services;

use App\Contracts\PaymentInterface;
use App\Exceptions\ApiException;
use App\Models\Payment;
use App\Services\Plugin\PluginManager;
use App\Services\Plugin\HookManager;

class PaymentService
{
    private array $config = [];
    private PaymentInterface $payment;

    public function __construct(private string $method, ?int $id = null, ?string $uuid = null)
    {
        if ($method === 'temp') {
            return;
        }

        if ($id !== null || $uuid !== null) {
            $model = Payment::query()->where('payment', $method)
                ->when($id !== null, fn ($query) => $query->whereKey($id))
                ->when($uuid !== null, fn ($query) => $query->where('uuid', $uuid))->first();
            if (!$model || $model->payment !== $method) {
                throw new ApiException('payment not found', 404);
            }
            $this->config = array_replace($model->config, [
                'enable' => $model->enable,
                'id' => $model->id,
                'uuid' => $model->uuid,
                'notify_domain' => $model->notify_domain ?? '',
            ]);
        }

        $pluginCode = $this->getAvailablePaymentMethods()[$method]['plugin_code'] ?? null;
        foreach (app(PluginManager::class)->getEnabledPaymentPlugins() as $plugin) {
            if ($plugin instanceof PaymentInterface && $plugin->getPluginCode() === $pluginCode) {
                $this->payment = clone $plugin;
                $this->payment->setConfig($this->config);
                return;
            }
        }
        throw new ApiException('Payment method is not available', 422);
    }

    public function notify(array $params): mixed
    {
        throw new ApiException('此站点不处理支付回调。', 410);
    }

    public function pay($order)
    {
        throw new ApiException('此站点不提供付款。', 410);
    }

    public static function minorUnits(mixed $amount): ?int
    {
        if ((!is_string($amount) && !is_int($amount) && !is_float($amount))
            || !preg_match('/\A([0-9]{1,10})(?:\.([0-9]{1,2})0*)?\z/', (string) $amount, $parts)) {
            return null;
        }
        $value = (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
        return $value > 0 ? $value : null;
    }

    public function form()
    {
        $form = $this->payment->form();
        $result = [];
        foreach ($form as $key => $field) {
            $result[$key] = [
                'type' => $field['type'],
                'label' => $field['label'] ?? '',
                'placeholder' => $field['placeholder'] ?? '',
                'description' => $field['description'] ?? '',
                'value' => null,
                'configured' => array_key_exists($key, $this->config) && $this->config[$key] !== '' && $this->config[$key] !== null,
                'required' => (bool) ($field['required'] ?? false),
                'options' => $field['select_options'] ?? $field['options'] ?? []
            ];
        }
        return $result;
    }

    public static function callbackUrl(string $method, string $uuid, ?string $origin): string
    {
        $origin = rtrim((string) ($origin ?: admin_setting('app_url', config('app.url'))), '/');
        if (!self::isHttpOrigin($origin, allowPath: true)) {
            throw new ApiException('Payment callback URL is not configured safely', 422);
        }
        return $origin . '/api/v1/guest/payment/notify/' . rawurlencode($method) . '/' . rawurlencode($uuid);
    }

    public static function isHttpOrigin(string $url, bool $allowPath = false): bool
    {
        $parsed = parse_url($url);
        return $parsed && isset($parsed['host'])
            && in_array(strtolower($parsed['scheme'] ?? ''), app()->environment('production') ? ['https'] : ['http', 'https'], true)
            && !isset($parsed['user']) && !isset($parsed['pass'])
            && !isset($parsed['query']) && !isset($parsed['fragment'])
            && ($allowPath || ($parsed['path'] ?? '') === '');
    }

    /**
     * 获取所有可用的支付方式
     */
    public function getAvailablePaymentMethods(): array
    {
        $methods = [];

        $methods = HookManager::filter('available_payment_methods', $methods);

        return $methods;
    }

    /**
     * 获取所有支付方式名称列表（用于管理后台）
     */
    public static function getAllPaymentMethodNames(): array
    {
        $pluginManager = app(PluginManager::class);
        $pluginManager->initializeEnabledPlugins();

        $instance = new self('temp');
        $methods = $instance->getAvailablePaymentMethods();
        $activeCodes = [];
        foreach ($pluginManager->getEnabledPaymentPlugins() as $plugin) {
            if ($plugin instanceof PaymentInterface) {
                $activeCodes[$plugin->getPluginCode()] = true;
            }
        }
        return array_keys(array_filter($methods, fn ($details, $method): bool =>
            is_string($method) && $method !== 'temp' && isset($activeCodes[$details['plugin_code'] ?? '']), ARRAY_FILTER_USE_BOTH));
    }
}
