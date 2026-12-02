<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_user', function (Blueprint $table) {
            $table->string('email', 64)->nullable()->change();
            $table->string('password', 255)->change();
            $table->string('username', 64)->nullable()->unique();
            $table->unsignedInteger('password_changed_at')->nullable();
            $table->unsignedInteger('subscription_updated_at')->nullable();
            $table->unsignedInteger('web_session_version')->default(0);
            $table->boolean('must_change_password')->default(false);
            $table->unsignedInteger('suspended_at')->nullable();
            $table->unsignedInteger('closed_at')->nullable();
            $table->unsignedInteger('upload_mbps')->nullable();
            $table->unsignedInteger('download_mbps')->nullable();
        });

        Schema::create('v2_account_security_event', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('user_id')->index();
            $table->unsignedInteger('actor_id')->nullable()->index();
            $table->string('action', 48);
            $table->string('reason', 512)->nullable();
            $table->string('ip', 45)->nullable();
            $table->unsignedInteger('created_at');
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        // Neither an email nor the old password hash can be reconstructed.
        if (DB::table('v2_user')->whereNull('email')->exists()
            || DB::table('v2_user')->whereRaw('LENGTH(password) > 64')->exists()
            || DB::table('v2_user')->where(function ($query) {
                $query->whereNotNull('suspended_at')->orWhereNotNull('closed_at');
            })->exists()) {
            throw new RuntimeException('Restore the pre-upgrade database backup to roll back managed accounts safely.');
        }

        Schema::table('v2_user', function (Blueprint $table) {
            $table->dropUnique(['username']);
            $table->dropColumn([
                'username', 'password_changed_at', 'subscription_updated_at', 'web_session_version', 'must_change_password',
                'suspended_at', 'closed_at', 'upload_mbps', 'download_mbps',
            ]);
            $table->string('email', 64)->nullable(false)->change();
            $table->string('password', 64)->change();
        });
        Schema::dropIfExists('v2_account_security_event');
    }
};
