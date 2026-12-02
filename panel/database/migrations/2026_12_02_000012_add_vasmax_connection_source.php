<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_vasmax_live_connections', function (Blueprint $table): void {
            $table->string('source', 12)->default('stock');
        });
    }

    public function down(): void
    {
        Schema::table('v2_vasmax_live_connections', function (Blueprint $table): void {
            $table->dropColumn('source');
        });
    }
};
