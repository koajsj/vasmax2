<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_plan', function (Blueprint $table): void {
            $table->unsignedBigInteger('daily_quota_bytes')->nullable();
            $table->unsignedBigInteger('monthly_quota_bytes')->nullable();
            $table->unsignedInteger('connection_limit')->nullable();
            $table->unsignedSmallInteger('validity_days')->nullable();
        });
    }

    public function down(): void
    {
        $columns = ['daily_quota_bytes', 'monthly_quota_bytes', 'connection_limit', 'validity_days'];
        if (DB::table('v2_plan')->where(function ($query) use ($columns): void {
            foreach ($columns as $column) {
                $query->orWhereNotNull($column);
            }
        })->exists()) {
            throw new RuntimeException('Restore the pre-upgrade database backup to remove saved access policy defaults.');
        }

        Schema::table('v2_plan', fn (Blueprint $table) => $table->dropColumn($columns));
    }
};
