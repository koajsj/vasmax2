<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Http\Resources\NodeResource;
use App\Services\SubscriptionCatalog;
use Illuminate\Http\Request;

class ServerController extends Controller
{
    public function fetch(Request $request, SubscriptionCatalog $catalog)
    {
        $user = $request->user();
        $servers = [];
        if ($catalog->status($user) === 'active') {
            $servers = $catalog->serversFor($user, $request);
        }
        $response = response()->json(['data' => NodeResource::collection($servers)]);
        $response->setPrivate()->setMaxAge(0)->setVary('Authorization');
        $response->setEtag(hash('sha256', $response->getContent()));
        $response->isNotModified($request);
        return $response;
    }
}
