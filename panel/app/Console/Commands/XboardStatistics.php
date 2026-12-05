<?php

namespace App\Console\Commands;

use App\Services\StatisticalService;
use Illuminate\Console\Command;
use App\Models\Stat;
use Illuminate\Support\Facades\Log;

class XboardStatistics extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'xboard:statistics';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '统计任务';

    public function handle(StatisticalService $statistics): int
    {
        $startedAt = microtime(true);
        $endAt = strtotime(date('Y-m-d'));
        $startAt = strtotime('-1 day', $endAt);
        $statistics->setStartAt($startAt);
        $statistics->setEndAt($endAt);

        try {
            $data = $statistics->generateStatData();
            $row = Stat::where('record_at', $startAt)->where('record_type', 'd')->first();
            if ($row) {
                $saved = $row->update($data);
            } else {
                $saved = (new Stat($data + ['record_at' => $startAt, 'record_type' => 'd']))->save();
            }
            if (!$saved) {
                $this->error('统计写入已取消。');
                return self::FAILURE;
            }
        } catch (\Exception $error) {
            Log::error('Daily statistics could not be saved', ['exception' => $error::class]);
            $this->error('统计写入失败，请查看应用日志。');
            return self::FAILURE;
        }

        $this->info('统计任务执行完毕。耗时：' . round(microtime(true) - $startedAt, 2) . ' 秒');
        return self::SUCCESS;
    }
}
