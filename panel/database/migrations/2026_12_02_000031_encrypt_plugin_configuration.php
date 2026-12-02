<?php

use App\Models\Plugin;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::table('v2_plugins')->whereNotNull('config')->select('id')->chunkById(100, function ($plugins): void {
            DB::transaction(function () use ($plugins): void {
                $rows = DB::table('v2_plugins')->whereIn('id', $plugins->pluck('id'))->lockForUpdate()->get(['id', 'config']);
                foreach ($rows as $row) {
                    if ($row->config !== null && !Plugin::isEncryptedConfig(json_decode($row->config, true, flags: JSON_THROW_ON_ERROR))) {
                        DB::table('v2_plugins')->where('id', $row->id)->update(['config' => Plugin::encryptConfig($row->config)]);
                    }
                }
            });
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Restore the coordinated pre-upgrade database and key backup to roll back encrypted plugin settings.');
    }
};
