<?php

namespace App\Console\Commands;

use App\Models\AdminAuditLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ResetLog extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'reset:log';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '清理过期管理员审计和设备观测';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        $before = strtotime('-3 month', time());
        AdminAuditLog::where('created_at', '<', $before)->delete();
        DB::table('v2_vasmax_device_peer')->where('observed_at', '<=', time() - 86400)->delete();
    }
}
