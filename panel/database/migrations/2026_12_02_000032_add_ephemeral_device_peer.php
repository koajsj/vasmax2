<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_vasmax_device_peer', function (Blueprint $table): void {
            $table->char('device_id', 32)->primary();
            $table->unsignedInteger('user_id');
            $table->string('peer_ip', 45);
            $table->unsignedBigInteger('observed_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_vasmax_device_peer');
    }
};
