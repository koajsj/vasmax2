<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\TrafficResetLog;
use App\Services\TrafficResetService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

/**
 * 流量重置管理控制器
 */
class TrafficResetController extends Controller
{
  private TrafficResetService $trafficResetService;

  public function __construct(TrafficResetService $trafficResetService)
  {
    $this->trafficResetService = $trafficResetService;
  }

  /**
   * 获取流量重置日志列表
   */
  public function logs(Request $request): JsonResponse
  {
    $filters = $request->validate([
      'user_id' => 'nullable|integer|min:1',
      'user_email' => 'nullable|string|max:255',
      'reset_type' => 'nullable|string|in:' . implode(',', array_keys(TrafficResetLog::getResetTypeNames())),
      'trigger_source' => 'nullable|string|in:' . implode(',', array_keys(TrafficResetLog::getSourceNames())),
      'start_date' => 'nullable|date',
      'end_date' => ['nullable', 'date', ...($request->filled('start_date') ? ['after_or_equal:start_date'] : [])],
      'per_page' => 'nullable|integer|min:1|max:200',
      'page' => 'nullable|integer|min:1',
    ]);

    $query = TrafficResetLog::with(['user:id,username,email'])
      ->orderByDesc('reset_time')->orderByDesc('id');

    // 筛选条件
    if (isset($filters['user_id'])) {
      $query->where('user_id', $filters['user_id']);
    }

    if (isset($filters['user_email'])) {
      $query->whereHas('user', function ($query) use ($filters) {
        $query->where('email', 'like', '%' . $filters['user_email'] . '%');
      });
    }

    if (isset($filters['reset_type'])) {
      $query->where('reset_type', $filters['reset_type']);
    }

    if (isset($filters['trigger_source'])) {
      $query->where('trigger_source', $filters['trigger_source']);
    }

    if (isset($filters['start_date'])) {
      $query->where('reset_time', '>=', CarbonImmutable::parse($filters['start_date'])->startOfDay());
    }

    if (isset($filters['end_date'])) {
      $query->where('reset_time', '<', CarbonImmutable::parse($filters['end_date'])->addDay()->startOfDay());
    }

    $logs = $query->paginate((int) ($filters['per_page'] ?? 20), page: (int) ($filters['page'] ?? 1));

    // 格式化数据
    $formattedLogs = $logs->getCollection()->map(function (TrafficResetLog $log) {
      return [
        'id' => $log->id,
        'user_id' => $log->user_id,
        'user_email' => $log->user?->email,
        'username' => $log->user?->username,
        'reset_type' => $log->reset_type,
        'reset_type_name' => $log->getResetTypeName(),
        'reset_time' => $log->reset_time,
        'old_traffic' => [
          'upload' => $log->old_upload,
          'download' => $log->old_download,
          'total' => $log->old_total,
          'formatted' => $log->formatTraffic($log->old_total),
        ],
        'new_traffic' => [
          'upload' => $log->new_upload,
          'download' => $log->new_download,
          'total' => $log->new_total,
          'formatted' => $log->formatTraffic($log->new_total),
        ],
        'trigger_source' => $log->trigger_source,
        'trigger_source_name' => $log->getSourceName(),
        'metadata' => $log->metadata,
        'created_at' => $log->created_at,
      ];
    });

    return response()->json([
      'data' => $formattedLogs->toArray(),
      'pagination' => [
        'current_page' => $logs->currentPage(),
        'last_page' => $logs->lastPage(),
        'per_page' => $logs->perPage(),
        'total' => $logs->total(),
      ],
    ]);
  }

  /**
   * 获取流量重置统计信息
   */
  public function stats(Request $request): JsonResponse
  {
    $filters = $request->validate([
      'days' => 'nullable|integer|min:1|max:365',
    ]);

    $startDate = now()->subDays((int) ($filters['days'] ?? 30))->startOfDay();

    $stats = [
      'total_resets' => TrafficResetLog::where('reset_time', '>=', $startDate)->count(),
      'auto_resets' => TrafficResetLog::where('reset_time', '>=', $startDate)
        ->where('trigger_source', TrafficResetLog::SOURCE_AUTO)
        ->count(),
      'manual_resets' => TrafficResetLog::where('reset_time', '>=', $startDate)
        ->where('trigger_source', TrafficResetLog::SOURCE_MANUAL)
        ->count(),
      'cron_resets' => TrafficResetLog::where('reset_time', '>=', $startDate)
        ->where('trigger_source', TrafficResetLog::SOURCE_CRON)
        ->count(),
    ];

    return response()->json([
      'data' => $stats
    ]);
  }

  /**
   * 手动重置用户流量
   */
  public function resetUser(Request $request): JsonResponse
  {
    $data = $request->validate([
      'user_id' => 'required|integer|exists:v2_user,id',
      'confirm' => 'required|accepted',
      'expected_reset_count' => 'sometimes|integer|min:0',
      'reason' => 'nullable|string|max:255',
    ]);

    $user = User::findOrFail($data['user_id']);
    abort_if($user->is_admin || $user->is_staff || $user->closed_at !== null, 403);
    if (!$this->trafficResetService->canReset($user)) {
      return response()->json(['message' => __('traffic_reset.user_cannot_reset')], 400);
    }

    $success = $this->trafficResetService->manualReset($user, [
      'expected_reset_count' => (int) ($data['expected_reset_count'] ?? $user->reset_count),
      'reason' => $data['reason'] ?? null,
    ], $request->user());
    if (!$success) {
      return response()->json(['message' => __('traffic_reset.reset_failed')], 409);
    }

    return response()->json([
      'message' => __('traffic_reset.reset_success'),
      'data' => [
        'user_id' => $user->id,
        'email' => $user->email,
        'reset_count' => (int) $user->reset_count,
        'reset_time' => CarbonImmutable::createFromTimestamp($user->last_reset_at, config('app.timezone')),
        'next_reset_at' => $user->next_reset_at,
      ],
    ]);
  }



  /**
   * 获取用户重置历史
   */
  public function userHistory(Request $request, int $userId): JsonResponse
  {
    $filters = $request->validate([
      'limit' => 'nullable|integer|min:1|max:50',
    ]);

    $user = User::findOrFail($userId);
    $limit = (int) ($filters['limit'] ?? 10);

    $history = $this->trafficResetService->getUserResetHistory($user, $limit);

    /** @var \Illuminate\Database\Eloquent\Collection<int, \App\Models\TrafficResetLog> $history */
    $data = $history->map(function (TrafficResetLog $log) {
      return [
        'id' => $log->id,
        'reset_type' => $log->reset_type,
        'reset_type_name' => $log->getResetTypeName(),
        'reset_time' => $log->reset_time,
        'old_traffic' => [
          'upload' => $log->old_upload,
          'download' => $log->old_download,
          'total' => $log->old_total,
          'formatted' => $log->formatTraffic($log->old_total),
        ],
        'trigger_source' => $log->trigger_source,
        'trigger_source_name' => $log->getSourceName(),
        'metadata' => $log->metadata,
      ];
    });

    return response()->json([
      "data" => [
        'user' => [
          'id' => $user->id,
          'email' => $user->email,
          'reset_count' => $user->reset_count,
          'last_reset_at' => $user->last_reset_at,
          'next_reset_at' => $user->next_reset_at,
        ],
        'history' => $data,
      ]
    ]);
  }


}
