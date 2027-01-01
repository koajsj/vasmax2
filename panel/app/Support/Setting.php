<?php

namespace App\Support;

use App\Models\Setting as SettingModel;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Contracts\Cache\Repository;

class Setting
{
    const CACHE_KEY = 'admin_settings_v2';

    private Repository $cache;
    private ?array $loadedSettings = null; // 请求内缓存
    private bool $loadFailed = false;

    public function __construct()
    {
        $this->cache = Cache::store('redis');
    }

    /**
     * 获取配置.
     */
    public function get(string $key, mixed $default = null): mixed
    {
        $this->load();
        return Arr::get($this->loadedSettings, strtolower($key), $default);
    }

    /**
     * 设置配置信息.
     */
    public function set(string $key, mixed $value = null): bool
    {
        return $this->save([$key => $value]);
    }

    /**
     * 保存配置到数据库.
     */
    public function save(array $settings): bool
    {
        DB::transaction(function () use ($settings): void {
            foreach ($settings as $key => $value) {
                SettingModel::createOrUpdate(strtolower($key), $value);
            }
            DB::afterCommit(fn () => $this->flush());
        }, 3);
        return true;
    }

    /**
     * 删除配置信息
     */
    public function remove(string $key): bool
    {
        SettingModel::where('name', strtolower($key))->delete();
        DB::afterCommit(fn () => $this->flush());
        return true;
    }

    /**
     * 更新单个设置项
     */
    public function update(string $key, $value): bool
    {
        return $this->set($key, $value);
    }
    
    /**
     * 批量获取配置项
     */
    public function getBatch(array $keys): array
    {
        $this->load();
        $result = [];
        
        foreach ($keys as $index => $item) {
            $isNumericIndex = is_numeric($index);
            $key = strtolower($isNumericIndex ? $item : $index);
            $default = $isNumericIndex ? config('v2board.' . $item) : (config('v2board.' . $key) ?? $item);
            
            $result[$isNumericIndex ? $item : $index] = Arr::get($this->loadedSettings, $key, $default);
        }
        
        return $result;
    }
    
    /**
     * 将所有设置转换为数组
     */
    public function toArray(): array
    {
        $this->load();
        return $this->loadedSettings;
    }

    public function requireAvailable(): void
    {
        $this->load();
        abort_if($this->loadFailed, 503, '安全配置暂不可用，请稍后重试。');
    }

    /**
     * 加载配置到请求内缓存
     */
    private function load(): void
    {
        if ($this->loadedSettings !== null) {
            return;
        }

        try {
            $settings = $this->cache->rememberForever(self::CACHE_KEY, function (): array {
                return array_change_key_case(
                    SettingModel::query()->toBase()->pluck('value', 'name')->toArray(),
                    CASE_LOWER
                );
            });
            
            // 处理JSON格式的值
            foreach ($settings as $key => $value) {
                if (is_string($value) && in_array($key, SettingModel::SECRET_NAMES, true)) {
                    $settings[$key] = SettingModel::openSecret($value);
                } elseif (is_string($value)) {
                    $decoded = json_decode($value, true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        $settings[$key] = $decoded;
                    }
                }
            }
            
            $this->loadedSettings = $settings;
        } catch (\Illuminate\Contracts\Encryption\DecryptException $error) {
            throw $error;
        } catch (\Throwable) {
            // Installation may read defaults before the settings table exists.
            $this->loadFailed = true;
            $this->loadedSettings = [];
        }
    }

    /**
     * 清空缓存
     */
    public function flush(): void
    {
        $this->loadedSettings = null;
        $this->loadFailed = false;
        $this->cache->forget(self::CACHE_KEY);
    }
}
