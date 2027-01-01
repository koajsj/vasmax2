<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Models\ServerRoute;
use App\Services\Auth\WebCredentials;
use Illuminate\Database\Eloquent\Casts\Json;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RouteController extends Controller
{
    public function fetch(Request $request)
    {
        $routes = ServerRoute::get();
        return [
            'data' => $routes
        ];
    }

    public function save(Request $request)
    {
        $params = $request->validate([
            'id' => 'nullable|integer|min:1',
            'remarks' => 'required|string|max:255',
            'match' => ['required', 'list', 'max:1000'],
            'match.*' => 'required|string|max:1024',
            'action' => 'required|in:block,direct,dns,proxy',
            'action_value' => 'nullable|string|max:255',
        ], [
            'remarks.required' => '备注不能为空',
            'match.required' => '匹配值不能为空',
            'action.required' => '动作类型不能为空',
            'action.in' => '动作类型参数有误'
        ]);
        $encoded = Json::encode($params['match']);
        abort_if(!is_string($encoded) || strlen($encoded) > 65535, 422, '匹配规则的总长度超出限制。');
        $id = $params['id'] ?? null;
        unset($params['id']);
        return DB::transaction(function () use ($request, $id, $params) {
            $route = $id === null ? new ServerRoute() : ServerRoute::lockForUpdate()->findOrFail($id);
            WebCredentials::lockSessionUser($request->user());
            abort_unless($route->fill($params)->saveOrFail(), 500, '路由保存失败。');
            return $this->success(true);
        }, 3);
    }

    public function drop(Request $request)
    {
        $data = $request->validate(['id' => 'required|integer|min:1']);
        return DB::transaction(function () use ($request, $data) {
            $route = ServerRoute::lockForUpdate()->findOrFail($data['id']);
            WebCredentials::lockSessionUser($request->user());
            $id = (int) $route->id;
            abort_if(Server::whereJsonContains('route_ids', $id)->orWhereJsonContains('route_ids', (string) $id)->exists(),
                409, '仍有节点在使用此路由，请先解除关联。');
            abort_unless($route->delete(), 500, '路由删除失败。');
            return [
                'data' => true
            ];
        }, 3);
    }
}
