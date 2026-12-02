<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class VasmaXAccessEvent extends Model
{
    public const MAX_FUTURE_SECONDS = 300;

    protected $table = 'v2_vasmax_access_events';
    public $timestamps = false;

    protected $casts = [
        'server_id' => 'integer',
        'user_id' => 'integer',
        'recorded_at' => 'integer',
        'target_port' => 'integer',
        'upload_bytes' => 'integer',
        'download_bytes' => 'integer',
    ];

    public static function retentionSeconds(): int
    {
        return max(1, min(365, (int) admin_setting('vasmax_audit_retention_days', config('vasmax.audit_retention_days', 30)))) * 86400;
    }
}
