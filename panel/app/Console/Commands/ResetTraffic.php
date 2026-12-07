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

    $this->info('🚀 开始执行流量重置任务...');

    if ($fixNull) {
      $this->warn('🔧 修正模式 - 将重新计算next_reset_at为null的用户');
    } elseif ($force) {
      $this->warn('⚡ 强制模式 - 将重新计算所有用户的重置时间');
    }

    try {
      $result = $fixNull ? $this->reschedule(true) : ($force ? $this->reschedule(false) : $this->performReset());
      $this->displayResults($result, $fixNull || $force);
      return $result['error_count'] > 0 ? self::FAILURE : self::SUCCESS;

    } catch (\Exception $e) {
      $this->error('流量重置任务执行失败，详细信息请查看日志。');

      Log::error('流量重置命令执行失败', [
        'exception' => $e::class,
      ]);

      return self::FAILURE;
    }
  }

  private function displayResults(array $result, bool $isSpecialMode): void
  {
    if ($result['error_count'] > 0) {
      $this->warn('流量重置任务存在失败项。');
    } else {
      $this->info('流量重置任务完成。');
    }

    if ($isSpecialMode) {
      $this->displayFixResults($result);
    } else {
      $this->displayExecutionResults($result);
    }
  }

  private function displayFixResults(array $result): void
  {
    $this->info("📊 修正结果统计:");
    $this->info("🔍 发现用户总数: {$result['total_found']}");
    $this->info("✅ 成功修正数量: {$result['total_fixed']}");
    $this->info("⏱️  总执行时间: {$result['duration']} 秒");

    if ($result['error_count'] > 0) {
      $this->warn("⚠️  错误数量: {$result['error_count']}");
      $this->warn("详细错误信息请查看日志");
    } else {
      $this->info("✨ 无错误发生");
    }

    if ($result['total_found'] > 0) {
      $avgTime = round($result['duration'] / $result['total_found'], 4);
      $this->info("⚡ 平均处理速度: {$avgTime} 秒/用户");
    }
  }



  private function displayExecutionResults(array $result): void
  {
    $this->info("📊 执行结果统计:");
    $this->info("👥 处理用户总数: {$result['total_processed']}");
    $this->info("🔄 重置用户数量: {$result['total_reset']}");
    $this->info("⏱️  总执行时间: {$result['duration']} 秒");

    if ($result['error_count'] > 0) {
      $this->warn("⚠️  错误数量: {$result['error_count']}");
      $this->warn("详细错误信息请查看日志");
    } else {
      $this->info("✨ 无错误发生");
    }

    if ($result['total_processed'] > 0) {
      $avgTime = round($result['duration'] / $result['total_processed'], 4);
      $this->info("⚡ 平均处理速度: {$avgTime} 秒/用户");
    }
  }

  private function performReset(): array
  {
    $startTime = microtime(true);
    $totalResetCount = 0;
    $totalProcessedCount = 0;
    $errorCount = 0;

    foreach ($this->getResetQuery()->lazyById() as $user) {
      $totalProcessedCount++;
      try {
        $totalResetCount += (int) $this->trafficResetService->checkAndReset($user, TrafficResetLog::SOURCE_CRON);
      } catch (\Exception) {
        $errorCount++;
      }
    }

    return [
      'total_processed' => $totalProcessedCount,
      'total_reset' => $totalResetCount,
      'error_count' => $errorCount,
      'duration' => round(microtime(true) - $startTime, 2),
    ];
  }

  private function reschedule(bool $onlyMissing): array
  {
    $startTime = microtime(true);
    $query = User::query()->whereNotNull('plan_id')
      ->where(fn ($query) => $query->where('expired_at', '>', time())->orWhereNull('expired_at'))
      ->where('banned', 0)
      ->select('id')
      ->when($onlyMissing, fn ($query) => $query->whereNull('next_reset_at'));
    $total = $fixed = $errors = 0;

    foreach ($query->lazyById(500) as $user) {
      $total++;
      try {
        $fixed += (int) DB::transaction(function () use ($user, $onlyMissing): bool {
          $target = User::query()->whereKey($user->id)->lockForUpdate()->first();
          if (!$target || !$target->isActive() || ($onlyMissing && $target->next_reset_at !== null)) {
            return false;
          }
          $next = $this->trafficResetService->calculateNextResetTime($target);
          return $next !== null && $target->update(['next_reset_at' => $next->timestamp]);
        }, 3);
      } catch (\Exception $error) {
        $errors++;
        Log::error('重新计算流量重置时间失败', [
          'user_id' => $user->id,
          'exception' => $error::class,
        ]);
      }
    }

    return [
      'total_found' => $total,
      'total_fixed' => $fixed,
      'error_count' => $errors,
      'duration' => round(microtime(true) - $startTime, 2),
    ];
  }

  private function getResetQuery()
  {
    return User::where('next_reset_at', '<=', time())
      ->whereNotNull('next_reset_at')
      ->where(function ($query) {
        $query->where('expired_at', '>', time())
          ->orWhereNull('expired_at');
      })
      ->where('banned', 0)
      ->whereNotNull('plan_id');
  }
}
