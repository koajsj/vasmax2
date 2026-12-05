<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Stat extends Model
{
    protected $table = 'v2_stat';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];

    // Required by the historical schema when inserting new operational rows.
    protected $attributes = [
        'order_count' => 0,
        'order_total' => 0,
        'commission_count' => 0,
        'commission_total' => 0,
        'paid_count' => 0,
        'paid_total' => 0,
        'invite_count' => 0,
    ];
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp'
    ];
}
