<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

class SubscribeTemplate extends Model
{
    protected $table = 'v2_subscribe_templates';
    protected $guarded = [];
    protected $casts = [
        'name' => 'string',
        'content' => 'string',
    ];

    private static string $cachePrefix = 'subscribe_template:';

    public static function getContent(string $name): ?string
    {
        $cacheKey = self::$cachePrefix . $name;

        return Cache::store('redis')->remember($cacheKey, 3600, function () use ($name) {
            $content = self::where('name', $name)->value('content');
            if ($content !== null && trim($content) !== '') {
                return $content;
            }

            $file = match ($name) {
                'clash', 'clashmeta', 'stash' => 'default.clash.yaml',
                'singbox' => 'default.sing-box.json',
                'surge' => 'default.surge.conf',
                'surfboard' => 'default.surfboard.conf',
                default => null,
            };

            return $file === null ? null : File::get(resource_path('rules/' . $file));
        });
    }

    public static function setContent(string $name, ?string $content, bool $invalidateCache = true): void
    {
        self::updateOrCreate(
            ['name' => $name],
            ['content' => $content]
        );
        if ($invalidateCache) {
            self::flushCache($name);
        }
    }

    public static function getAllContents(): array
    {
        return self::pluck('content', 'name')->toArray();
    }

    public static function flushCache(string $name): void
    {
        Cache::store('redis')->forget(self::$cachePrefix . $name);
    }
}
