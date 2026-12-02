<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('v2_vasmax_devices', function (Blueprint $table): void {
            $table->char('id', 32)->primary();
            $table->integer('user_id');
            $table->foreign('user_id')->references('id')->on('v2_user')->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('type', 32);
            $table->text('credential_uuid')->nullable();
            $table->unsignedInteger('credential_version')->default(1);
            $table->char('create_key_hash', 64);
            $table->char('create_payload_hash', 64);
            $table->unsignedBigInteger('created_at');
            $table->unsignedBigInteger('revoked_at')->nullable();
            $table->unsignedBigInteger('deleted_at')->nullable();
            $table->unique(['user_id', 'create_key_hash'], 'vasmax_devices_create_key_unique');
            $table->index(['user_id', 'deleted_at', 'revoked_at'], 'vasmax_devices_status_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_vasmax_devices');
    }
};
