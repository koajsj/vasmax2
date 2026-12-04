<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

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
        $serverGroup = $id === null ? new ServerGroup() : ServerGroup::findOrFail($id);
        $serverGroup->name = $data['name'];
        abort_unless($serverGroup->saveOrFail(), 500, '权限组保存失败。');
        return $this->success(true);
    }

    public function drop(Request $request)
    {
        $data = $request->validate(['id' => 'required|integer|min:1']);
        $groupId = $data['id'];
        $serverGroup = ServerGroup::findOrFail($groupId);
        if (Server::inGroup((int) $serverGroup->id)->exists()) {
            return $this->fail([400, '该组已被节点所使用，无法删除']);
        }

        if (Plan::where('group_id', $groupId)->whereNull('archived_at')->exists()) {
            return $this->fail([400, '该组已被订阅所使用，无法删除']);
        }
        if (User::where('group_id', $groupId)->exists()) {
            return $this->fail([400, '该组已被用户所使用，无法删除']);
        }
        return $this->success($serverGroup->delete());
    }
}
