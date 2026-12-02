<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_vasmax_node_credentials', function (Blueprint $table): void {
            $table->unsignedBigInteger('signed_traffic_at')->nullable();
        });
        Schema::table('v2_user', function (Blueprint $table): void {
            $table->unsignedBigInteger('daily_quota_bytes')->nullable();
            $table->unsignedBigInteger('monthly_quota_bytes')->nullable();
        });
        Schema::create('v2_vasmax_node_authorized_users', function (Blueprint $table): void {
            $table->unsignedBigInteger('server_id');
            $table->unsignedInteger('user_id');
            $table->unsignedBigInteger('first_offered_at');
            $table->unsignedBigInteger('last_offered_at');
            $table->primary(['server_id', 'user_id']);
        });
        Schema::create('v2_vasmax_traffic_batches', function (Blueprint $table): void {
            $table->unsignedBigInteger('server_id');
            $table->char('batch_id', 32);
            $table->char('payload_hash', 64);
            $table->unsignedSmallInteger('accepted');
            $table->unsignedSmallInteger('duplicates');
            $table->unsignedBigInteger('received_at');
            $table->primary(['server_id', 'batch_id']);
        });
        Schema::create('v2_vasmax_traffic_events', function (Blueprint $table): void {
            $table->char('event_id', 64)->primary();
            $table->char('batch_id', 32)->index();
            $table->unsignedBigInteger('server_id')->index();
            $table->unsignedInteger('user_id')->index();
            $table->char('device_id', 32)->nullable()->index();
            $table->string('core', 16);
            $table->unsignedBigInteger('sequence');
            $table->unsignedBigInteger('upload_bytes');
            $table->unsignedBigInteger('download_bytes');
            $table->unsignedBigInteger('charged_upload_bytes');
            $table->unsignedBigInteger('charged_download_bytes');
            $table->unsignedBigInteger('sample_start');
            $table->unsignedBigInteger('collected_at');
            $table->string('measurement_status', 32);
            $table->char('payload_hash', 64);
            $table->unique(['server_id', 'batch_id', 'sequence'], 'vasmax_traffic_batch_sequence_unique');
            $table->index(['user_id', 'collected_at'], 'vasmax_traffic_user_time_index');
        });
        Schema::create('v2_vasmax_traffic_periods', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('user_id');
            $table->string('period', 10);
            $table->unsignedBigInteger('upload_bytes')->default(0);
            $table->unsignedBigInteger('download_bytes')->default(0);
            $table->unsignedBigInteger('uncertain_events')->default(0);
            $table->unique(['user_id', 'period'], 'vasmax_traffic_user_period_unique');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Restore a backup to remove the traffic ledger without losing accounting history.');
    }
};
