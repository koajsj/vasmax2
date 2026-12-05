<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\V2\VasmaXConnectionController;
use App\Models\Server;
use App\Models\StatServer;
use App\Models\StatUser;
use App\Models\User;
use App\Services\StatisticalService;
use Illuminate\Http\Request;

class StatController extends Controller
{
    private $service;
    public function __construct(StatisticalService $service)
    {
        $this->service = $service;
    }
    public function getOverride(VasmaXConnectionController $connections)
    {
        // 获取在线节点数
        $onlineNodes = Server::all()->filter(function ($server) {
            return !!$server->is_online;
        })->count();
        $online = $connections->inventory()['metrics'];

        // 获取今日流量统计
        $todayStart = strtotime('today');
        $todayTraffic = StatServer::where('record_at', '>=', $todayStart)
            ->where('record_at', '<', time())
            ->selectRaw('SUM(u) as upload, SUM(d) as download, SUM(u + d) as total')
            ->first();

        // 获取本月流量统计
        $monthStart = strtotime(date('Y-m-1'));
        $monthTraffic = StatServer::where('record_at', '>=', $monthStart)
            ->where('record_at', '<', time())
            ->selectRaw('SUM(u) as upload, SUM(d) as download, SUM(u + d) as total')
            ->first();

        // 获取总流量统计
        $totalTraffic = StatServer::selectRaw('SUM(u) as upload, SUM(d) as download, SUM(u + d) as total')
            ->first();

        return [
            'data' => [
                'month_register_total' => User::where('created_at', '>=', strtotime(date('Y-m-1')))
                    ->where('created_at', '<', time())
                    ->count(),
                'online_nodes' => $onlineNodes,
                'online_devices' => $online['online_devices'],
                'online_users' => $online['online_users'],
                'today_traffic' => [
                    'upload' => $todayTraffic->upload,
                    'download' => $todayTraffic->download,
                    'total' => $todayTraffic->total
                ],
                'month_traffic' => [
                    'upload' => $monthTraffic->upload,
                    'download' => $monthTraffic->download,
                    'total' => $monthTraffic->total
                ],
                'total_traffic' => [
                    'upload' => $totalTraffic->upload,
                    'download' => $totalTraffic->download,
                    'total' => $totalTraffic->total
                ]
            ]
        ];
    }

    public function getServerLastRank()
    {
        $data = $this->service->getServerRank('today');
        return $this->success(data: $data);
    }
    // 获取昨日节点流量排行
    public function getServerYesterdayRank()
    {
        $data = $this->service->getServerRank('yesterday');
        return $this->success($data);
    }

    public function getStatUser(Request $request)
    {
        $data = $request->validate([
            'user_id' => 'required|integer|min:1',
            'pageSize' => 'sometimes|integer|min:1|max:200',
            'page' => 'sometimes|integer|min:1|max:10000',
        ]);

        $records = StatUser::orderByDesc('record_at')
            ->where('user_id', $data['user_id'])
            ->paginate((int) ($data['pageSize'] ?? 10), page: (int) ($data['page'] ?? 1));
        return [
            'data' => $records->items(),
            'total' => $records->total(),
        ];
    }

    public function getStatRecord(Request $request)
    {
        $request->validate(['type' => 'required|in:register_count']);
        $end = time();
        $this->service->setStartAt($end - 90 * 86400);
        $this->service->setEndAt($end);
        return $this->success($this->service->getAccountStatRecords());
    }

    public function getRanking(Request $request)
    {
        $data = $request->validate([
            'type' => 'required|in:server_traffic_rank,user_consumption_rank',
            'limit' => 'sometimes|integer|min:1|max:100',
            'start_time' => 'sometimes|required_with:end_time|integer|min:1',
            'end_time' => 'sometimes|required_with:start_time|integer|gt:start_time',
        ]);
        abort_if(isset($data['start_time']) !== isset($data['end_time']), 422, '请提供完整的排行日期范围');
        $end = (int) ($data['end_time'] ?? time());
        $start = (int) ($data['start_time'] ?? $end - 7 * 86400);
        abort_if($end > time() || $end - $start > 90 * 86400, 422, '排行日期范围最多为 90 天');

        $this->service->setStartAt($start);
        $this->service->setEndAt($end);
        return $this->success($this->service->getRanking($data['type'], (int) ($data['limit'] ?? 20)));
    }

