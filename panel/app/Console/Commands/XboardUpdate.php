<?php

namespace App\Console\Commands;

use App\Services\Plugin\PluginManager;
use App\Services\ThemeService;
use App\Services\UpdateService;
use Illuminate\Console\Command;

class XboardUpdate extends Command
{
    protected $signature = 'xboard:update';
    protected $description = '升级现有面板数据库和内置插件';

    public function handle(): int
    {
        $this->info('正在升级数据库，请稍等。');
        if ($this->callSilent('migrate', ['--force' => true]) !== self::SUCCESS) {
            $this->error('迁移未完成。保持停机并核对备份和迁移状态。');
            return self::FAILURE;
        }

        XboardInstall::restoreProtectedPlugins($this);
        PluginManager::installDefaultPlugins();

        $this->info('正在重新计算用户的流量重置时间。');
        if ($this->call('reset:traffic', ['--force' => true]) !== self::SUCCESS) {
            $this->error('流量重置时间更新失败。请核对任务状态后恢复服务。');
            return self::FAILURE;
        }

        (new UpdateService())->updateVersionCache();
        app(ThemeService::class)->refreshCurrentTheme();
        $this->info('面板升级命令已完成。使用相同版本重新启动面板、队列和调度。');
        return self::SUCCESS;
    }
}
