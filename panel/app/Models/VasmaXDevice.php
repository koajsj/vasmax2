<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class VasmaXDevice extends Model
{
    protected $table = 'v2_vasmax_devices';
    protected $keyType = 'string';
    public $incrementing = false;
    public $timestamps = false;

    protected $fillable = ['upload_mbps', 'download_mbps', 'total_mbps'];
    protected $hidden = ['credential_uuid', 'create_key_hash', 'create_payload_hash'];

    protected $casts = [
        'user_id' => 'integer',
        'credential_uuid' => 'encrypted',
        'credential_version' => 'integer',
        'created_at' => 'integer',
        'revoked_at' => 'integer',
        'deleted_at' => 'integer',
        'upload_mbps' => 'integer',
        'download_mbps' => 'integer',
        'total_mbps' => 'integer',
    ];

    public function registryData(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'type' => $this->type,
            'status' => match (true) {
                $this->deleted_at !== null => 'deleted',
                $this->revoked_at !== null => 'disabled',
                default => 'enabled',
            },
            'created_at' => $this->created_at,
            'revoked_at' => $this->revoked_at,
            'deleted_at' => $this->deleted_at,
            'credential_version' => $this->credential_version,
            'node_sync_status' => 'unavailable',
            'node_sync_confirmed' => false,
        ];
    }
}
