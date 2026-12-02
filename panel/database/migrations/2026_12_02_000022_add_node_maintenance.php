<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_vasmax_flow_connections', fn (Blueprint $table) =>
            $table->index(['user_id', 'device_id', 'last_observed_at'], 'vasmax_flow_device_last_observed'));
        Schema::table('v2_server', function (Blueprint $table): void {
            $table->unsignedBigInteger('vasmax_drained_at')->nullable();
            $table->uuid('vasmax_maintenance_operation')->nullable();
            $table->unsignedBigInteger('vasmax_maintenance_applied_at')->nullable();
            $table->string('vasmax_maintenance_error', 32)->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('v2_server')->whereNotNull('vasmax_drained_at')->exists()) {
            throw new RuntimeException('Bring drained nodes back into service before rolling back node maintenance.');
        }
        Schema::table('v2_vasmax_flow_connections',
            fn (Blueprint $table) => $table->dropIndex('vasmax_flow_device_last_observed'));
        Schema::table('v2_server', fn (Blueprint $table) => $table->dropColumn([
            'vasmax_drained_at', 'vasmax_maintenance_operation', 'vasmax_maintenance_applied_at', 'vasmax_maintenance_error',
        ]));
    }
};
