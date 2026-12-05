<?php

namespace App\Console\Commands;

use App\Services\VasmaX\InitialSetup;
use Illuminate\Console\Command;

final class IssueInitialSetupCode extends Command
{
    protected $signature = 'vasmax:setup-code';

    protected $description = 'Issue a one-time code for the pending local installation';

    public function handle(InitialSetup $setup): int
    {
        $code = $setup->issueCode();
        if ($code === null) {
            $this->error('没有待完成的同机安装。');
            return self::FAILURE;
        }
        $this->line('在管理后台打开「首次设置」，输入以下一次性代码（60 分钟内有效）：');
        $this->line($code);

        return self::SUCCESS;
    }
}
