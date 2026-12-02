<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class Setting extends Model
{
    public const SECRET_NAMES = [
        'server_token', 'email_password', 'telegram_bot_token', 'recaptcha_key',
        'recaptcha_v3_secret_key', 'turnstile_secret_key',
    ];

    private const ENCRYPTED = 'enc:v1:';

    protected $table = 'v2_settings';
    protected $guarded = [];
    protected $casts = [
        'name' => 'string',
        'value' => 'string',
    ];

    /**
     * 获取实际内容值
     */
    public function getContentValue()
    {
        $rawValue = $this->attributes['value'] ?? null;
        
        if ($rawValue === null) {
            return null;
        }

        if (in_array(strtolower((string) ($this->attributes['name'] ?? '')), self::SECRET_NAMES, true)) {
            return self::openSecret($rawValue);
        }

        // 如果已经是数组，直接返回
        if (is_array($rawValue)) {
            return $rawValue;
        }

        // 如果是数字字符串，返回原值
        if (is_numeric($rawValue) && !preg_match('/[^\d.]/', $rawValue)) {
            return $rawValue;
        }

        // 尝试解析 JSON
        if (is_string($rawValue)) {
            $decodedValue = json_decode($rawValue, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                return $decodedValue;
            }
        }

        return $rawValue;
    }

    /**
     * 兼容性：保持原有的 value 访问器
     */
    public function getValueAttribute($value)
    {
        return $this->getContentValue();
    }

    public static function sealSecret(string $value): string
    {
        return self::ENCRYPTED . Crypt::encryptString($value);
    }

    public static function isSealed(string $value): bool
    {
        return str_starts_with($value, self::ENCRYPTED);
    }

    public static function openSecret(string $value): string
    {
        return self::isSealed($value) ? Crypt::decryptString(substr($value, strlen(self::ENCRYPTED))) : $value;
    }

    public function setValueAttribute($value): void
    {
        $name = strtolower((string) ($this->attributes['name'] ?? ''));
        $this->attributes['value'] = $value !== null && in_array($name, self::SECRET_NAMES, true)
            ? self::sealSecret((string) $value) : $value;
    }

    /**
     * 创建或更新设置项
     */
    public static function createOrUpdate(string $name, $value): self
    {
        $processedValue = is_array($value) ? json_encode($value) : $value;
        
        return self::updateOrCreate(
            ['name' => $name],
            ['value' => $processedValue]
        );
    }
}
