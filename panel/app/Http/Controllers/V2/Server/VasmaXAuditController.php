<?php

namespace App\Http\Controllers\V2\Server;

use App\Models\Server;
use App\Models\User;
use App\Models\VasmaXAccessEvent;
use App\Models\VasmaXDevice;
use App\Models\VasmaXNodeCredential;
use App\Services\VasmaX\SignedNodeRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class VasmaXAuditController
{
    private const MAX_EVENTS = 100;

    public function __construct(private readonly SignedNodeRequest $signedRequests)
    {
    }

    public function __invoke(Request $request): JsonResponse
    {
        $data = $this->signedRequests->execute($request, 65536, function (VasmaXNodeCredential $credential, string $body, int $now): array {
            return $this->ingest((int) $credential->server_id, $this->events($body), $now);
        });

        return new JsonResponse(['data' => $data], 200, ['Cache-Control' => 'no-store']);
    }

    private function ingest(int $serverId, array $events, int $now): array
    {
        $server = Server::query()->findOrFail($serverId, ['id', 'group_ids']);
        $userIds = array_unique(array_column($events, 'user_id'));
        $owned = User::query()->whereIn('id', $userIds)
            ->whereIn('group_id', $server->group_ids ?? [])->pluck('id')->flip();
        $historical = DB::table('v2_vasmax_node_authorized_users')->where('server_id', $serverId)
            ->whereIn('user_id', $userIds)->pluck('first_offered_at', 'user_id');
        $deviceIds = array_values(array_unique(array_filter(array_column($events, 'device_id'))));
        $devicesOnNode = DB::table('v2_vasmax_node_device_apply')->where('server_id', $serverId)
            ->whereIn('device_id', $deviceIds)->pluck('device_id');
        $devices = VasmaXDevice::query()->whereIn('id', $devicesOnNode)->pluck('user_id', 'id');

        $notOwned = 0;
        $outsideWindow = 0;
        $unverifiedDevices = 0;
        $rows = [];
        foreach ($events as $event) {
            if ($event['recorded_at'] < $now - VasmaXAccessEvent::retentionSeconds()
                || $event['recorded_at'] > $now + VasmaXAccessEvent::MAX_FUTURE_SECONDS) {
                ++$outsideWindow;
                continue;
            }

            $firstOffered = $historical->get($event['user_id']);
            if (!$owned->has($event['user_id']) && ($firstOffered === null
                || (int) $firstOffered > $event['recorded_at'] + VasmaXAccessEvent::MAX_FUTURE_SECONDS)) {
                ++$notOwned;
                continue;
            }

            $deviceId = $event['device_id'];
            $deviceOwned = $deviceId !== null && (int) $devices->get($deviceId) === $event['user_id'];
            if ($deviceId !== null && !$deviceOwned) {
                ++$unverifiedDevices;
            }
            $event['device_id'] = $deviceOwned ? $deviceId : null;
            $rows[] = $event + [
                'server_id' => $serverId,
                'source' => 'xray_access',
                'confidence' => 'node_reported',
                'attribution_status' => $deviceOwned ? 'device_node_reported'
                    : ($deviceId !== null ? 'device_unverified' : 'user_node_reported'),
                'measurement_status' => 'unavailable',
                'upload_bytes' => null,
                'download_bytes' => null,
            ];
        }

        $accepted = 0;
        // Keep the number of bound parameters below SQLite's lower historical limit.
        foreach (array_chunk($rows, 50) as $chunk) {
            $accepted += VasmaXAccessEvent::query()->insertOrIgnore($chunk);
        }

        return [
            'accepted' => $accepted,
            'duplicates' => count($rows) - $accepted,
            'skipped' => $notOwned + $outsideWindow,
            'skipped_not_owned' => $notOwned,
            'skipped_outside_window' => $outsideWindow,
            'unverified_devices' => $unverifiedDevices,
        ];
    }

    private function events(string $body): array
    {
        $payload = json_decode($body, false, 6);
        $events = $payload->events ?? null;
        abort_unless(is_object($payload) && count(get_object_vars($payload)) === 1
            && is_array($events) && count($events) >= 1 && count($events) <= self::MAX_EVENTS,
            422, 'Expected between 1 and 100 access events');

        $validated = [];
        foreach ($events as $event) {
            abort_unless(is_object($event) && in_array(count(get_object_vars($event)), [7, 8], true)
                && is_string($event->id ?? null) && preg_match('/\A[0-9a-f]{64}\z/', $event->id)
                && is_int($event->user_id ?? null) && $event->user_id >= 1 && $event->user_id <= 2147483647
                && is_int($event->recorded_at ?? null) && $event->recorded_at > 0
                && is_int($event->target_port ?? null) && $event->target_port >= 1 && $event->target_port <= 65535
                && in_array($event->network ?? null, ['tcp', 'udp'], true)
                && (!property_exists($event, 'device_id') || (is_string($event->device_id)
                    && preg_match('/\A[0-9a-f]{32}\z/', $event->device_id)))
                && property_exists($event, 'domain') && property_exists($event, 'target_ip')
                && $this->validDestination($event->domain, $event->target_ip), 422, 'Invalid access event');

            $validated[] = [
                'event_id' => $event->id,
                'user_id' => $event->user_id,
                'recorded_at' => $event->recorded_at,
                'domain' => $event->domain,
                'target_ip' => $event->target_ip,
                'target_port' => $event->target_port,
                'network' => $event->network,
                'device_id' => $event->device_id ?? null,
            ];
        }

        return $validated;
    }

    private function validDestination(mixed $domain, mixed $ip): bool
    {
        if ($domain === null && $ip === null) {
            return false;
        }

        if ($domain !== null && (!is_string($domain) || strlen($domain) > 253
            || filter_var($domain, FILTER_VALIDATE_IP) !== false
            || !preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\z/', $domain))) {
            return false;
        }

        return $ip === null || (is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false);
    }
}
