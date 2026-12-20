<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Pagination\LengthAwarePaginator;

class Notice extends Model
{
    protected $table = 'v2_notice';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'tags' => 'array',
        'show' => 'boolean',
    ];

    public static function publishedPage(int $current): LengthAwarePaginator
    {
        return self::where('show', true)->orderBy('sort')->orderByDesc('id')
            ->paginate(5, ['*'], 'current', $current);
    }
}
