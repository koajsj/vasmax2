<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Models\StatServer;
use App\Models\VasmaXNodeCredential;
use App\Services\VasmaX\AccountPolicy;
use App\Services\VasmaX\FlowPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class VasmaXMaintenanceController extends Controller
{
    public function show(int $id): JsonResponse
    {
        $node = Server::findOrFail($id);
        $traffic = StatServer::query()->where('server_id', $id)->where('record_type', 'd')
            ->where('record_at', '>=', strtotime(gmdate('Y-m-d') . ' UTC'))
            ->selectRaw('SUM(u) AS upload_bytes, SUM(d) AS download_bytes')->first();
        $flow = DB::table('v2_vasmax_flow_domain_days')->where('server_id', $id)->where('day', gmdate('Y-m-d'))
            ->selectRaw('SUM(upload_bytes) AS upload_bytes, SUM(download_bytes) AS download_bytes')->first();
        $managed = VasmaXNodeCredential::whereKey($id)->whereNull('revoked_at')->exists();
        $core = FlowPolicy::requiredCore($node);
        return $this->success($node->only(['id', 'name', 'host', 'port', 'server_port', 'show', 'rate', 'group_ids', 'route_ids']) + [
            'protocol' => AccountPolicy::protocol($node),
            'required_core' => $core,
            'managed' => $managed,
            'maintenance_available' => $managed && $core !== null && (bool) config('vasmax.require_flow_core'),
            'drained' => $node->vasmax_drained_at !== null,
            'operation_id' => $node->vasmax_maintenance_operation,
            'maintenance_applied_at' => $node->vasmax_maintenance_applied_at === null ? null : (int) $node->vasmax_maintenance_applied_at,
            'maintenance_error' => $node->vasmax_maintenance_error,
            'upload_bytes' => $traffic?->upload_bytes,
            'download_bytes' => $traffic?->download_bytes,
            'managed_upload_bytes' => $flow?->upload_bytes,
            'managed_download_bytes' => $flow?->download_bytes,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function configure(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:100', 'regex:/\A[^\p{Cc}]+\z/u'],
            'show' => ['sometimes', 'boolean'],
            'rate' => ['sometimes', 'required', 'numeric', 'between:0,1000'],
            'group_ids' => ['sometimes', 'list', 'max:100'],
            'group_ids.*' => ['integer', 'distinct', Rule::exists('v2_server_group', 'id')],
            'route_ids' => ['sometimes', 'list', 'max:100'],
            'route_ids.*' => ['integer', 'distinct', Rule::exists('v2_server_route', 'id')],
        ]);
        if (isset($data['group_ids'])) {
            $data['group_ids'] = array_map('strval', $data['group_ids']);
        }
        DB::transaction(fn () => Server::lockForUpdate()->findOrFail($id)->update($data));
        return $this->show($id);
    }

    public function maintenance(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['drained' => ['required', 'boolean']]);
        DB::transaction(function () use ($id, $data): void {
            $node = Server::lockForUpdate()->findOrFail($id);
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
