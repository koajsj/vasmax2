<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::transaction(function (): void {
            $rows = DB::table('v2_settings')->whereIn('name', Setting::SECRET_NAMES)
                ->whereNotNull('value')->lockForUpdate()->get(['name', 'value']);
            foreach ($rows as $row) {
                if (!Setting::isSealed($row->value)) {
                    DB::table('v2_settings')->where('name', $row->name)
                        ->update(['value' => Setting::sealSecret($row->value)]);
                }
            }
        });
        Cache::store('redis')->forget('admin_settings');
        Cache::store('redis')->forget(\App\Support\Setting::CACHE_KEY);
    }

    public function down(): void
    {
        throw new RuntimeException('Restore the coordinated pre-upgrade database and key backup to roll back encrypted settings.');
    }
};
