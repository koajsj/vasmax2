<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_user', fn (Blueprint $table) => $table->string('administrator_role', 24)->nullable());
    }

    public function down(): void
    {
        if (DB::table('v2_user')->whereNotNull('administrator_role')->exists()) {
            throw new RuntimeException('Revoke delegated administrator roles before rolling back this column.');
        }
        Schema::table('v2_user', fn (Blueprint $table) => $table->dropColumn('administrator_role'));
    }
};
