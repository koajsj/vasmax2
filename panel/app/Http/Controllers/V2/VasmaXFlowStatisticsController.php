<?php

namespace App\Http\Controllers\V2;

use App\Models\User;
use App\Services\Auth\AdminAccess;
use App\Services\VasmaX\AuditCsv;
use App\Services\VasmaX\FlowStatistics;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class VasmaXFlowStatisticsController
{
    public function devices(Request $request, FlowStatistics $statistics): JsonResponse
    {
        $actor = $request->user('sanctum');
        $target = $request->route('userId');
        abort_unless($actor instanceof User && ($target === null || $actor->is_admin), 403);
        if ($target !== null) {
            $account = User::query()->findOrFail($target, ['id', 'is_admin', 'is_staff']);
            abort_if($account->is_admin || $account->is_staff, 403);
        }

        $input = $request->validate([
            'device_id' => ['sometimes', 'string', 'regex:/\A[0-9a-f]{32}\z/', 'prohibits:device_ids'],
            'device_ids' => ['sometimes', 'array', 'list', 'min:1', 'max:20'],
            'device_ids.*' => ['required', 'distinct:strict', 'string', 'regex:/\A[0-9a-f]{32}\z/'],
        ]);
        return $this->response($statistics->devices((int) ($target ?? $actor->id), time(),
            $input['device_id'] ?? null, $input['device_ids'] ?? null));
    }

    public function domains(Request $request, FlowStatistics $statistics): JsonResponse
    {
        $now = time();
        $filters = $this->domainFilters($request, $now, $statistics->domainRetainedFrom($now));
        return $this->response($statistics->domains($filters, $now));
    }

    public function exportDomains(Request $request, FlowStatistics $statistics): StreamedResponse
    {
        abort_unless($request->isSecure() && $request->user()?->is_admin && AdminAccess::isFull($request->user()), 403);
        $now = time();
        $filters = $this->domainFilters($request, $now, $statistics->domainRetainedFrom($now));
        $report = $statistics->domains(array_replace($filters, ['page' => 1, 'per_page' => 5000]), $now);
        abort_if($report['has_more'], 413, '请缩小筛选范围，一次最多导出 5000 个域名。');

        $columns = [
            'row_type', 'domain', 'period_from_utc', 'period_to_utc', 'export_requested_at_utc', 'measurement_status',
            'upload_bytes', 'download_bytes', 'xray_endpoint_upload_bytes', 'xray_endpoint_download_bytes',
            'uncertain_upload_bytes', 'uncertain_download_bytes',
        ];
        $rows = static function () use ($report, $now, $columns): iterable {
            $window = [
                'period_from_utc' => $report['period_from'],
                'period_to_utc' => $report['period_to'],
                'export_requested_at_utc' => gmdate('c', $now),
            ];
            foreach ($report['rows'] as $row) {
                $entry = ['row_type' => 'domain'] + $window + $row;
                yield array_map(static fn (string $name) => $entry[$name] ?? null, $columns);
            }
            $entry = ['row_type' => 'unknown'] + $window + $report['unknown'];
            yield array_map(static fn (string $name) => $entry[$name] ?? null, $columns);
        };
        return AuditCsv::download('vasmax-domain-traffic-' . gmdate('Ymd-His', $now) . '.csv', $columns, $rows());
    }

    private function domainFilters(Request $request, int $now, string $retainedFrom): array
    {
        $earliest = max($retainedFrom, gmdate('Y-m-d', $now - 86400));
        return $request->validate([
            'period' => ['sometimes', 'in:daily,monthly,total'],
            'core' => ['sometimes', 'in:xray,sing-box'],
            'server_id' => ['sometimes', 'integer', 'min:1'],
            'user_id' => ['sometimes', 'integer', 'between:1,2147483647'],
            'device_id' => ['sometimes', 'string', 'regex:/\A[0-9a-f]{32}\z/'],
            'page' => ['sometimes', 'integer', 'between:1,10000'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'period_to' => ['sometimes', 'string', Rule::in([$earliest, gmdate('Y-m-d', $now)])],
        ]);
    }

    private function response(array $data): JsonResponse
    {
        return new JsonResponse(['data' => $data], 200, ['Cache-Control' => 'private, no-store']);
    }
}
