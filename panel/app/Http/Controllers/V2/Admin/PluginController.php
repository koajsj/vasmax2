<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plugin;
use App\Services\Auth\AdminAccess;
use App\Services\PaymentService;
use App\Services\Plugin\PluginConfigService;
use App\Services\Plugin\PluginManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class PluginController extends Controller
{
    private const TYPES = [Plugin::TYPE_FEATURE, Plugin::TYPE_PAYMENT];

    public function __construct(
        protected readonly PluginManager $pluginManager,
        protected readonly PluginConfigService $configService,
    ) {
    }

    public function types(): JsonResponse
    {
        return $this->success([
            ['value' => Plugin::TYPE_FEATURE, 'label' => '功能'],
            ['value' => Plugin::TYPE_PAYMENT, 'label' => '支付方式'],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['type' => ['nullable', Rule::in(self::TYPES)]]);
        $installed = Plugin::query()->get(['code', 'name', 'version', 'type', 'is_enabled'])->keyBy('code');
        $manifests = $this->pluginManager->deployedManifests();
        $codes = array_unique(array_merge(array_keys($manifests), $installed->keys()->all()));
        sort($codes);
        $plugins = [];

        foreach ($codes as $code) {
            $record = $installed->get($code);
            $manifest = $manifests[$code] ?? null;
            $type = $manifest['type'] ?? $record?->type ?? Plugin::TYPE_FEATURE;
            if (isset($data['type']) && $type !== $data['type']) {
                continue;
            }
            $installedVersion = $record?->version;
            $version = $manifest['version'] ?? $installedVersion;
            $plugins[] = [
                'code' => $code,
                'name' => $manifest['name'] ?? $record?->name ?? $code,
                'version' => $version,
                'installed_version' => $installedVersion,
                'description' => $manifest['description'] ?? '',
                'author' => $manifest['author'] ?? '',
                'type' => $type,
                'is_installed' => $record !== null,
                'is_enabled' => (bool) $record?->is_enabled,
                'is_protected' => in_array($code, Plugin::PROTECTED_PLUGINS, true),
                'can_be_deleted' => false,
                'can_manage' => $manifest !== null,
                'need_upgrade' => $manifest && $installedVersion && version_compare($version, $installedVersion, '>'),
                'dependencies' => $manifest ? $this->pluginManager->dependencies($manifest) : [],
            ] + ($manifest
                ? $this->pluginManager->runtimeStatus($code, $record !== null, (bool) $record?->is_enabled)
                : ['runtime_status' => 'unavailable', 'runtime_error' => 'MANIFEST_UNAVAILABLE']);
        }

        return $this->privateResponse($plugins);
    }

    public function install(Request $request): JsonResponse
    {
        return $this->lifecycle($request, 'install');
    }

    public function upgrade(Request $request): JsonResponse
    {
        return $this->lifecycle($request, 'update');
    }

    public function uninstall(Request $request): JsonResponse
    {
        return $this->lifecycle($request, 'uninstall');
    }

    public function enable(Request $request): JsonResponse
    {
        return $this->lifecycle($request, 'enable');
    }

    public function disable(Request $request): JsonResponse
    {
        return $this->lifecycle($request, 'disable');
    }

    public function getConfig(Request $request): JsonResponse
    {
        $code = $this->code($request);
        abort_unless(Plugin::where('code', $code)->exists() && $this->pluginManager->manifest($code), 404);
        try {
            return $this->privateResponse($this->configService->getConfig($code));
        } catch (\Throwable $error) {
            Log::warning('Plugin configuration read failed', ['code' => $code, 'exception' => $error::class]);
            return $this->fail([409, '无法读取已部署插件的配置。'])->header('Cache-Control', 'no-store');
        }
    }

    public function updateConfig(Request $request): JsonResponse
    {
        $code = $this->code($request);
        abort_if(strlen($request->getContent()) > 262144, 413);
        $data = $request->validate(['config' => ['required', 'array', 'max:100']]);
        abort_unless($this->pluginManager->manifest($code), 404);
        return $this->privateResponse($this->configService->updateConfig($code, $data['config']));
    }

    public function upload(): JsonResponse
    {
        return $this->fail([403, '插件代码须由运维部署。'])->header('Cache-Control', 'no-store');
    }

    public function delete(): JsonResponse
    {
        return $this->fail([403, '插件文件须由运维移除。'])->header('Cache-Control', 'no-store');
    }

    private function lifecycle(Request $request, string $operation): JsonResponse
    {
        $code = $this->code($request);
        $lock = Cache::lock('vasmax-plugin-lifecycle:' . $code, 300);
        if (!$lock->get()) {
            return $this->fail([409, '该插件正在处理其他操作。']);
        }
        try {
            if ($operation === 'uninstall') {
                abort_if(in_array($code, Plugin::PROTECTED_PLUGINS, true), 403, '系统预置插件无法卸载。');
                abort_if(Plugin::where('code', $code)->where('is_enabled', true)->exists(), 409, '请先停用插件。');
            }
            if (in_array($operation, ['disable', 'uninstall'], true)) {
                $this->assertNoEnabledChannelsOrOrders($code);
            }

            $this->pluginManager->{$operation}($code);
            return $this->privateResponse(true);
        } catch (HttpExceptionInterface $error) {
            throw $error;
        } catch (\Throwable $error) {
            Log::warning('Plugin lifecycle operation failed', ['code' => $code, 'operation' => $operation, 'exception' => $error::class]);
            return $this->fail([409, '插件操作失败，请核对部署文件、版本和依赖。'])->header('Cache-Control', 'no-store');
        } finally {
            $lock->release();
        }
    }

    private function assertNoEnabledChannelsOrOrders(string $code): void
    {
        $methods = (new PaymentService('temp'))->getAvailablePaymentMethods();
        $keys = array_keys(array_filter($methods, fn ($value) => ($value['plugin_code'] ?? null) === $code));
        $keys[] = $code;
        $channels = Payment::whereIn('payment', $keys);

        abort_if((clone $channels)->where('enable', true)->exists(), 409, '请先停用此插件使用的支付渠道。');
        abort_if(Order::whereIn('payment_id', $channels->select('id'))
            ->whereIn('status', [Order::STATUS_PENDING, Order::STATUS_PROCESSING])->exists(), 409,
            '此插件仍有关联的待处理订单。');
    }

    private function code(Request $request): string
    {
        abort_unless(AdminAccess::isFull($request->user()), 403);
        return $request->validate([
            'code' => ['required', 'string', 'max:64', 'regex:/\A[a-z][a-z0-9]*(?:_[a-z0-9]+)*\z/'],
        ])['code'];
    }

    private function privateResponse(mixed $data): JsonResponse
    {
        return $this->success($data)->header('Cache-Control', 'no-store, private');
    }
}
