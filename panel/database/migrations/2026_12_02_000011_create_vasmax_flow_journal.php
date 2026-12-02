<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_vasmax_node_credentials', function (Blueprint $table): void {
            $table->unsignedBigInteger('flow_journal_from')->nullable();
        });
        Schema::create('v2_vasmax_flow_journals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('server_id');
            $table->string('core', 8);
            $table->uuid('journal_id');
            $table->unsignedBigInteger('last_sequence')->default(0);
            $table->unique(['server_id', 'core', 'journal_id'], 'vasmax_flow_journal_identity');
        });
        Schema::create('v2_vasmax_flow_event_receipts', function (Blueprint $table): void {
            $table->unsignedBigInteger('journal_row_id');
            $table->unsignedBigInteger('sequence');
            $table->char('payload_hash', 64);
            $table->primary(['journal_row_id', 'sequence'], 'vasmax_flow_receipt_identity');
        });
        Schema::create('v2_vasmax_flow_connections', function (Blueprint $table): void {
            $table->unsignedBigInteger('journal_row_id');
            $table->uuid('connection_id');
            $table->unsignedInteger('user_id');
            $table->char('device_id', 32)->nullable();
            $table->string('network', 3);
            $table->string('status', 8);
            $table->unsignedBigInteger('started_at');
            $table->unsignedBigInteger('last_observed_at');
            $table->unsignedBigInteger('ended_at')->nullable();
            $table->primary(['journal_row_id', 'connection_id'], 'vasmax_flow_connection_identity');
        });
        Schema::create('v2_vasmax_flow_device_periods', function (Blueprint $table): void {
            $table->unsignedInteger('user_id');
            $table->char('device_id', 32);
            $table->string('period', 10);
            $table->primary(['user_id', 'device_id', 'period'], 'vasmax_flow_device_period_identity');
            $this->byteCounters($table);
        });
        Schema::create('v2_vasmax_flow_domain_days', function (Blueprint $table): void {
            $table->id();
            $table->date('day');
            $table->unsignedBigInteger('server_id');
            $table->string('core', 8);
            $table->unsignedInteger('user_id');
            $table->char('device_id', 32);
            $table->string('domain', 253);
            $this->byteCounters($table);
            $table->char('bucket_id', 64)->unique();
            $table->index(['day', 'domain'], 'vasmax_flow_domain_day');
            $table->index(['user_id', 'day'], 'vasmax_flow_domain_user_day');
            $table->index(['device_id', 'day'], 'vasmax_flow_domain_device_day');
            $table->index(['server_id', 'core', 'day'], 'vasmax_flow_domain_server_day');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Restore a backup to remove the flow journal without losing accounting history.');
    }

    private function byteCounters(Blueprint $table): void
    {
        $table->unsignedBigInteger('upload_bytes')->default(0);
        $table->unsignedBigInteger('download_bytes')->default(0);
        $table->unsignedBigInteger('uncertain_upload_bytes')->default(0);
        $table->unsignedBigInteger('uncertain_download_bytes')->default(0);
    }
};
