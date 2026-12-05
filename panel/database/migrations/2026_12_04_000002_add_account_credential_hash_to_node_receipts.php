<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('v2_vasmax_node_account_apply', 'credential_hash')) {
            Schema::table('v2_vasmax_node_account_apply', function (Blueprint $table): void {
                $table->char('credential_hash', 64)->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('v2_vasmax_node_account_apply', 'credential_hash')) {
            Schema::table('v2_vasmax_node_account_apply', function (Blueprint $table): void {
                $table->dropColumn('credential_hash');
            });
        }
    }
};
