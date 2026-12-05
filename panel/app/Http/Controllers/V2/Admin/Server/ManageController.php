<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ServerSave;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\VasmaXNodeCredential;
use App\Services\ServerService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ManageController extends Controller
{
    public function getNodes(Request $request)
    {
        $nodes = ServerService::getAllServers()->load('parent');
        $groups = ServerGroup::whereIntegerInRaw('id', $nodes->flatMap(fn (Server $node): array => $node->group_ids ?? [])->unique()->all())
            ->get(['name', 'id'])->keyBy('id');
        $servers = $nodes->map(function (Server $item) use ($groups): Server {
            $item['groups'] = collect($item->group_ids ?? [])->unique()->map(fn ($id) => $groups->get($id))->filter()->values();
            return $item;
        });
        return $this->success($servers);
    }

    public function sort(Request $request)
    {
        ini_set('post_max_size', '1m');
        $params = $request->validate([
            '*.id' => 'numeric',
            '*.order' => 'numeric'
        ]);

        try {
            DB::beginTransaction();
            collect($params)->each(function ($item) {
                if (isset($item['id']) && isset($item['order'])) {
                    Server::where('id', $item['id'])->update(['sort' => $item['order']]);
                }
            });
            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e);
            return $this->fail([500, '保存失败']);

        }
        return $this->success(true);
    }

    public function save(ServerSave $request)
    {
        $params = $request->validated();
        $id = $params['id'] ?? null;
        unset($params['id']);
        if ($id !== null) {
            $server = Server::find($id);
            if (!$server) {
                return $this->fail([400202, '服务器不存在']);
            }
            try {
                $server->update($params);
                return $this->success(true);
            } catch (\Exception $e) {
                Log::error('Node configuration update failed', ['server_id' => $id, 'exception' => $e::class]);
                return $this->fail([500, '保存失败']);
            }
        }

        try {
            Server::create($params);
            return $this->success(true);
        } catch (\Exception $e) {
            Log::error('Node configuration creation failed', ['exception' => $e::class]);
            return $this->fail([500, '创建失败']);
        }


    }

    public function update(Request $request)
    {
        $request->validate([
            'id' => 'required|integer',
            'show' => 'integer',
        ]);

        $server = Server::find($request->id);
        if (!$server) {
            return $this->fail([400202, '服务器不存在']);
        }
        $server->show = (int) $request->show;
        if (!$server->save()) {
            return $this->fail([500, '保存失败']);
        }
        return $this->success(true);
    }

    /**
     * 删除
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function drop(Request $request)
    {
        $data = $request->validate(['id' => ['required', 'integer', 'min:1']]);
        DB::transaction(function () use ($data): void {
            $id = (int) $data['id'];
            // Keep the credential-then-node order shared by signed ingestion and rotation.
            $credential = VasmaXNodeCredential::query()->lockForUpdate()->find($id);
            $node = Server::query()->lockForUpdate()->findOrFail($id);
            abort_if($credential !== null || VasmaXNodeCredential::query()->whereKey($id)->exists(),
                409, '已签发节点凭证的节点须通过维护停用保留身份，以便完成流量确认并查询历史。');
            abort_unless($node->delete(), 500, '删除失败');
        }, 3);
        return $this->success(true);
    }


    /**
     * 复制节点
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function copy(Request $request)
    {
        $data = $request->validate(['id' => ['required', 'integer', 'min:1']]);
        $server = Server::find($data['id']);
        if (!$server) {
            return $this->fail([400202, '服务器不存在']);
        }
        $copy = $server->replicate(['vasmax_drained_at', 'vasmax_maintenance_operation', 'vasmax_maintenance_applied_at', 'vasmax_maintenance_error']);
        $copy->show = false;
        $copy->code = null;
        $copy->saveOrFail();
        return $this->success(true);
    }
}
