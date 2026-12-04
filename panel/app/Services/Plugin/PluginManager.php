<?php

namespace App\Services\Plugin;

use App\Contracts\PaymentInterface;
use App\Models\Plugin;
use Composer\InstalledVersions;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class PluginManager
{
    protected string $pluginPath;
    protected array $loadedPlugins = [];
    protected bool $pluginsInitialized = false;
    private array $activePlugins = [];
    private array $runtimeErrors = [];
    protected array $configTypesCache = [];

    public function __construct()
    {
        $this->pluginPath = base_path('plugins');
    }

    /**
     * 获取插件的命名空间
     */
    public function getPluginNamespace(string $pluginCode): string
    {
        return 'Plugin\\' . Str::studly($pluginCode);
    }

    /**
     * 获取插件的基础路径
     */
    public function getPluginPath(string $pluginCode): string
    {
        if (!preg_match('/\A[a-z][a-z0-9]*(?:_[a-z0-9]+)*\z/', $pluginCode) || strlen($pluginCode) > 64) {
            throw new \InvalidArgumentException('Invalid plugin code');
        }
        return $this->pluginPath . '/' . Str::studly($pluginCode);
    }

    public function manifest(string $pluginCode): ?array
    {
        if (in_array($pluginCode, Plugin::RETIRED_PAYMENT_PLUGINS, true)) {
            return null;
        }
        $root = $this->getPluginPath($pluginCode);
        $file = $root . '/config.json';
        if (!is_dir($root) || is_link($root) || !is_file($file) || is_link($file) || filesize($file) > 262144) {
            return null;
        }
        $config = json_decode(File::get($file), true, 24);
        return is_array($config) && ($config['type'] ?? Plugin::TYPE_FEATURE) === Plugin::TYPE_FEATURE
            && $this->validateConfig($config) && $config['code'] === $pluginCode ? $config : null;
    }

    public function deployedManifests(): array
    {
        $manifests = [];
        foreach (File::directories($this->pluginPath) as $root) {
            $file = $root . '/config.json';
            if (is_link($root) || !is_file($file) || is_link($file) || filesize($file) > 262144) {
                continue;
            }
            $config = json_decode(File::get($file), true, 24);
            $code = $config['code'] ?? null;
            if (is_string($code) && !in_array($code, Plugin::RETIRED_PAYMENT_PLUGINS, true)
                && ($config['type'] ?? Plugin::TYPE_FEATURE) === Plugin::TYPE_FEATURE
                && $this->validateConfig($config) && $this->getPluginPath($code) === $root) {
                $manifests[$code] = $config;
            }
        }
        return $manifests;
    }

    public function runtimeStatus(string $code, bool $installed, bool $enabled): array
    {
        if ($enabled) {
            $this->initializeEnabledPlugins();
        }
        $active = isset($this->activePlugins[$code]);
        $error = $this->runtimeErrors[$code] ?? null;
        if ($this->manifest($code) === null) {
            return ['runtime_status' => 'unavailable', 'runtime_error' => 'MANIFEST_UNAVAILABLE'];
        }

        return [
            'runtime_status' => match (true) {
                !$installed => 'not_installed',
                !$enabled => 'disabled',
                $active => 'active',
                default => 'failed',
            },
            'runtime_error' => $enabled && !$active ? ($error ?? 'BOOT_FAILED') : null,
        ];
    }

    public function dependencies(array $manifest): array
    {
        $result = [];
        foreach (($manifest['require'] ?? []) as $name => $constraint) {
            $version = match (true) {
                $name === 'xboard' => (string) config('app.version', ''),
                $name === 'php' => PHP_VERSION,
                str_starts_with($name, 'ext-') => phpversion(substr($name, 4)),
                InstalledVersions::isInstalled($name) => InstalledVersions::getVersion($name),
                default => null,
            };
            $result[] = [
                'name' => $name,
                'constraint' => $constraint,
                'satisfied' => is_string($version) && self::matchesRequirement($version, $constraint),
            ];
        }
        return $result;
    }

    private static function matchesRequirement(string $version, string $constraint): bool
    {
        if ($constraint === '*') {
            return $version !== '';
        }
        if (!preg_match('/\A(>=|<=|>|<|=|\^|~)?\s*(\d+)\.(\d+)(?:\.(\d+))?\z/', $constraint, $parts)) {
            return false;
        }
        $minimum = $parts[2] . '.' . $parts[3] . '.' . ($parts[4] ?? '0');
        $operator = $parts[1] ?: '=';
        if ($operator === '^') {
            $ceiling = match (true) {
                (int) $parts[2] > 0 => ((int) $parts[2] + 1) . '.0.0',
                (int) $parts[3] > 0 => '0.' . ((int) $parts[3] + 1) . '.0',
                default => '0.0.' . ((int) ($parts[4] ?? 0) + 1),
            };
        } elseif ($operator === '~') {
            $ceiling = isset($parts[4])
                ? $parts[2] . '.' . ((int) $parts[3] + 1) . '.0' : ((int) $parts[2] + 1) . '.0.0';
        } else {
            return version_compare($version, $minimum, $operator);
        }
        return version_compare($version, $minimum, '>=') && version_compare($version, $ceiling, '<');
    }

    private function validatedPackage(string $pluginCode): array
    {
        $manifest = $this->manifest($pluginCode);
        $root = $this->getPluginPath($pluginCode);
        $entry = $root . '/Plugin.php';
        if ($manifest === null || !is_file($entry) || is_link($entry)) {
            throw new \RuntimeException('Invalid deployed plugin');
        }

        $count = $size = 0;
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($files as $file) {
            if ($file->isLink() || (!$file->isFile() && !$file->isDir())) {
                throw new \RuntimeException('Plugin files are invalid');
            }
            $size += $file->isFile() ? $file->getSize() : 0;
            if (++$count > 3000 || $size > 64 * 1024 * 1024) {
                throw new \RuntimeException('Plugin files are invalid');
            }
            $relative = substr($file->getPathname(), strlen($root) + 1);
            if ($file->isFile() && str_starts_with($relative, 'resources/assets/')
                && preg_match('/(?:^|[\/.])(?:php\d*|phtml|pht|phar|htaccess|user\.ini)(?:[.\/]|$)/i', $relative)) {
                throw new \RuntimeException('Executable plugin assets cannot be published');
            }
        }

        if (collect($this->dependencies($manifest))->contains('satisfied', false)) {
            throw new \RuntimeException('Plugin dependencies are not satisfied');
        }
        return $manifest;
    }

    /**
     * 加载插件类
     */
    protected function loadPlugin(string $pluginCode): ?AbstractPlugin
    {
        if (isset($this->loadedPlugins[$pluginCode])) {
            return $this->loadedPlugins[$pluginCode];
        }

        $pluginClass = $this->getPluginNamespace($pluginCode) . '\\Plugin';
        $pluginFile = $this->getPluginPath($pluginCode) . '/Plugin.php';
        if ($this->manifest($pluginCode) === null || !is_file($pluginFile) || is_link($pluginFile)) {
            return null;
        }

        if (!class_exists($pluginClass, false)) {
            require_once $pluginFile;
        }
        if (!is_subclass_of($pluginClass, AbstractPlugin::class) || is_subclass_of($pluginClass, PaymentInterface::class)) {
            return null;
        }

        return $this->loadedPlugins[$pluginCode] = new $pluginClass($pluginCode);
    }

    /**
     * 注册插件的服务提供者
     */
    protected function registerServiceProvider(string $pluginCode): void
    {
        $providerClass = $this->getPluginNamespace($pluginCode) . '\\Providers\\PluginServiceProvider';

        if (class_exists($providerClass)) {
            app()->register($providerClass);
        }
    }

    /**
     * 加载插件的路由
     */
    protected function loadRoutes(string $pluginCode): void
    {
        $routesPath = $this->getPluginPath($pluginCode) . '/routes';
        if (File::exists($routesPath)) {
            $webRouteFile = $routesPath . '/web.php';
            $apiRouteFile = $routesPath . '/api.php';
            if (File::exists($webRouteFile)) {
                Route::middleware('web')
                    ->namespace($this->getPluginNamespace($pluginCode) . '\\Controllers')
                    ->group(function () use ($webRouteFile) {
                        require $webRouteFile;
                    });
            }
            if (File::exists($apiRouteFile)) {
                Route::middleware('api')
                    ->namespace($this->getPluginNamespace($pluginCode) . '\\Controllers')
                    ->group(function () use ($apiRouteFile) {
                        require $apiRouteFile;
                    });
            }
        }
    }

    /**
     * 加载插件的视图
     */
    protected function loadViews(string $pluginCode): void
    {
        $viewsPath = $this->getPluginPath($pluginCode) . '/resources/views';
        if (File::exists($viewsPath)) {
            View::addNamespace(Str::studly($pluginCode), $viewsPath);
            return;
        }
    }

    /**
     * 注册插件命令
     */
    protected function registerPluginCommands(string $pluginCode, AbstractPlugin $pluginInstance): void
    {
        try {
            // 调用插件的命令注册方法
            $pluginInstance->registerCommands();
        } catch (\Throwable $error) {
            Log::warning('Plugin command registration failed', ['code' => $pluginCode, 'exception' => $error::class]);
        }
    }

    /**
     * 安装插件
     */
    public function install(string $pluginCode): bool
    {
        $config = $this->validatedPackage($pluginCode);
        if ($this->loadPlugin($pluginCode) === null) {
            throw new \RuntimeException('Plugin entry class is invalid');
        }

        // 检查插件是否已安装
        if (Plugin::where('code', $pluginCode)->exists()) {
            throw new \Exception('Plugin already installed');
        }

        // 运行数据库迁移
        $this->runMigrations(pluginCode: $pluginCode);

        DB::beginTransaction();
        try {
            // 提取配置默认值
            $defaultValues = $this->extractDefaultConfig($config);

            // 创建插件实例
            $plugin = $this->loadPlugin($pluginCode);

            // 注册到数据库
            Plugin::create([
                'code' => $pluginCode,
                'name' => $config['name'],
                'version' => $config['version'],
                'type' => $config['type'] ?? Plugin::TYPE_FEATURE,
                'is_enabled' => false,
                'config' => json_encode($defaultValues),
                'installed_at' => now(),
            ]);

            // 运行插件安装方法
            if (method_exists($plugin, 'install')) {
                $plugin->install();
            }

            // 发布插件资源
            $this->publishAssets($pluginCode);

            DB::commit();
            return true;
        } catch (\Throwable $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            throw $e;
        }
    }

    /**
     * 提取插件默认配置
     */
    protected function extractDefaultConfig(array $config): array
    {
        $defaultValues = [];
        if (isset($config['config']) && is_array($config['config'])) {
            foreach ($config['config'] as $key => $item) {
                if (is_array($item)) {
                    $defaultValues[$key] = $item['default'] ?? null;
                } else {
                    $defaultValues[$key] = $item;
                }
            }
        }
        return $defaultValues;
    }

    /**
     * 运行插件数据库迁移
     */
    protected function runMigrations(string $pluginCode): void
    {
        $migrationsPath = $this->getPluginPath($pluginCode) . '/database/migrations';

        if (is_dir($migrationsPath) && Artisan::call('migrate', [
            '--path' => "plugins/" . Str::studly($pluginCode) . "/database/migrations",
            '--force' => true,
        ]) !== 0) {
            throw new \RuntimeException('Plugin migrations failed');
        }
    }

    /**
     * 回滚插件数据库迁移
     */
    protected function runMigrationsRollback(string $pluginCode): void
    {
        $migrationsPath = $this->getPluginPath($pluginCode) . '/database/migrations';

        if (is_dir($migrationsPath) && Artisan::call('migrate:rollback', [
            '--path' => "plugins/" . Str::studly($pluginCode) . "/database/migrations",
            '--force' => true,
        ]) !== 0) {
            throw new \RuntimeException('Plugin migrations rollback failed');
        }
    }

    /**
     * 发布插件资源
     */
    protected function publishAssets(string $pluginCode): void
    {
        $assetsPath = $this->getPluginPath($pluginCode) . '/resources/assets';
        if (File::exists($assetsPath)) {
            $publishPath = public_path('plugins/' . $pluginCode);
            File::ensureDirectoryExists($publishPath);
            if (!File::copyDirectory($assetsPath, $publishPath)) {
                throw new \RuntimeException('Failed to publish plugin assets');
            }
        }
    }

    /**
     * 验证配置文件
     */
    protected function validateConfig(array $config): bool
    {
        foreach (['name', 'code', 'version', 'description', 'author'] as $field) {
            if (!is_string($config[$field] ?? null) || $config[$field] === '' || strlen($config[$field]) > 4096) {
                return false;
            }
        }
        if (strlen($config['name']) > 255 || strlen($config['code']) > 64 || strlen($config['version']) > 50
            || !preg_match('/\A[a-z][a-z0-9]*(?:_[a-z0-9]+)*\z/', $config['code'])
            || !preg_match('/\A\d+\.\d+\.\d+\z/', $config['version'])
            || !in_array($config['type'] ?? Plugin::TYPE_FEATURE, [Plugin::TYPE_FEATURE, Plugin::TYPE_PAYMENT], true)
            || !is_array($config['config'] ?? []) || !is_array($config['require'] ?? [])) {
            return false;
        }

        foreach (($config['require'] ?? []) as $name => $constraint) {
            if (!is_string($name) || !is_string($constraint) || strlen($name) > 120 || strlen($constraint) > 80) {
                return false;
            }
        }
        return true;
    }

    /**
     * 启用插件
     */
    public function enable(string $pluginCode): bool
    {
        $this->validatedPackage($pluginCode);
        $row = Plugin::query()->where('code', $pluginCode)->firstOrFail();
        abort_unless($row->isFeaturePlugin(), 403);
        if (!isset($this->activePlugins[$pluginCode])) {
            $this->bootPlugin($row);
        }
        $row->is_enabled = true;
        $row->saveOrFail();
        return true;
    }

    private function bootPlugin(Plugin $row): void
    {
        $code = $row->code;
        $manifest = $this->manifest($code);
        $failure = match (true) {
            $manifest === null => 'MANIFEST_UNAVAILABLE',
            $manifest['version'] !== $row->version => 'VERSION_MISMATCH',
            collect($this->dependencies($manifest))->contains('satisfied', false) => 'DEPENDENCIES_UNAVAILABLE',
            default => null,
        };
        if ($failure !== null) {
            $this->runtimeErrors[$code] = $failure;
            throw new \RuntimeException('Plugin cannot initialize');
        }
        $plugin = $this->loadPlugin($code);
        if ($plugin === null) {
            $this->runtimeErrors[$code] = 'ENTRYPOINT_UNAVAILABLE';
            throw new \RuntimeException('Plugin entry class unavailable');
        }

        $values = $row->config ? json_decode($row->config, true, 16, JSON_THROW_ON_ERROR) : [];
        $plugin->setConfig($this->castConfigValuesByType($code, $values));
        HookManager::registerAtomically(function () use ($code, $plugin): void {
            $this->registerServiceProvider($code);
            $this->loadViews($code);
            $plugin->boot();
            $this->loadRoutes($code);
            $this->registerPluginCommands($code, $plugin);
        });
        $this->activePlugins[$code] = $plugin;
        unset($this->runtimeErrors[$code]);
    }

    /**
     * 禁用插件
     */
    public function disable(string $pluginCode): bool
    {
        $row = Plugin::query()->where('code', $pluginCode)->firstOrFail();
        if ($row->is_enabled && isset($this->activePlugins[$pluginCode])) {
            $this->activePlugins[$pluginCode]->cleanup();
        }
        $row->is_enabled = false;
        $row->saveOrFail();
        unset($this->activePlugins[$pluginCode]);

        return true;
    }

    /**
     * 卸载插件
     */
    public function uninstall(string $pluginCode): bool
    {
        $this->validatedPackage($pluginCode);
        $this->disable($pluginCode);
        $this->runMigrationsRollback($pluginCode);
        Plugin::query()->where('code', $pluginCode)->delete();

        return true;
    }

    /**
     * 升级插件
     *
     * @param string $pluginCode
     * @return bool
     * @throws \Exception
     */
    public function update(string $pluginCode): bool
    {
        $dbPlugin = Plugin::where('code', $pluginCode)->first();
        if (!$dbPlugin) {
            throw new \Exception('Plugin not installed: ' . $pluginCode);
        }
        abort_unless($dbPlugin->isFeaturePlugin(), 403);

        $config = $this->validatedPackage($pluginCode);
        $wasEnabled = (bool) $dbPlugin->is_enabled;

        $newVersion = $config['version'];
        $oldVersion = $dbPlugin->version;

        if (version_compare($newVersion, $oldVersion, '<=')) {
            throw new \Exception('Plugin is already up to date');
        }

        $this->disable($pluginCode);
        $this->runMigrations($pluginCode);

        $plugin = $this->loadPlugin($pluginCode);
        if ($plugin === null) {
            throw new \RuntimeException('Plugin entry class unavailable');
        }
        $values = $dbPlugin->config ? json_decode($dbPlugin->config, true, 16, JSON_THROW_ON_ERROR) : [];
        $plugin->setConfig($this->castConfigValuesByType($pluginCode, $values));
        $plugin->update($oldVersion, $newVersion);

        $dbPlugin->version = $newVersion;
        $dbPlugin->saveOrFail();

        if ($wasEnabled) {
            $this->enable($pluginCode);
        }

        return true;
    }

    /**
     * Initializes all enabled plugins from the database.
     * This method ensures that plugins are loaded, and their routes, views,
     * and service providers are registered only once per request cycle.
     */
    public function initializeEnabledPlugins(): void
    {
        if ($this->pluginsInitialized) {
            return;
        }
        $this->pluginsInitialized = true;
        if (!Schema::hasTable((new Plugin())->getTable())) {
            return;
        }

        foreach (Plugin::byType(Plugin::TYPE_FEATURE)->where('is_enabled', true)->get() as $row) {
            try {
                if (!isset($this->activePlugins[$row->code])) {
                    $this->bootPlugin($row);
                }
            } catch (\Throwable $error) {
                $this->runtimeErrors[$row->code] ??= 'BOOT_FAILED';
                Log::warning('Plugin boot failed', ['code' => $row->code, 'exception' => $error::class]);
            }
        }
    }

    /**
     * Register scheduled tasks for all enabled plugins.
     * Called from Console Kernel. Only loads main plugin class and config for scheduling.
     * Avoids full HTTP/plugin boot overhead.
     *
     * @param \Illuminate\Console\Scheduling\Schedule $schedule
     */
    public function registerPluginSchedules(Schedule $schedule): void
    {
        Plugin::byType(Plugin::TYPE_FEATURE)->where('is_enabled', true)
            ->get()
            ->each(function ($dbPlugin) use ($schedule) {
                try {
                    $manifest = $this->manifest($dbPlugin->code);
                    if ($manifest === null || $manifest['version'] !== $dbPlugin->version
                        || collect($this->dependencies($manifest))->contains('satisfied', false)) {
                        return;
                    }
                    $pluginInstance = $this->loadPlugin($dbPlugin->code);
                    if ($pluginInstance === null) {
                        return;
                    }
                    $values = $dbPlugin->config ? json_decode($dbPlugin->config, true, 16, JSON_THROW_ON_ERROR) : [];
                    $pluginInstance->setConfig($this->castConfigValuesByType($dbPlugin->code, $values));
                    $pluginInstance->schedule($schedule);
                } catch (\Throwable $error) {
                    Log::warning('Plugin schedule registration failed', [
                        'code' => $dbPlugin->code,
                        'exception' => $error::class,
                    ]);
                }
            });
    }

    /**
     * Get all enabled plugin instances.
     *
     * This method ensures that all enabled plugins are initialized and then returns them.
     * It's the central point for accessing active plugins.
     *
     * @return array<AbstractPlugin>
     */
    public function getEnabledPlugins(): array
    {
        $this->initializeEnabledPlugins();

        $enabledPluginCodes = Plugin::where('is_enabled', true)
            ->pluck('code')
            ->all();

        return array_intersect_key($this->activePlugins, array_flip($enabledPluginCodes));
    }

    /**
     * Get enabled plugins by type
     */
    public function getEnabledPluginsByType(string $type): array
    {
        $this->initializeEnabledPlugins();

        $enabledPluginCodes = Plugin::where('is_enabled', true)
            ->byType($type)
            ->pluck('code')
            ->all();

        return array_intersect_key($this->activePlugins, array_flip($enabledPluginCodes));
    }

    /**
     * Get enabled payment plugins
     */
    public function getEnabledPaymentPlugins(): array
    {
        return $this->getEnabledPluginsByType('payment');
    }

    /**
     * install default plugins
     */
    public static function installDefaultPlugins(): void
    {
        foreach (Plugin::PROTECTED_PLUGINS as $pluginCode) {
            if (!Plugin::where('code', $pluginCode)->exists()) {
                $pluginManager = app(self::class);
                $pluginManager->install($pluginCode);
                $pluginManager->enable($pluginCode);
                Log::info("Installed and enabled default plugin: {$pluginCode}");
            }
        }
    }

    /**
     * 根据 config.json 的类型信息对配置值进行类型转换（仅处理 type=json 键）。
     */
    protected function castConfigValuesByType(string $pluginCode, array $values): array
    {
        $types = $this->getConfigTypes($pluginCode);
        foreach ($values as $key => $value) {
            $type = $types[$key] ?? null;

            if ($type === 'json') {
                if (is_array($value)) {
                    continue;
                }
                
                if (is_string($value) && $value !== '') {
                    $decoded = json_decode($value, true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        $values[$key] = $decoded;
                    }
                }
            }
        }
        return $values;
    }

    /**
     * 读取并缓存插件 config.json 中的键类型映射。
     */
    protected function getConfigTypes(string $pluginCode): array
    {
        if (isset($this->configTypesCache[$pluginCode])) {
            return $this->configTypesCache[$pluginCode];
        }
        $types = [];
        if ($config = $this->manifest($pluginCode)) {
            $fields = $config['config'] ?? [];
            foreach ($fields as $key => $meta) {
                $types[$key] = is_array($meta) ? ($meta['type'] ?? 'string') : 'string';
            }
        }
        $this->configTypesCache[$pluginCode] = $types;
        return $types;
    }
}
