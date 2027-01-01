<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Models\StatServer;
use App\Models\VasmaXNodeCredential;
use App\Services\Auth\WebCredentials;
use App\Services\ServerService;
use App\Services\VasmaX\AccountPolicy;
use App\Services\VasmaX\FlowPolicy;
use App\Services\VasmaX\TrafficCutover;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class VasmaXMaintenanceController extends Controller
{
    public function show(int $id): JsonResponse
    {
        $node = Server::findOrFail($id);
        $today = gmdate('Y-m-d');
        $start = strtotime($today . ' UTC');
        $signed = DB::table('v2_vasmax_traffic_events')->where('server_id', $id)
            ->where('collected_at', '>=', $start)->where('collected_at', '<', $start + 86400)
            ->selectRaw('SUM(upload_bytes) AS upload_bytes, SUM(download_bytes) AS download_bytes')->first();
        $flow = DB::table('v2_vasmax_flow_domain_days')->where('server_id', $id)->where('day', $today)
            ->selectRaw('CASE WHEN SUM(upload_bytes + download_bytes) > 0 THEN SUM(upload_bytes) END AS upload_bytes,
                CASE WHEN SUM(upload_bytes + download_bytes) > 0 THEN SUM(download_bytes) END AS download_bytes,
                SUM(uncertain_upload_bytes + uncertain_download_bytes) AS uncertain_bytes,
                SUM(xray_endpoint_upload_bytes) AS xray_endpoint_upload_bytes,
                SUM(xray_endpoint_download_bytes) AS xray_endpoint_download_bytes,
                SUM(CASE WHEN core = ? THEN upload_bytes + download_bytes - xray_endpoint_upload_bytes - xray_endpoint_download_bytes END) AS xray_pipe_bytes', ['xray'])->first();
        $credential = VasmaXNodeCredential::whereKey($id)->first(['server_id', 'key_id', 'last_seen_at', 'revoked_at', 'flow_journal_from', 'signed_traffic_at', 'capabilities']);
        $managed = $credential !== null && $credential->revoked_at === null;
        $core = FlowPolicy::requiredCore($node);
        $state = DB::table('v2_vasmax_flow_state')->where(['server_id' => $id, 'core' => $core])->first();
        $now = time();
        return $this->success($node->only(['id', 'name', 'host', 'port', 'server_port', 'show', 'rate', 'group_ids', 'route_ids']) + [
            'protocol' => AccountPolicy::protocol($node),
            'required_core' => $core,
            'managed' => $managed,
            'mode' => FlowPolicy::enforcementMode($credential, $state),
            'online' => $managed ? $credential->last_seen_at >= $now - 180 && $credential->last_seen_at <= $now : null,
            'flow_accounting' => ServerService::usesFlowAccounting($credential),
            'traffic_cutover_pending' => $managed && TrafficCutover::pending($credential, $node),
            'maintenance_available' => $managed && $core !== null && (bool) config('vasmax.require_flow_core'),
            'drained' => $node->vasmax_drained_at !== null,
            'operation_id' => $node->vasmax_maintenance_operation,
            'maintenance_applied_at' => $node->vasmax_maintenance_applied_at === null ? null : (int) $node->vasmax_maintenance_applied_at,
            'maintenance_error' => $node->vasmax_maintenance_error,
            'upload_bytes' => null,
            'download_bytes' => null,
            'legacy_traffic_attribution' => StatServer::ATTRIBUTION,
            'signed_upload_bytes' => $signed->upload_bytes,
            'signed_download_bytes' => $signed->download_bytes,
            'managed_upload_bytes' => $flow->upload_bytes,
            'managed_download_bytes' => $flow->download_bytes,
            'managed_uncertain_bytes' => $flow->uncertain_bytes,
            'managed_xray_pipe_bytes' => $flow->xray_pipe_bytes,
            'managed_xray_endpoint_upload_bytes' => $flow->xray_endpoint_upload_bytes,
            'managed_xray_endpoint_download_bytes' => $flow->xray_endpoint_download_bytes,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function configure(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100', 'regex:/\A[^\p{Cc}]+\z/u'],
            'show' => ['sometimes', 'boolean'],
            'rate' => ['sometimes', 'required', 'numeric', 'between:0,' . Server::MAX_TRAFFIC_RATE],
            'group_ids' => ['sometimes', 'list', 'max:100'],
            'group_ids.*' => ['integer', 'distinct', 'min:1'],
            'route_ids' => ['sometimes', 'list', 'max:100'],
            'route_ids.*' => ['integer', 'distinct', 'min:1'],
        ]);
        if (isset($data['group_ids'])) {
            $data['group_ids'] = array_map('strval', $data['group_ids']);
        }
        DB::transaction(function () use ($request, $id, $data): void {
            ServerService::lockNodeReferences($data);
            // Signed flow ingestion and key rotation also lock credentials before the node.
            $credential = isset($data['rate'])
                ? VasmaXNodeCredential::whereKey($id)->lockForUpdate()->first(['server_id', 'flow_journal_from'])
                : null;
            $node = Server::lockForUpdate()->findOrFail($id);
            WebCredentials::lockSessionUser($request->user());
            if (isset($data['rate']) && (float) $data['rate'] !== (float) $node->rate) {
                abort_if(ServerService::usesFlowAccounting($credential), 422, '托管核心使用自身计量口径扣减额度，旧节点倍率不可在此模式下修改。');
            }
            abort_unless($node->update($data), 500, '节点配置保存失败。');
        });
        return $this->show($id);
    }

    public function maintenance(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['drained' => ['required', 'boolean']]);
        DB::transaction(function () use ($request, $id, $data): void {
            $node = Server::lockForUpdate()->findOrFail($id);
            WebCredentials::lockSessionUser($request->user());
            abort_unless(config('vasmax.require_flow_core') && FlowPolicy::requiredCore($node) !== null
                && VasmaXNodeCredential::whereKey($id)->whereNull('revoked_at')->exists(),
                409, '节点维护需要启用强制托管核心并配置签名身份。');

            $drained = (bool) $data['drained'];
            if (($node->vasmax_drained_at !== null) !== $drained) {
                $node->vasmax_drained_at = $drained ? time() : null;
                $node->vasmax_maintenance_operation = (string) Str::uuid();
                $node->vasmax_maintenance_applied_at = null;
                $node->vasmax_maintenance_error = null;
                $node->saveOrFail();
            }
        });
        return $this->show($id);
    }
}
