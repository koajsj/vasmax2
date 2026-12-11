<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('v2_vasmax_flow_journals', 'packed_sequence')) {
            Schema::table('v2_vasmax_flow_journals', function (Blueprint $table): void {
                $table->unsignedBigInteger('packed_sequence')->default(0);
            });
        }
        if (!Schema::hasTable('v2_vasmax_flow_receipt_blocks')) {
            Schema::create('v2_vasmax_flow_receipt_blocks', function (Blueprint $table): void {
                $table->unsignedBigInteger('journal_row_id');
                $table->unsignedBigInteger('first_sequence');
                $table->text('hashes');
                $table->char('checksum', 64);
                $table->primary(['journal_row_id', 'first_sequence'], 'vasmax_flow_receipt_block_identity');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Restore a paired backup before downgrading packed FlowJournal receipts.');
    }
};
