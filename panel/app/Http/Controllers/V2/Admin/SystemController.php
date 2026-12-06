<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAuditLog;
use App\Utils\CacheKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Laravel\Horizon\Contracts\JobRepository;
use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\MetricsRepository;
use Laravel\Horizon\Contracts\SupervisorRepository;
use Laravel\Horizon\Contracts\WorkloadRepository;
use Laravel\Horizon\WaitTimeCalculator;
use App\Helpers\ResponseEnum;

class SystemController extends Controller
{
    public function getSystemStatus()
    {
        $data = [
            'schedule' => $this->getScheduleStatus(),
            'horizon' => $this->getHorizonStatus(),
            'schedule_last_runtime' => Cache::get(CacheKey::get('SCHEDULE_LAST_CHECK_AT', null)),
        ];
        return $this->success($data);
    }

    public function maintenanceStatus()
    {
        // The managed VPS mounts this directory read-only. It contains only a health summary.
        $path = '/run/vasmax2-ops/summary.json';
        $contents = is_file($path) ? file_get_contents($path, length: 4096) : false;
        $report = $contents === false ? null : json_decode($contents, true);
        $expires = $report['certificate_expires_at'] ?? null;
        $certificate = match (true) {
            !is_int($expires) => 'unknown',
            $expires <= time() => 'expired',
            $expires <= time() + 14 * 86400 => 'expiring',
            default => 'valid_at_check',
        };

        return $this->success([
            'checked_at' => $report['checked_at'] ?? null,
            'revision' => $report['revision'] ?? null,
            'certificate_expires_at' => $expires,
            'certificate' => $certificate,
            'sealed_backup' => $report['sealed_backup'] ?? null,
            'resource_profile' => $report['resource_profile'] ?? null,
            'redis_used_bytes' => $report['redis_used_bytes'] ?? null,
            'redis_limit_bytes' => $report['redis_limit_bytes'] ?? null,
            'redis_oom_replies' => $report['redis_oom_replies'] ?? null,
            'redis_last_aof_cow_bytes' => $report['redis_last_aof_cow_bytes'] ?? null,
            'schedule_running' => $this->getScheduleStatus(),
            'queue_running' => $this->getHorizonStatus(),
        ])->header('Cache-Control', 'no-store');
    }

    public function getQueueWorkload(WorkloadRepository $workload)
    {
        return $this->success(collect($workload->get())->sortBy('name')->values()->toArray());
    }

    protected function getScheduleStatus(): bool
    {
        return (time() - 120) < Cache::get(CacheKey::get('SCHEDULE_LAST_CHECK_AT', null));
    }

    protected function getHorizonStatus(): bool
    {
        if (!$masters = app(MasterSupervisorRepository::class)->all()) {
            return false;
        }

        return collect($masters)->contains(function ($master) {
            return $master->status === 'paused';
        }) ? false : true;
    }

    public function getQueueStats()
    {
        $data = [
            'failedJobs' => app(JobRepository::class)->countRecentlyFailed(),
            'jobsPerMinute' => app(MetricsRepository::class)->jobsProcessedPerMinute(),
            'pausedMasters' => $this->totalPausedMasters(),
            'periods' => [
                'failedJobs' => config('horizon.trim.recent_failed', config('horizon.trim.failed')),
                'recentJobs' => config('horizon.trim.recent'),
            ],
            'processes' => $this->totalProcessCount(),
            'queueWithMaxRuntime' => app(MetricsRepository::class)->queueWithMaximumRuntime(),
            'queueWithMaxThroughput' => app(MetricsRepository::class)->queueWithMaximumThroughput(),
            'recentJobs' => app(JobRepository::class)->countRecent(),
            'status' => $this->getHorizonStatus(),
            'wait' => collect(app(WaitTimeCalculator::class)->calculate())->take(1),
        ];
        return $this->success($data);
    }

    /**
     * Get the total process count across all supervisors.
     *
     * @return int
     */
    protected function totalProcessCount()
    {
        $supervisors = app(SupervisorRepository::class)->all();

        return collect($supervisors)->reduce(function ($carry, $supervisor) {
            return $carry + collect($supervisor->processes)->sum();
        }, 0);
    }

    /**
     * Get the number of master supervisors that are currently paused.
     *
     * @return int
     */
    protected function totalPausedMasters()
    {
        if (!$masters = app(MasterSupervisorRepository::class)->all()) {
            return 0;
        }

        return collect($masters)->filter(function ($master) {
            return $master->status === 'paused';
        })->count();
    }

    public function getAuditLog(Request $request)
    {
        $input = $request->validate([
            'current' => ['sometimes', 'integer', 'between:1,10000'],
            'page_size' => ['sometimes', 'integer', 'between:1,100'],
            'action' => ['nullable', 'string', 'max:255'],
            'admin_id' => ['nullable', 'integer', 'min:1'],
            'keyword' => ['nullable', 'string', 'max:100'],
        ]);
        $page = AdminAuditLog::query()->with('admin:id,email')
            ->when($input['action'] ?? null, fn ($query, $action) => $query->where('action', $action))
            ->when($input['admin_id'] ?? null, fn ($query, $id) => $query->where('admin_id', $id))
            ->when($input['keyword'] ?? null, function ($query, $keyword): void {
                $term = '%' . strtr($keyword, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
                $query->whereRaw("action LIKE ? ESCAPE '!'", [$term]);
            })
            ->orderByDesc('id')->paginate((int) ($input['page_size'] ?? 10),
                ['id', 'admin_id', 'action', 'method', 'uri', 'ip', 'created_at', 'updated_at'], 'current', (int) ($input['current'] ?? 1));

        return response(['data' => $page->items(), 'total' => $page->total()])
            ->header('Cache-Control', 'no-store, private');
    }

    public function getHorizonFailedJobs(Request $request, JobRepository $jobRepository)
    {
        $input = $request->validate([
            'current' => ['sometimes', 'integer', 'between:1,10000'],
            'page_size' => ['sometimes', 'integer', 'between:1,100'],
        ]);
        $current = (int) ($input['current'] ?? 1);
        $pageSize = (int) ($input['page_size'] ?? 20);
        $offset = ($current - 1) * $pageSize;

        $failedJobs = collect($jobRepository->getFailed())
            ->sortByDesc('failed_at')
            ->slice($offset, $pageSize)
            ->map(fn ($job): array => array_intersect_key((array) $job,
                array_flip(['id', 'name', 'connection', 'queue', 'failed_at'])))
            ->values();

        $total = $jobRepository->countFailed();

        return response()->json([
            'data' => $failedJobs,
            'total' => $total,
            'current' => $current,
            'page_size' => $pageSize,
        ]);
    }

}
