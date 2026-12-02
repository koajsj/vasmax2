<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_vasmax_node_device_apply', function (Blueprint $table): void {
            $table->unsignedBigInteger('server_id');
            $table->char('device_id', 32);
            $table->char('operation_id', 64);
            $table->char('desired_version', 64);
            $table->boolean('desired_enabled');
            $table->unsignedInteger('credential_version')->nullable();
            $table->string('status', 16)->default('pending');
            $table->unsignedBigInteger('offered_at');
            $table->unsignedBigInteger('applied_at')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->primary(['server_id', 'device_id']);
            $table->index(['server_id', 'desired_version']);
        });
        Schema::create('v2_vasmax_node_account_apply', function (Blueprint $table): void {
            $table->unsignedBigInteger('server_id');
            $table->unsignedInteger('user_id');
            $table->char('operation_id', 64);
            $table->char('desired_version', 64);
            $table->boolean('desired_enabled');
            $table->string('status', 16);
            $table->unsignedBigInteger('applied_at')->nullable();
            $table->primary(['server_id', 'user_id']);
            $table->index(['user_id', 'server_id'], 'vasmax_account_apply_user_idx');
            $table->index(['server_id', 'desired_version'], 'vasmax_account_apply_version_idx');
        });
        Schema::create('v2_vasmax_node_apply_state', function (Blueprint $table): void {
            $table->unsignedBigInteger('server_id')->primary();
            $table->char('offered_version', 64)->nullable();
            $table->char('applied_version', 64)->nullable();
            $table->unsignedBigInteger('offered_at')->nullable();
            $table->unsignedBigInteger('applied_at')->nullable();
            $table->string('status', 16)->default('pending');
            $table->string('error_code', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_vasmax_node_account_apply');
        Schema::dropIfExists('v2_vasmax_node_device_apply');
        Schema::dropIfExists('v2_vasmax_node_apply_state');
    }
};
