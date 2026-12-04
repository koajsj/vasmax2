<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

class Payment extends Model
{
    protected $table = 'v2_payment';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    private const ENCRYPTED_PREFIX = 'enc:v1:';

    protected $hidden = ['config', 'uuid', 'notify_domain'];
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'enable' => 'boolean'
    ];
    public function getConfigAttribute(?string $value): array
    {
        return self::decodeConfig($value);
    }

    public function setConfigAttribute(#[\SensitiveParameter] array $config): void
    {
        $this->attributes['config'] = self::encryptConfig($config);
    }

    public static function isEncrypted(string $value): bool
    {
        return str_starts_with($value, self::ENCRYPTED_PREFIX);
    }

    public static function decodeConfig(#[\SensitiveParameter] ?string $value): array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (self::isEncrypted($value)) {
            $value = Crypt::decryptString(substr($value, strlen(self::ENCRYPTED_PREFIX)));
        }
        $decoded = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
        if (is_string($decoded)) {
            $decoded = json_decode($decoded, true, flags: JSON_THROW_ON_ERROR);
        }
        if ($decoded === null) {
            return [];
        }
        if (!is_array($decoded)) {
            throw new \UnexpectedValueException('Invalid payment configuration');
        }
        return $decoded;
    }

    public static function encryptConfig(#[\SensitiveParameter] array $config): string
    {
        return self::ENCRYPTED_PREFIX . Crypt::encryptString(json_encode($config, JSON_THROW_ON_ERROR));
    }
}
