<?php

namespace App\Observers;

use App\Jobs\NodeUserSyncJob;
use App\Models\User;
use App\Services\TrafficResetService;

class UserObserver
{
  public function __construct(
    private readonly TrafficResetService $trafficResetService
  ) {
  }

  public function updated(User $user): void
  {
    $affectsNode = $user->isDirty([
      'group_id', 'uuid', 'speed_limit', 'device_limit', 'banned', 'suspended_at', 'closed_at',
      'expired_at', 'transfer_enable', 'plan_id', 'allowed_protocols', 'allowed_node_ids',
      'daily_quota_bytes', 'monthly_quota_bytes', 'connection_limit', 'upload_mbps', 'download_mbps',
    ]);
    // Legacy WebSocket deltas contain credentials and limits, never running byte counts.
    if (!$affectsNode && $user->isDirty(['u', 'd'])) {
      $previousUsage = $user->getOriginal('u') + $user->getOriginal('d');
      $affectsNode = $user->proxyAccessBlocked() || $user->getRemainingTraffic() === 0
        || $previousUsage >= $user->transfer_enable;
    }
    $oldGroupId = $user->isDirty('group_id') ? $user->getOriginal('group_id') : null;

    if ($user->isDirty(['plan_id', 'expired_at'])) {
      $this->recalculateNextResetAt($user);
    }

    if ($affectsNode) {
      NodeUserSyncJob::dispatch($user->id, 'updated', $oldGroupId)->afterCommit();
    }
  }

  public function created(User $user): void
  {
    $this->recalculateNextResetAt($user);
    NodeUserSyncJob::dispatch($user->id, 'created')->afterCommit();
  }

  public function deleted(User $user): void
  {
    if ($user->group_id) {
      NodeUserSyncJob::dispatch($user->id, 'deleted', $user->group_id)->afterCommit();
    }
  }

  /**
   * 根据当前用户状态重新计算 next_reset_at
   */
  private function recalculateNextResetAt(User $user): void
  {
    $user->refresh();
    User::withoutEvents(fn () => $this->trafficResetService->rescheduleUser($user));
  }
}
