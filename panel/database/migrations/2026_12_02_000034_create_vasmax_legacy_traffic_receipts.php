<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_vasmax_legacy_traffic_receipts', function (Blueprint $table): void {
            $table->unsignedBigInteger('server_id');
            $table->char('batch_id', 32);
            $table->unsignedBigInteger('batch_sequence');
            $table->char('payload_hash', 64);
            $table->unsignedSmallInteger('accepted');
            $table->unsignedSmallInteger('skipped');
            $table->json('excluded_counters')->nullable();
            $table->unsignedBigInteger('received_at');
            $table->primary(['server_id', 'batch_id'], 'vasmax_legacy_traffic_receipt_key');
            $table->unique(['server_id', 'batch_sequence'], 'vasmax_legacy_traffic_sequence_key');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('Restore a coordinated backup to remove legacy traffic receipts without allowing duplicate accounting.');
    }
};
