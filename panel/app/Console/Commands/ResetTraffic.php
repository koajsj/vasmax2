<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\TrafficResetLog;
use App\Services\TrafficResetService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ResetTraffic extends Command
{
  protected $signature = 'reset:traffic {--fix-null : 修正模式，重新计算next_reset_at为null的用户} {--force : 强制模式，重新计算所有用户的重置时间}';

  protected $description = '流量重置 - 处理所有需要重置的用户';

  public function __construct(
    private readonly TrafficResetService $trafficResetService
  ) {
    parent::__construct();
  }

  public function handle(): int
  {
    $fixNull = $this->option('fix-null');
    $force = $this->option('force');

    $reschedule = $fixNull || $force;
    $start = microtime(true);
    $processed = $changed = $errors = 0;

    try {
      $query = User::query()->whereNotNull('plan_id')->select('id');
      if ($fixNull) {
        // The 2025 migration also calls this before suspended_at and closed_at exist.
        // Eligibility is checked on the locked row in reschedule().
        $query->whereNull('next_reset_at');
      } else {
        $query->proxyEligible();
        if (!$force) {
          $query->where('next_reset_at', '<=', time());
        }
      }

      foreach ($query->lazyById(100) as $user) {
        $processed++;
        try {
          $changed += (int) ($reschedule
            ? $this->reschedule($user->id, $fixNull)
            : $this->trafficResetService->performReset($user, TrafficResetLog::SOURCE_CRON));
        } catch (\Exception $error) {
          // performReset already logs failed resets with the user ID.
          if ($reschedule) {
            Log::error('重新计算流量重置时间失败', ['user_id' => $user->id, 'exception' => $error::class]);
          }
          $errors++;
        }
      }
    } catch (\Exception $error) {
      Log::error('流量重置命令执行失败', ['exception' => $error::class]);
      $this->error('流量重置任务中断，请查看日志。');
      return self::FAILURE;
    }

    $action = $reschedule ? '更新计划' : '重置流量';
    $duration = round(microtime(true) - $start, 2);
    $this->info("共处理 {$processed} 个账号，{$action} {$changed} 个，耗时 {$duration} 秒。");
    if ($errors > 0) {
      $this->error("失败 {$errors} 个，请查看日志。");
      return self::FAILURE;
    }
    return self::SUCCESS;
  }

  private function reschedule(int $id, bool $onlyMissing): bool
  {
    return DB::transaction(function () use ($id, $onlyMissing): bool {
      $target = User::query()->lockForUpdate()->find($id);
      if (!$target || !$target->isActive() || ($onlyMissing && $target->next_reset_at !== null)) {
        return false;
      }
      $next = $this->trafficResetService->calculateNextResetTime($target)?->timestamp;
      return $target->next_reset_at !== $next && $target->update(['next_reset_at' => $next]);
    }, 3);
  }
}
