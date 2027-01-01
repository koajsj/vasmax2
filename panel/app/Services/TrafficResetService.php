<?php

namespace App\Services;

use App\Models\User;
use App\Models\Plan;
use App\Models\Setting;
use App\Models\TrafficResetLog;
use App\Services\Auth\WebCredentials;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use App\Services\Plugin\HookManager;

/**
 * Service for handling traffic reset.
 */
class TrafficResetService
{
  public static function systemResetMethod(): int
  {
    // Reset decisions must not use cached defaults during a cache outage.
    return (int) (Setting::where('name', 'reset_traffic_method')->value('value')
      ?? config('v2board.reset_traffic_method') ?? Plan::RESET_TRAFFIC_MONTHLY);
  }

  /**
   * Check if a user's traffic should be reset and perform the reset.
   */
  public function checkAndReset(User $user, string $triggerSource = TrafficResetLog::SOURCE_AUTO): bool
  {
    if (!$user->shouldResetTraffic()) {
      return false;
    }

    return $this->performReset($user, $triggerSource);
  }

  /**
   * Perform the traffic reset for a user.
   */
  public function performReset(User $user, string $triggerSource = TrafficResetLog::SOURCE_MANUAL, array $metadata = [], ?User $actor = null): bool
  {
    try {
      $snapshot = DB::transaction(function () use ($user, $triggerSource, $metadata, $actor): ?array {
        if ($actor !== null) {
          $metadata['admin_id'] = WebCredentials::lockSessionUser($actor)->id;
        }
        $user = User::lockForUpdate()->findOrFail($user->id);
        $scheduled = in_array($triggerSource, [
          TrafficResetLog::SOURCE_AUTO, TrafficResetLog::SOURCE_CRON, TrafficResetLog::SOURCE_USER_ACCESS,
        ], true);
        if ($scheduled && !$user->shouldResetTraffic()) {
          return null;
        }
        if ($triggerSource === TrafficResetLog::SOURCE_MANUAL && !$this->canReset($user)) {
          return null;
        }
        if (isset($metadata['expected_reset_count']) && (int) $user->reset_count !== $metadata['expected_reset_count']) {
          return null;
        }
        $oldUpload = $user->u ?? 0;
        $oldDownload = $user->d ?? 0;
        $oldTotal = $oldUpload + $oldDownload;

        $method = $this->methodFor($user->plan);
        $resetAt = Carbon::now(config('app.timezone'));
        $nextResetTime = $this->nextForMethod($user, $method, $resetAt);
        if ($scheduled && $nextResetTime === null) {
          if (!$user->update(['next_reset_at' => null])) {
            throw new \RuntimeException('Traffic reset schedule was not cleared');
          }
          return null;
        }

        if (!$user->update([
          'u' => 0,
          'd' => 0,
          'last_reset_at' => $resetAt->timestamp,
          'reset_count' => $user->reset_count + 1,
          'next_reset_at' => $nextResetTime ? $nextResetTime->timestamp : null,
        ])) {
          throw new \RuntimeException('Traffic reset was not saved');
        }

        $this->recordResetLog($user, [
          'reset_type' => $this->resetType($method),
          'trigger_source' => $triggerSource,
          'old_upload' => $oldUpload,
          'old_download' => $oldDownload,
          'old_total' => $oldTotal,
          'new_upload' => 0,
          'new_download' => 0,
          'new_total' => 0,
          'metadata' => $metadata,
        ]);

        DB::afterCommit(function () use ($user): void {
          try {
            $this->clearUserCache($user);
            HookManager::call('traffic.reset.after', $user);
          } catch (\Throwable) {
            Log::warning('Post-reset cache or hook failed', ['user_id' => $user->id]);
          }
        });
        // Capture this generation while locked. A post-commit read could fail or see another reset.
        return $user->getAttributes();
      });
      if ($snapshot !== null && $triggerSource !== TrafficResetLog::SOURCE_CRON) {
        $user->unsetRelations()->setRawAttributes($snapshot, true);
      }
      return $snapshot !== null;
    } catch (\Exception $e) {
      if ($actor !== null) {
        // Preserve authentication errors and distinguish DB failures from a stale generation.
        throw $e;
      }
      Log::error(__('traffic_reset.reset_failed'), [
        'user_id' => $user->id,
        'exception' => $e::class,
        'trigger_source' => $triggerSource,
      ]);

      if ($triggerSource === TrafficResetLog::SOURCE_CRON) {
        throw $e;
      }
      return false;
    }
  }

