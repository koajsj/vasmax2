<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_vasmax_devices', function (Blueprint $table): void {
            $table->unsignedInteger('upload_mbps')->nullable();
            $table->unsignedInteger('download_mbps')->nullable();
            $table->unsignedInteger('total_mbps')->nullable();
        });

        Schema::create('v2_vasmax_flow_state', function (Blueprint $table): void {
            $table->unsignedBigInteger('server_id');
            $table->string('core', 8);
            $table->uuid('key_id');
            $table->uuid('journal_id');
            $table->unsignedBigInteger('offered_version');
            $table->unsignedBigInteger('applied_version')->nullable();
            $table->unsignedBigInteger('failed_version')->nullable();
            $table->unsignedBigInteger('offered_at');
            $table->unsignedBigInteger('expires_at');
            $table->unsignedBigInteger('applied_at')->nullable();
            $table->unsignedInteger('pending_closures')->nullable();
            $table->primary(['server_id', 'core']);
        });

        Schema::create('v2_vasmax_flow_leases', function (Blueprint $table): void {
            $table->unsignedInteger('user_id');
            $table->char('subject', 32);
            $table->unsignedBigInteger('server_id');
            $table->string('core', 8);
            $table->uuid('journal_id');
            $table->unsignedBigInteger('version');
            $table->unsignedBigInteger('expires_at');
            $table->unsignedBigInteger('reserved_until');
            $table->unsignedBigInteger('upload_mbps');
            $table->unsignedBigInteger('download_mbps');
            $table->unsignedBigInteger('total_mbps');
            $table->unsignedInteger('connection_limit');
            $table->char('grant_id', 32)->nullable();
            $table->primary(['user_id', 'subject', 'server_id', 'core', 'journal_id'], 'vasmax_flow_lease_pk');
            $table->index(['user_id', 'reserved_until'], 'vasmax_flow_user_live');
        });

        Schema::create('v2_vasmax_flow_grants', function (Blueprint $table): void {
            $table->char('id', 32)->primary();
            $table->unsignedInteger('user_id');
            $table->unsignedBigInteger('server_id');
            $table->string('core', 8);
            $table->uuid('journal_id');
            $table->char('day', 10);
            $table->char('month', 7);
            $table->unsignedBigInteger('grant_bytes');
            $table->unsignedBigInteger('observed_bytes')->default(0);
            $table->unsignedBigInteger('confirmed_bytes')->default(0);
            $table->unsignedBigInteger('issued_version');
            $table->unsignedBigInteger('issued_at');
            $table->unsignedBigInteger('valid_until');
            $table->unsignedBigInteger('sealed_at')->nullable();
            $table->index(['user_id', 'confirmed_bytes'], 'vasmax_flow_grants_user');
            $table->index(['server_id', 'core', 'journal_id'], 'vasmax_flow_grants_journal');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Restore a database backup to roll back flow grants safely.');
    }
};
