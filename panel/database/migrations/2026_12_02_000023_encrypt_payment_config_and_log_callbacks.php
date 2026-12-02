<?php

use App\Models\Payment;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_payment', fn (Blueprint $table) => $table->mediumText('config')->change());

        DB::transaction(function (): void {
            DB::table('v2_payment')->select(['id', 'config'])->orderBy('id')->lockForUpdate()
                ->chunkById(100, function ($payments): void {
                    foreach ($payments as $payment) {
                        $config = Payment::decodeConfig($payment->config);
                        if ($payment->config === null || !Payment::isEncrypted($payment->config)) {
                            DB::table('v2_payment')->where('id', $payment->id)
                                ->update(['config' => Payment::encryptConfig($config)]);
                        }
                    }
                });
        });

        if (!Schema::hasTable('v2_payment_callback_events')) {
            Schema::create('v2_payment_callback_events', function (Blueprint $table): void {
                $table->id();
                $table->unsignedInteger('payment_id');
                $table->unsignedInteger('order_id')->nullable();
                $table->string('method', 16);
                $table->string('trade_no', 36)->nullable();
                $table->string('status', 24);
                $table->unsignedBigInteger('created_at')->index();
                $table->index(['payment_id', 'id']);
                $table->index(['status', 'id']);
                $table->index('trade_no');
            });
        }

        if (!Schema::hasTable('v2_payment_transactions')) {
            Schema::create('v2_payment_transactions', function (Blueprint $table): void {
                $table->unsignedInteger('payment_id');
                $table->char('reference_hash', 64);
                $table->unsignedInteger('order_id');
                $table->primary(['payment_id', 'reference_hash']);
            });
        }

        if (!Schema::hasIndex('v2_order', 'v2_order_payment_callback')) {
            Schema::table('v2_order', fn (Blueprint $table) => $table->index(['payment_id', 'callback_no'], 'v2_order_payment_callback'));
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Restore the coordinated pre-upgrade database and key backup to roll back payment encryption and transaction records.');
    }
};
