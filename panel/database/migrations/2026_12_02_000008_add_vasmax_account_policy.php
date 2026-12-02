<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_user', function (Blueprint $table): void {
            $table->json('allowed_protocols')->nullable();
            $table->json('allowed_node_ids')->nullable();
            $table->unsignedInteger('connection_limit')->nullable();
        });

        Schema::table('v2_vasmax_traffic_events', function (Blueprint $table): void {
            $table->index('collected_at', 'vasmax_traffic_collected_idx');
        });
    }

    public function down(): void
    {
        Schema::table('v2_vasmax_traffic_events', function (Blueprint $table): void {
            $table->dropIndex('vasmax_traffic_collected_idx');
        });
        Schema::table('v2_user', function (Blueprint $table): void {
            $table->dropColumn(['allowed_protocols', 'allowed_node_ids', 'connection_limit']);
        });
    }
};
