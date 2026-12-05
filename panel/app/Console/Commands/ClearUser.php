<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class ClearUser extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'clear:user';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '查看旧版空账号候选并保留用户历史';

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
        $builder = User::whereNull('plan_id')
            ->whereNull('username')
            ->where('is_admin', false)
            ->where(fn ($query) => $query->whereNull('is_staff')->orWhere('is_staff', false))
            ->where('transfer_enable', 0)
            ->where('expired_at', 0)
            ->whereNull('last_login_at');
        $count = $builder->count();
        $this->info("符合旧清理条件的账号有 {$count} 个。用户记录保留，可以在管理后台停用。");
        return self::SUCCESS;
    }
}
