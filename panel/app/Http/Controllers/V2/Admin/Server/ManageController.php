<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ServerSave;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\VasmaXNodeCredential;
use App\Services\Auth\WebCredentials;
use App\Services\ServerService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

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
        $count = count($request->all());
        abort_unless($count >= 1 && $count <= 1000, 422, '每次请提交 1 至 1000 个节点。');
        $params = $request->validate([
            '*.id' => 'required|integer|min:1|distinct',
            '*.order' => 'required|integer|between:0,4294967295',
        ]);
        abort_unless(count($params) === $count, 422, '请为每个节点提供编号和顺序。');

        DB::transaction(function () use ($request, $params): void {
            $nodes = Server::whereIntegerInRaw('id', array_column($params, 'id'))
                ->orderBy('id')->lockForUpdate()->get(['id', 'sort'])->keyBy('id');
            WebCredentials::lockSessionUser($request->user());
            abort_unless($nodes->count() === count($params), 409, '节点列表已变化，请刷新后重新排序。');
            foreach ($params as $item) {
                $node = $nodes->get((int) $item['id']);
                $node->sort = (int) $item['order'];
                if ($node->isDirty('sort')) {
                    abort_unless($node->saveOrFail(), 500, '节点排序保存失败。');
                }
            }
        }, 3);
        return $this->success(true);
    }

    public function save(ServerSave $request)
    {
        $params = $request->validated();
        $id = $params['id'] ?? null;
        unset($params['id']);

        return DB::transaction(function () use ($request, $id, $params) {
            ServerService::lockNodeReferences($params);
            $credential = $id === null ? null
                : VasmaXNodeCredential::whereKey($id)->lockForUpdate()->first(['server_id', 'flow_journal_from']);
            $server = $id === null ? new Server() : Server::lockForUpdate()->find($id);
            if (!$server) {
                return $this->fail([400202, '服务器不存在']);
            }
            WebCredentials::lockSessionUser($request->user());
            $server->fill($params);
            if ($server->exists && ServerService::usesFlowAccounting($credential)) {
                abort_if((float) $server->rate !== (float) $server->getOriginal('rate')
                    || $server->isDirty(['rate_time_enable', 'rate_time_ranges']), 422, '托管核心不允许修改旧节点倍率。');
            }
            abort_unless($server->saveOrFail(), 500, '节点保存失败。');
            return $this->success(true);
        }, 3);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'id' => 'required|integer|min:1',
            'show' => 'required|boolean',
        ]);

        return DB::transaction(function () use ($request, $data) {
            $server = Server::lockForUpdate()->find($data['id']);
            if (!$server) {
                return $this->fail([400202, '服务器不存在']);
            }
            WebCredentials::lockSessionUser($request->user());
            $server->show = (bool) $data['show'];
            abort_unless($server->saveOrFail(), 500, '节点保存失败。');
            return $this->success(true);
        }, 3);
    }

    /**
     * 删除
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function drop(Request $request)
    {
        $data = $request->validate(['id' => ['required', 'integer', 'min:1']]);
        DB::transaction(function () use ($request, $data): void {
            $id = (int) $data['id'];
            // Keep the credential-then-node order shared by signed ingestion and rotation.
            $credential = VasmaXNodeCredential::query()->lockForUpdate()->find($id);
            $node = Server::query()->lockForUpdate()->findOrFail($id);
            WebCredentials::lockSessionUser($request->user());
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
        return DB::transaction(function () use ($request, $data) {
            $server = Server::lockForUpdate()->find($data['id']);
            if (!$server) {
                return $this->fail([400202, '服务器不存在']);
            }
            WebCredentials::lockSessionUser($request->user());
            $copy = $server->replicate(['vasmax_drained_at', 'vasmax_maintenance_operation', 'vasmax_maintenance_applied_at', 'vasmax_maintenance_error']);
            $copy->show = false;
            $copy->code = null;
            abort_unless($copy->saveOrFail(), 500, '复制节点失败。');
            return $this->success(true);
        }, 3);
    }
}