  /**
   * Calculate the next traffic reset time for a user.
   */
  public function calculateNextResetTime(User $user): ?Carbon
  {
    return $this->nextForMethod($user, $this->methodFor($user->plan));
  }

  private function methodFor(?Plan $plan): int
  {
    return $plan === null ? Plan::RESET_TRAFFIC_NEVER : ($plan->reset_traffic_method ?? self::systemResetMethod());
  }

  // The caller holds the plan lock in the policy write transaction.
  public function reschedulePlan(Plan $plan, int $method): void
  {
    $users = User::where('plan_id', $plan->id)->lockForUpdate()->lazyById(100);
    foreach ($users as $user) {
      $this->rescheduleUser($user, $method);
    }
  }

  public function rescheduleUser(User $user, ?int $method = null): bool
  {
    $method ??= $this->methodFor($user->plan);
    // Recalculation must not consume a due reset without recording it.
    $now = Carbon::now(config('app.timezone'));
    if ($method !== Plan::RESET_TRAFFIC_NEVER && $user->next_reset_at !== null && $user->next_reset_at <= $now->timestamp) {
      return false;
    }
    $user->next_reset_at = $this->nextForMethod($user, $method, $now)?->timestamp;
    if (!$user->isDirty('next_reset_at')) {
      return false;
    }
    if (!$user->saveOrFail()) {
      throw new \RuntimeException('Traffic reset schedule was not saved');
    }
    return true;
  }

  private function nextForMethod(User $user, int $resetMethod, ?Carbon $now = null): ?Carbon
  {
    $now ??= Carbon::now(config('app.timezone'));

    return match ($resetMethod) {
      Plan::RESET_TRAFFIC_FIRST_DAY_MONTH => $this->getNextMonthFirstDay($now),
      Plan::RESET_TRAFFIC_MONTHLY => $this->getNextMonthlyReset($user, $now),
      Plan::RESET_TRAFFIC_FIRST_DAY_YEAR => $this->getNextYearFirstDay($now),
      Plan::RESET_TRAFFIC_YEARLY => $this->getNextYearlyReset($user, $now),
      default => null,
    };
  }

  /**
   * Get the first day of the next month.
   */
  private function getNextMonthFirstDay(Carbon $from): Carbon
  {
    return $from->copy()->startOfMonth()->addMonth();
  }

  /**
   * Get the next monthly reset time based on the user's expiration date.
   *
   * Logic:
   * 1. If the user has no expiration date, reset on the 1st of each month.
   * 2. If the user has an expiration date, use the day of that date as the monthly reset day.
   * 3. Prioritize the reset day in the current month if it has not passed yet.
   * 4. Handle cases where the day does not exist in a month (e.g., 31st in February).
   */
  private function getNextMonthlyReset(User $user, Carbon $from): Carbon
  {
    if ($user->expired_at === null) {
      return $this->getNextMonthFirstDay($from);
    }
    $expiredAt = Carbon::createFromTimestamp($user->expired_at, config('app.timezone'));
    $resetDay = $expiredAt->day;
    $resetTime = [$expiredAt->hour, $expiredAt->minute, $expiredAt->second];
    
    $currentMonthTarget = $from->copy()->day(min($resetDay, $from->daysInMonth))->setTime(...$resetTime);
    if ($currentMonthTarget->timestamp > $from->timestamp) {
      return $currentMonthTarget;
    }
    
    $nextMonth = $from->copy()->startOfMonth()->addMonth();
    return $nextMonth->day(min($resetDay, $nextMonth->daysInMonth))->setTime(...$resetTime);
  }

  /**
   * Get the first day of the next year.
   */
  private function getNextYearFirstDay(Carbon $from): Carbon
  {
    return $from->copy()->startOfYear()->addYear();
  }

