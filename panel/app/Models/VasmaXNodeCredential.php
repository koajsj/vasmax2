<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class VasmaXNodeCredential extends Model
{
    protected $table = 'v2_vasmax_node_credentials';
    protected $primaryKey = 'server_id';
    public $incrementing = false;
    public $timestamps = false;

    protected $hidden = ['secret'];

    protected $casts = [
        'secret' => 'encrypted',
        'revoked_at' => 'integer',
        'last_seen_at' => 'integer',
        'capabilities' => 'array',
    ];
}
