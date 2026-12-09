<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_vasmax_flow_closed_ids', function (Blueprint $table): void {
            $table->unsignedBigInteger('journal_row_id');
            $table->uuid('connection_id');
            $table->primary(['journal_row_id', 'connection_id'], 'vasmax_flow_closed_identity');
        });
        Schema::create('v2_vasmax_flow_activity', function (Blueprint $table): void {
            $table->unsignedInteger('user_id');
            $table->string('device_id', 32);
            $table->unsignedBigInteger('last_observed_at');
            $table->primary(['user_id', 'device_id'], 'vasmax_flow_activity_identity');
        });
        Schema::table('v2_vasmax_flow_connections', function (Blueprint $table): void {
            $table->index(['status', 'ended_at'], 'vasmax_flow_connection_expiry');
        });
        Schema::table('v2_vasmax_flow_device_periods', function (Blueprint $table): void {
            $table->index('period', 'vasmax_flow_device_period_expiry');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Restore a compatible backup to downgrade after flow history compaction.');
    }
};
