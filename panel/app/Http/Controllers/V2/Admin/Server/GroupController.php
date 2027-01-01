<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\User;
use App\Services\Auth\WebCredentials;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class GroupController extends Controller
{
    public function fetch(Request $request): JsonResponse
    {
        $serverGroups = ServerGroup::query()
            ->orderByDesc('id')
            ->withCount('users')
            ->get();

        // 只在需要时手动加载server_count
        $serverGroups->each(function ($group) {
            $group->setAttribute('server_count', $group->server_count);
        });

        return $this->success($serverGroups);
    }

    public function save(Request $request)
    {
        $data = $request->validate(['id' => 'nullable|integer|min:1', 'name' => 'required|string|max:255']);
        $id = $data['id'] ?? null;
        return DB::transaction(function () use ($request, $id, $data) {
            $serverGroup = $id === null ? new ServerGroup() : ServerGroup::lockForUpdate()->findOrFail($id);
            WebCredentials::lockSessionUser($request->user());
            $serverGroup->name = $data['name'];
            abort_unless($serverGroup->saveOrFail(), 500, '权限组保存失败。');
            return $this->success(true);
        }, 3);
    }

    public function drop(Request $request)
    {
        $data = $request->validate(['id' => 'required|integer|min:1']);
        return DB::transaction(function () use ($request, $data) {
            $serverGroup = ServerGroup::lockForUpdate()->findOrFail($data['id']);
            WebCredentials::lockSessionUser($request->user());
            if (Server::inGroup((int) $serverGroup->id)->exists()) {
                return $this->fail([400, '该组已被节点所使用，无法删除']);
            }

            if (Plan::where('group_id', $serverGroup->id)->whereNull('archived_at')->exists()) {
                return $this->fail([400, '该组已被订阅所使用，无法删除']);
            }
            if (User::where('group_id', $serverGroup->id)->exists()) {
                return $this->fail([400, '该组已被用户所使用，无法删除']);
            }
            abort_unless($serverGroup->delete(), 500, '权限组删除失败。');
            return $this->success(true);
        }, 3);
    }
}
