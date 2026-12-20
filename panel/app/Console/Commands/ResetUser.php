<?php

namespace App\Console\Commands;

use App\Utils\Helper;
use Illuminate\Console\Command;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ResetUser extends Command
{
    protected $signature = 'reset:user';
    protected $description = '轮换所有账号的订阅令牌和代理 UUID，不撤销独立设备凭据';

    public function handle()
    {
        if (!$this->confirm('确认轮换所有账号的订阅令牌和代理 UUID？独立设备凭据和网页登录保持有效。')) {
            return self::SUCCESS;
        }
        User::select('id')->chunkById(100, function ($users): void {
            DB::transaction(function () use ($users): void {
                foreach (User::whereKey($users->modelKeys())->orderBy('id')->lockForUpdate()->get() as $user) {
                    $user->token = Helper::guid();
                    $user->uuid = Helper::guid(true);
                    $user->saveOrFail();
                }
            }, 3);
            $this->info('本批已处理到账号 ID ' . $users->last()->id . '，节点应用结果请在后台核对。');
        });
        return self::SUCCESS;
    }
}
