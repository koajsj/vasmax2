<?php

namespace App\Services\Plugin;

use App\Exceptions\ApiException;
use App\Models\Plugin;
use Illuminate\Support\Facades\DB;

class PluginConfigService
{
    private const TYPES = ['string', 'text', 'boolean', 'integer', 'number', 'select', 'json', 'password', 'secret'];

    public function __construct(private readonly PluginManager $pluginManager)
    {
    }

    public function getConfig(string $pluginCode): array
    {
        $schema = $this->getDefaultConfig($pluginCode);
        $saved = $this->getDbConfig($pluginCode);
        $result = [];

        foreach ($schema as $key => $field) {
            $type = $field['type'] ?? 'string';
            $sensitive = self::isSensitive($key, $field);
            $value = array_key_exists($key, $saved) ? $saved[$key] : ($field['default'] ?? null);

            $result[$key] = [
                'type' => $type,
                'label' => (string) ($field['label'] ?? $key),
                'description' => (string) ($field['description'] ?? ''),
                'value' => $sensitive ? null : $value,
                'options' => !$sensitive && $type === 'select' ? ($field['options'] ?? []) : [],
                'sensitive' => $sensitive,
                'configured' => $value !== null && $value !== '',
            ];
        }

        return $result;
    }

    public function updateConfig(string $pluginCode, #[\SensitiveParameter] array $config): bool
    {
        $schema = $this->getDefaultConfig($pluginCode);
        return DB::transaction(function () use ($pluginCode, $config, $schema): bool {
            $plugin = Plugin::where('code', $pluginCode)->lockForUpdate()->firstOrFail();
            $values = self::values($plugin);
            foreach ($config as $key => $value) {
                if (!isset($schema[$key])) {
                    throw new ApiException('插件配置字段无效', 422);
                }
                if (self::isSensitive($key, $schema[$key]) && ($value === null || $value === '')) {
                    continue;
                }
                $values[$key] = self::validateValue($schema[$key], $value);
            }

            $plugin->config = json_encode($values, JSON_THROW_ON_ERROR);
            return $plugin->saveOrFail();
        });
    }

    private static function isSensitive(string $key, array $field): bool
    {
        return in_array($field['type'] ?? '', ['password', 'secret', 'json'], true)
            || (bool) ($field['sensitive'] ?? false)
            || (bool) preg_match('/password|passwd|secret|token|private|credential|key|signature/i', $key);
    }

    private static function validateValue(array $field, #[\SensitiveParameter] mixed $value): mixed
    {
        $type = $field['type'] ?? 'string';
        if ($type === 'json' && is_string($value) && strlen($value) <= 16384) {
            $value = json_decode($value, true, 16);
        }

        $valid = match ($type) {
            'boolean' => is_bool($value),
            'integer' => is_int($value),
            'number' => (is_int($value) || is_float($value)) && is_finite($value),
            'json' => is_array($value) && strlen(json_encode($value, JSON_THROW_ON_ERROR, 16)) <= 16384,
            'select' => is_scalar($value) && collect($field['options'] ?? [])->contains(
                fn ($option) => (is_array($option) ? ($option['value'] ?? null) : $option) === $value),
            default => $value === null || (is_string($value) && strlen($value) <= 16384),
        };
        if (!$valid) {
            throw new ApiException('插件配置值无效', 422);
        }

        return $value;
    }

    private function getDefaultConfig(string $pluginCode): array
    {
        $manifest = $this->pluginManager->manifest($pluginCode);
        $fields = $manifest['config'] ?? [];
        return array_filter($fields, fn ($field, $key) => is_string($key)
            && preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]{0,63}\z/', $key)
            && is_array($field) && in_array($field['type'] ?? 'string', self::TYPES, true), ARRAY_FILTER_USE_BOTH);
    }

    public function getDbConfig(string $pluginCode): array
    {
        return self::values(Plugin::where('code', $pluginCode)->first());
    }

    private static function values(?Plugin $plugin): array
    {
        $raw = $plugin?->config;
        $values = $raw === null ? [] : json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        return is_array($values) ? $values : [];
    }
}
