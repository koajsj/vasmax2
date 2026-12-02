<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_vasmax_live_connections', function (Blueprint $table): void {
            $table->foreignId('server_id')->primary()->constrained('v2_vasmax_node_credentials', 'server_id')->cascadeOnDelete();
            $table->uuid('key_id');
            $table->boolean('available');
            $table->unsignedInteger('connection_count');
            $table->json('connections');
            $table->unsignedBigInteger('reported_at')->index();
        });

        Schema::create('v2_vasmax_disconnects', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('request_id');
            $table->foreignId('server_id')->constrained('v2_vasmax_node_credentials', 'server_id')->cascadeOnDelete();
            $table->uuid('key_id');
            $table->unsignedBigInteger('admin_id');
            $table->string('scope', 12);
            $table->unsignedBigInteger('user_id');
            $table->char('device_id', 32)->nullable();
            $table->uuid('connection_id')->nullable();
            $table->string('status', 20);
            $table->unsignedBigInteger('expires_at')->index();
            $table->unsignedBigInteger('finished_at')->nullable();
            $table->unsignedInteger('matched')->nullable();
            $table->unsignedInteger('confirmed')->nullable();
            $table->unsignedInteger('remaining')->nullable();
            $table->index(['server_id', 'key_id', 'status'], 'vasmax_disconnect_pending_idx');
            $table->index(['request_id', 'admin_id'], 'vasmax_disconnect_admin_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_vasmax_disconnects');
        Schema::dropIfExists('v2_vasmax_live_connections');
    }
};
