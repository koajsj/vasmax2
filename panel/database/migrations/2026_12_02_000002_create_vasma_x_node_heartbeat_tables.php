<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('v2_vasmax_node_credentials', function (Blueprint $table) {
            $table->foreignId('server_id')->primary()->constrained('v2_server')->cascadeOnDelete();
            $table->uuid('key_id')->unique();
            $table->text('secret')->nullable();
            $table->unsignedBigInteger('revoked_at')->nullable();
            $table->unsignedBigInteger('last_seen_at')->nullable();
            $table->json('capabilities')->nullable();
        });

        Schema::create('v2_vasmax_node_nonces', function (Blueprint $table) {
            $table->foreignId('server_id')->constrained('v2_vasmax_node_credentials', 'server_id')->cascadeOnDelete();
            $table->char('nonce', 32);
            $table->unsignedBigInteger('expires_at');
            $table->primary(['server_id', 'nonce']);
            $table->index(['server_id', 'expires_at'], 'vasmax_node_nonce_expiry');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_vasmax_node_nonces');
        Schema::dropIfExists('v2_vasmax_node_credentials');
    }
};