    /**
     * Get account and traffic statistics
     */
    public function getStats(VasmaXConnectionController $connections)
    {
        $currentMonthStart = strtotime(date('Y-m-01'));
        $todayStart = strtotime('today');
        $lastMonthStart = strtotime('-1 month', $currentMonthStart);
        // 获取在线节点数
        $onlineNodes = Server::all()->filter(function ($server) {
            return !!$server->is_online;
        })->count();

        $online = $connections->inventory()['metrics'];

        // 获取今日流量统计
        $todayTraffic = StatServer::where('record_at', '>=', $todayStart)
            ->where('record_at', '<', time())
            ->selectRaw('SUM(u) as upload, SUM(d) as download, SUM(u + d) as total')
            ->first();

        // 获取本月流量统计
        $monthTraffic = StatServer::where('record_at', '>=', $currentMonthStart)
            ->where('record_at', '<', time())
            ->selectRaw('SUM(u) as upload, SUM(d) as download, SUM(u + d) as total')
            ->first();

        // 获取总流量统计
        $totalTraffic = StatServer::selectRaw('SUM(u) as upload, SUM(d) as download, SUM(u + d) as total')
            ->first();

        // Current month new users
        $currentMonthNewUsers = User::where('created_at', '>=', $currentMonthStart)
            ->where('created_at', '<', time())
            ->count();

        // Total users
        $totalUsers = User::count();

        // Active users (users with valid subscription)
        $activeUsers = User::query()->where('banned', false)
            ->whereNull('suspended_at')->whereNull('closed_at')
            ->where(fn ($query) => $query->where('expired_at', '>', time())->orWhereNull('expired_at'))
            ->count();

        // Previous month users for growth calculation
        $lastMonthNewUsers = User::where('created_at', '>=', $lastMonthStart)
            ->where('created_at', '<', $currentMonthStart)
            ->count();

        $userGrowth = $lastMonthNewUsers > 0 ? round(($currentMonthNewUsers - $lastMonthNewUsers) / $lastMonthNewUsers * 100, 1) : null;

        return [
            'data' => [
                // 用户相关
                'currentMonthNewUsers' => $currentMonthNewUsers,
                'totalUsers' => $totalUsers,
                'activeUsers' => $activeUsers,
                'userGrowth' => $userGrowth,
                'onlineUsers' => $online['online_users'],
                'onlineDevices' => $online['online_devices'],

                // 节点相关
                'onlineNodes' => $onlineNodes,

                // 流量统计
                'todayTraffic' => [
                    'upload' => $todayTraffic->upload,
                    'download' => $todayTraffic->download,
                    'total' => $todayTraffic->total
                ],
                'monthTraffic' => [
                    'upload' => $monthTraffic->upload,
                    'download' => $monthTraffic->download,
                    'total' => $monthTraffic->total
                ],
                'totalTraffic' => [
                    'upload' => $totalTraffic->upload,
                    'download' => $totalTraffic->download,
                    'total' => $totalTraffic->total
                ]
            ]
        ];
    }

    /**
     * Get traffic ranking data for nodes or users
     * 
     * @param Request $request
     * @return array
     */
    public function getTrafficRank(Request $request)
    {
        $data = $request->validate([
            'type' => 'required|in:node,user',
            'start_time' => 'nullable|integer|min:1000000000',
            'end_time' => 'nullable|integer|min:1000000000',
        ]);

        $type = $data['type'];
        $now = time();
        $endDate = (int) ($data['end_time'] ?? $now);
        $startDate = (int) ($data['start_time'] ?? $endDate - 7 * 86400);
        abort_if(
            $endDate > $now || $startDate >= $endDate || $endDate - $startDate > 90 * 86400,
            422,
            '结束日期须晚于开始日期且不能在未来，查询区间最多 90 天。',
        );
        $previousStartDate = $startDate - ($endDate - $startDate);
        $previousEndDate = $startDate;

        if ($type === 'node') {
            $currentData = StatServer::dailyByOriginalKey($startDate, $endDate + 1)
                ->selectRaw('server_id as id, server_type, SUM(u) + SUM(d) as value')
                ->orderByDesc('value')->orderBy('server_type')->orderBy('server_id')->limit(10)->get();

            $previousData = StatServer::dailyByOriginalKey($previousStartDate, $previousEndDate)
                ->selectRaw('server_id as id, server_type, SUM(u) + SUM(d) as value')
                ->whereIn('server_id', $currentData->pluck('id'))->get()
                ->keyBy(fn (StatServer $row): string => "{$row->server_type}:{$row->id}");

        } else {
            // Get user traffic data
            $currentData = StatUser::selectRaw('user_id as id, SUM(u + d) as value')
                ->where('record_at', '>=', $startDate)
                ->where('record_at', '<=', $endDate)
                ->groupBy('user_id')
                ->orderBy('value', 'DESC')
                ->limit(10)
                ->get();

            // Get previous period data for comparison
            $previousData = StatUser::selectRaw('user_id as id, SUM(u + d) as value')
                ->where('record_at', '>=', $previousStartDate)
                ->where('record_at', '<', $previousEndDate)
                ->whereIn('user_id', $currentData->pluck('id'))
                ->groupBy('user_id')
                ->get()
                ->keyBy('id');
        }

        $result = [];
        $names = $type === 'user' ? User::whereIn('id', $currentData->pluck('id'))
            ->get(['id', 'username', 'email'])->mapWithKeys(fn (User $user) => [$user->id => $user->username ?? $user->email])
            : [];

        foreach ($currentData as $row) {
            $key = $type === 'node' ? "{$row->server_type}:{$row->id}" : (string) $row->id;
            $previousValue = $previousData[$key]->value ?? 0;
            $change = $previousValue > 0 ? round(($row->value - $previousValue) / $previousValue * 100, 1) : 0;

            $result[] = [
                'id' => $key,
                'name' => $type === 'node' ? "历史记录 {$row->server_type} #{$row->id}" : ($names[$row->id] ?? "User {$row->id}"),
                ...($type === 'node' ? [
                    'server_id' => $row->id,
                    'server_type' => $row->server_type,
                    'attribution_status' => StatServer::ATTRIBUTION,
                ] : []),
                'value' => $row->value,
                'previousValue' => $previousValue,
                'change' => $change,
                'timestamp' => date('c', $endDate)
            ];
        }

        return [
            'timestamp' => date('c'),
            'data' => $result
        ];
    }
}
