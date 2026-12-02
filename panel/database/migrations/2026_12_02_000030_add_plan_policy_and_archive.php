<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_plan', function (Blueprint $table): void {
            $table->json('allowed_protocols')->nullable();
            $table->json('allowed_node_ids')->nullable();
            $table->unsignedInteger('upload_mbps')->nullable();
            $table->unsignedInteger('download_mbps')->nullable();
            $table->unsignedBigInteger('archived_at')->nullable();
        });
    }

    public function down(): void
    {
        if (DB::table('v2_plan')->whereNotNull('archived_at')->exists()) {
            throw new RuntimeException('Restore the pre-upgrade database backup to roll back archived plans.');
        }
        Schema::table('v2_plan', fn (Blueprint $table) => $table->dropColumn([
            'allowed_protocols', 'allowed_node_ids', 'upload_mbps', 'download_mbps', 'archived_at',
        ]));
    }
};