  /**
   * Get the next yearly reset time based on the user's expiration date.
   *
   * Logic:
   * 1. If the user has no expiration date, reset on January 1st of each year.
   * 2. If the user has an expiration date, use the month and day of that date as the yearly reset date.
   * 3. Prioritize the reset date in the current year if it has not passed yet.
   * 4. Handle the case of February 29th in a leap year.
   */
  private function getNextYearlyReset(User $user, Carbon $from): Carbon
  {
    if ($user->expired_at === null) {
      return $this->getNextYearFirstDay($from);
    }
    $expiredAt = Carbon::createFromTimestamp($user->expired_at, config('app.timezone'));
    $resetMonth = $expiredAt->month;
    $resetDay = $expiredAt->day;
    $resetTime = [$expiredAt->hour, $expiredAt->minute, $expiredAt->second];

    $currentYearMonth = $from->copy()->startOfYear()->month($resetMonth);
    $currentYearTarget = $currentYearMonth->day(min($resetDay, $currentYearMonth->daysInMonth))->setTime(...$resetTime);
    if ($currentYearTarget->timestamp > $from->timestamp) {
      return $currentYearTarget;
    }
    
    $nextYearMonth = $from->copy()->startOfYear()->addYear()->month($resetMonth);
    return $nextYearMonth->day(min($resetDay, $nextYearMonth->daysInMonth))->setTime(...$resetTime);
  }


  /**
   * Record the traffic reset log.
   */
  private function recordResetLog(User $user, array $data): void
  {
    $log = new TrafficResetLog([
      'user_id' => $user->id,
      'reset_type' => $data['reset_type'],
      'reset_time' => $user->last_reset_at,
      'old_upload' => $data['old_upload'],
      'old_download' => $data['old_download'],
      'old_total' => $data['old_total'],
      'new_upload' => $data['new_upload'],
      'new_download' => $data['new_download'],
      'new_total' => $data['new_total'],
      'trigger_source' => $data['trigger_source'],
      'metadata' => $data['metadata'] ?? null,
    ]);
    if (!$log->save()) {
      throw new \RuntimeException('Traffic reset log was not saved');
    }
  }

  private function resetType(int $resetMethod): string
  {
    return match ($resetMethod) {
      Plan::RESET_TRAFFIC_FIRST_DAY_MONTH => TrafficResetLog::TYPE_FIRST_DAY_MONTH,
      Plan::RESET_TRAFFIC_MONTHLY => TrafficResetLog::TYPE_MONTHLY,
      Plan::RESET_TRAFFIC_FIRST_DAY_YEAR => TrafficResetLog::TYPE_FIRST_DAY_YEAR,
      Plan::RESET_TRAFFIC_YEARLY => TrafficResetLog::TYPE_YEARLY,
      Plan::RESET_TRAFFIC_NEVER => TrafficResetLog::TYPE_MANUAL,
      default => TrafficResetLog::TYPE_MANUAL,
    };
  }

  /**
   * Clear user-related cache.
   */
  private function clearUserCache(User $user): void
  {
    $cacheKeys = [
      "user_traffic_{$user->id}",
      "user_reset_status_{$user->id}",
      "user_subscription_{$user->token}",
    ];

    foreach ($cacheKeys as $key) {
      Cache::forget($key);
    }
  }

  /**
   * Get the user's traffic reset history.
   */
  public function getUserResetHistory(User $user, int $limit = 10): \Illuminate\Database\Eloquent\Collection
  {
    return $user->trafficResetLogs()
      ->orderBy('reset_time', 'desc')
      ->limit($limit)
      ->get();
  }

  /**
   * Check if the user is eligible for traffic reset.
   */
  public function canReset(User $user): bool
  {
    return !$user->is_admin && !$user->is_staff && $user->isActive() && $user->plan !== null;
  }

  /**
   * Manually reset a user's traffic (Admin function).
   */
  public function manualReset(User $user, array $metadata = [], ?User $actor = null): bool
  {
    return $this->performReset($user, TrafficResetLog::SOURCE_MANUAL, $metadata, $actor);
  }
}
