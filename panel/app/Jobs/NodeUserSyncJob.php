<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\NodeSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class NodeUserSyncJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 2;
    public $timeout = 10;

    public function __construct(
        private readonly int $userId,
        private readonly string $action,
        private readonly ?int $oldGroupId = null
    ) {
        $this->onQueue('node_sync');
    }

    public function handle(): void
    {
        if ($this->oldGroupId) {
            NodeSyncService::notifyUserRemovedFromGroup($this->userId, $this->oldGroupId);
        }
        if ($this->action === 'updated' || $this->action === 'created') {
            $user = User::find($this->userId);
            if ($user) {
                NodeSyncService::notifyUserChanged($user);
            }
        }
    }
}
