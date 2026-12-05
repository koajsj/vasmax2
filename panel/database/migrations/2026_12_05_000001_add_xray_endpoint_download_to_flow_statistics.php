<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const TABLES = ['v2_vasmax_flow_device_periods', 'v2_vasmax_flow_domain_days'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            if (!Schema::hasColumn($name, 'xray_endpoint_download_bytes')) {
                Schema::table($name, function (Blueprint $table): void {
                    $table->unsignedBigInteger('xray_endpoint_download_bytes')->default(0);
                });
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            if (Schema::hasColumn($name, 'xray_endpoint_download_bytes')) {
                Schema::table($name, function (Blueprint $table): void {
                    $table->dropColumn('xray_endpoint_download_bytes');
                });
            }
        }
    }
};
