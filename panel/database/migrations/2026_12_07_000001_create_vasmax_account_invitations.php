<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_vasmax_account_invitations', function (Blueprint $table): void {
            $table->id();
            $table->char('code_hash', 64)->unique();
            $table->unsignedBigInteger('admin_id');
            $table->unsignedBigInteger('plan_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('created_at');
            $table->unsignedBigInteger('expires_at');
            $table->unsignedBigInteger('consumed_at')->nullable();
            $table->unsignedBigInteger('revoked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_vasmax_account_invitations');
    }
};
