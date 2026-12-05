<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class XboardRollback extends Command
{
    protected $signature = 'xboard:rollback';

    protected $description = '回滚最近一次面板数据库迁移批次';

    public function handle(): int
    {
        $this->info('正在回滚数据库，请稍等。');
        return $this->call('migrate:rollback');
    }
}
