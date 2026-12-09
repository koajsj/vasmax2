<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // MySQL commits DDL separately. Resume only the steps left incomplete.
        $closed = 'v2_vasmax_flow_closed_ids';
        $activity = 'v2_vasmax_flow_activity';
        if (!Schema::hasTable($closed)) {
            Schema::create($closed, function (Blueprint $table): void {
                $table->unsignedBigInteger('journal_row_id');
                $table->uuid('connection_id');
                $table->primary(['journal_row_id', 'connection_id'], 'vasmax_flow_closed_identity');
            });
        }
        if (!Schema::hasTable($activity)) {
            Schema::create($activity, function (Blueprint $table): void {
                $table->unsignedInteger('user_id');
                $table->string('device_id', 32);
                $table->unsignedBigInteger('last_observed_at');
                $table->primary(['user_id', 'device_id'], 'vasmax_flow_activity_identity');
            });
        }
        $this->requirePrimaryKey($closed, ['journal_row_id', 'connection_id'], 'vasmax_flow_closed_identity');
        if (!Schema::hasColumn($activity, 'last_observed_at')) {
            throw new RuntimeException("Missing last_observed_at in {$activity}.");
        }
        $this->requirePrimaryKey($activity, ['user_id', 'device_id'], 'vasmax_flow_activity_identity');

        foreach ([
            ['v2_vasmax_flow_connections', ['status', 'ended_at'], 'vasmax_flow_connection_expiry'],
            ['v2_vasmax_flow_device_periods', ['period'], 'vasmax_flow_device_period_expiry'],
        ] as [$name, $columns, $index]) {
            if (!Schema::hasIndex($name, $columns)) {
                Schema::table($name, fn (Blueprint $table) => $table->index($columns, $index));
            }
        }
    }

    private function requirePrimaryKey(string $name, array $columns, string $index): void
    {
        if (!Schema::hasIndex($name, $columns, 'primary')) {
            Schema::table($name, fn (Blueprint $table) => $table->primary($columns, $index));
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Restore a compatible backup to downgrade after flow history compaction.');
    }
};
