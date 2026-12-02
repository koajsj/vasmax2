<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_vasmax_access_events', function (Blueprint $table): void {
            $table->string('attribution_status', 32)->default('user_node_reported');
            $table->string('confidence', 24)->default('node_reported');
            $table->index(['server_id', 'device_id', 'recorded_at'], 'vasmax_access_device_time');
        });
    }

    public function down(): void
    {
        Schema::table('v2_vasmax_access_events', function (Blueprint $table): void {
            $table->dropIndex('vasmax_access_device_time');
            $table->dropColumn(['attribution_status', 'confidence']);
        });
    }
};
