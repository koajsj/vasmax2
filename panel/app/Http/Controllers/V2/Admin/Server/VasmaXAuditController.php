<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Models\VasmaXAccessEvent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class VasmaXAuditController
{
    private const DEFAULT_WINDOW_SECONDS = 86400;
    private const MAX_WINDOW_SECONDS = 7 * 86400;
    private const CSV_LIMIT = 5000;
    private const COLUMNS = [
        'event_id', 'server_id', 'user_id', 'recorded_at', 'domain', 'target_ip', 'target_port', 'network',
        'source', 'measurement_status', 'upload_bytes', 'download_bytes', 'device_id', 'attribution_status', 'confidence',
    ];

    public function __invoke(Request $request): JsonResponse
    {
        [$query, $filters, $window] = $this->filtered($request);
        $page = (int) ($filters['page'] ?? 1);
        $perPage = (int) ($filters['per_page'] ?? 50);
        $results = $query->orderByDesc('recorded_at')->orderByDesc('id')->simplePaginate($perPage, self::COLUMNS, 'page', $page);

        return new JsonResponse([
            'data' => $results->items(),
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'has_more' => $results->hasMorePages(),
            ],
            'window' => $window,
        ], 200, ['Cache-Control' => 'no-store']);
    }

    public function domainSummary(Request $request): JsonResponse
    {
        [$query, $filters, $window] = $this->filtered($request);
        abort_unless(isset($filters['domain']), 422, 'A domain is required');
        $summary = $query->toBase()->selectRaw(
            'COUNT(*) AS accepted_events, MIN(recorded_at) AS first_seen_at, MAX(recorded_at) AS last_seen_at, COUNT(DISTINCT user_id) AS users'
        )->first();

        return new JsonResponse(['data' => [
            'domain' => strtolower(rtrim($filters['domain'], '.')),
            'accepted_events' => (int) $summary->accepted_events,
            'first_seen_at' => $summary->first_seen_at !== null ? (int) $summary->first_seen_at : null,
            'last_seen_at' => $summary->last_seen_at !== null ? (int) $summary->last_seen_at : null,
            'users' => (int) $summary->users,
            'upload_bytes' => null,
            'download_bytes' => null,
            'measurement_status' => 'unavailable',
        ], 'window' => $window], 200, ['Cache-Control' => 'no-store']);
    }

    public function export(Request $request): StreamedResponse
    {
        [$query] = $this->filtered($request);
        $query->orderByDesc('recorded_at')->orderByDesc('id');
        abort_if((clone $query)->offset(self::CSV_LIMIT)->limit(1)->exists(), 413, 'Narrow the filters to export at most 5000 events');

        return response()->streamDownload(function () use ($query): void {
            $output = fopen('php://output', 'w');
            fputcsv($output, self::COLUMNS, ',', '"', '');
            foreach ($query->limit(self::CSV_LIMIT)->cursor() as $event) {
                $columns = array_map(fn (string $name) => $event->{$name}, self::COLUMNS);
                fputcsv($output, $columns, ',', '"', '');
            }
            fclose($output);
        }, 'vasmax-access-events.csv', [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** @return array{Builder, array, array} */
    private function filtered(Request $request): array
    {
        abort_unless($request->isSecure(), 400, 'HTTPS required');
        $filters = Validator::make($request->query(), [
            'server_id' => ['required', 'integer', 'min:1'],
            'user_id' => ['sometimes', 'required', 'integer', 'min:1', 'max:2147483647'],
            'domain' => ['sometimes', 'required', 'string', 'max:253', 'regex:/\A[a-zA-Z0-9.-]+\z/'],
            'target_ip' => ['sometimes', 'required', 'ip'],
            'network' => ['sometimes', 'required', 'in:tcp,udp'],
            'device_id' => ['sometimes', 'required', 'string', 'regex:/\A[0-9a-f]{32}\z/'],
            'attribution_status' => ['sometimes', 'required', 'in:user_node_reported,device_node_reported,device_unverified'],
            'from' => ['sometimes', 'required', 'integer', 'min:1'],
            'to' => ['sometimes', 'required', 'integer', 'min:1'],
            'page' => ['sometimes', 'required', 'integer', 'min:1', 'max:1000'],
            'per_page' => ['sometimes', 'required', 'integer', 'min:1', 'max:100'],
        ])->validate();

        $now = now()->timestamp;
        $to = (int) ($filters['to'] ?? $now);
        $from = (int) ($filters['from'] ?? $to - self::DEFAULT_WINDOW_SECONDS);
        $retainedFrom = $now - VasmaXAccessEvent::retentionSeconds();
        abort_if($to < $retainedFrom || $to > $now + VasmaXAccessEvent::MAX_FUTURE_SECONDS
            || $from > $to || $to - $from > self::MAX_WINDOW_SECONDS, 422,
            'Use a date window of at most seven days within the audit retention period');
        $from = max($from, $retainedFrom);

        $query = VasmaXAccessEvent::query()
            ->where('server_id', (int) $filters['server_id'])
            ->whereBetween('recorded_at', [$from, $to]);
        if (isset($filters['user_id'])) {
            $query->where('user_id', (int) $filters['user_id']);
        }

        if (isset($filters['domain'])) {
            $query->where('domain', strtolower(rtrim($filters['domain'], '.')));
        }
        foreach (['target_ip', 'network', 'device_id', 'attribution_status'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, $filters[$field]);
            }
        }

        return [$query, $filters, ['from' => $from, 'to' => $to]];
    }
}
