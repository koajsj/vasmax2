<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('v2_vasmax_access_events', function (Blueprint $table) {
            $table->id();
            // Historical access events retain their original IDs after an account or node is removed.
            $table->unsignedBigInteger('server_id');
            $table->unsignedInteger('user_id');
            $table->char('event_id', 64);
            $table->unsignedBigInteger('recorded_at');
            $table->string('domain', 253)->nullable();
            $table->string('target_ip', 45)->nullable();
            $table->unsignedInteger('target_port');
            $table->string('network', 3);
            $table->string('source', 24);
            $table->string('measurement_status', 24);
            $table->unsignedBigInteger('upload_bytes')->nullable();
            $table->unsignedBigInteger('download_bytes')->nullable();
            $table->char('device_id', 32)->nullable();

            $table->unique(['server_id', 'event_id'], 'vasmax_access_event_key');
            $table->index(['recorded_at', 'id'], 'vasmax_access_event_retention');
            $table->index(['server_id', 'recorded_at', 'id'], 'vasmax_access_event_node_time');
            $table->index(['server_id', 'user_id', 'recorded_at', 'id'], 'vasmax_access_event_user_time');
            $table->index(['server_id', 'domain', 'recorded_at', 'id'], 'vasmax_access_event_domain_time');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_vasmax_access_events');
    }
};
