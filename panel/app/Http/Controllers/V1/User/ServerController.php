<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Http\Resources\NodeResource;
use App\Services\ServerService;
use App\Services\UserService;
use Illuminate\Http\Request;

class ServerController extends Controller
{
    public function fetch(Request $request)
    {
        $user = $request->user();
        $servers = [];
        $userService = new UserService();
        if ($userService->isAvailable($user)) {
            $servers = ServerService::getAvailableServers($user);
        }
        $response = response()->json(['data' => NodeResource::collection($servers)]);
        $response->setPrivate()->setMaxAge(0)->setVary('Authorization');
        $response->setEtag(hash('sha256', $response->getContent()));
        $response->isNotModified($request);
        return $response;
    }
}
