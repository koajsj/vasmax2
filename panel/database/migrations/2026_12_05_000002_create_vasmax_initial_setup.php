<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('v2_vasmax_initial_setup', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('server_id');
            $table->unsignedBigInteger('plan_id');
            $table->char('code_hash', 64)->nullable();
            $table->unsignedBigInteger('expires_at')->nullable();
            $table->unsignedBigInteger('admin_id')->nullable();
            $table->unsignedBigInteger('token_id')->nullable();
            $table->ipAddress('source_ip')->nullable();
            $table->unsignedBigInteger('completed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_vasmax_initial_setup');
    }
};
