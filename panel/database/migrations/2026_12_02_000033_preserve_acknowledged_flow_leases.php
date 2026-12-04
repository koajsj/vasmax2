<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    private const ACK_INDEX = 'vasmax_flow_ack_offer';

    public function up(): void
    {
        // MySQL may commit each ALTER separately before recording this migration.
        $this->addColumnIfMissing('v2_vasmax_flow_leases', 'applied_version');
        $this->addColumnIfMissing('v2_vasmax_flow_leases', 'applied_expires_at');
        $this->addColumnIfMissing('v2_vasmax_flow_state', 'applied_expires_at');
        if (!Schema::hasIndex('v2_vasmax_flow_leases', self::ACK_INDEX)) {
            Schema::table('v2_vasmax_flow_leases', function (Blueprint $table): void {
                $table->index(['server_id', 'core', 'journal_id', 'version'], self::ACK_INDEX);
            });
        }
        if (!Schema::hasColumn('v2_vasmax_node_apply_state', 'offered_managed_flow')) {
            Schema::table('v2_vasmax_node_apply_state', function (Blueprint $table): void {
                $table->boolean('offered_managed_flow')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('v2_vasmax_flow_leases', self::ACK_INDEX)) {
            Schema::table('v2_vasmax_flow_leases', function (Blueprint $table): void {
                $table->dropIndex(self::ACK_INDEX);
            });
        }
        $this->dropColumnIfPresent('v2_vasmax_flow_state', 'applied_expires_at');
        $this->dropColumnIfPresent('v2_vasmax_node_apply_state', 'offered_managed_flow');
        $this->dropColumnIfPresent('v2_vasmax_flow_leases', 'applied_expires_at');
        $this->dropColumnIfPresent('v2_vasmax_flow_leases', 'applied_version');
    }

    private function addColumnIfMissing(string $table, string $column): void
    {
        if (!Schema::hasColumn($table, $column)) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->unsignedBigInteger($column)->nullable());
        }
    }

    private function dropColumnIfPresent(string $table, string $column): void
    {
        if (Schema::hasColumn($table, $column)) {
            Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropColumn($column));
        }
    }
};
