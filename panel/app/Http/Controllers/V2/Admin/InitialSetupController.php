<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Services\SubscriptionCatalog;
use App\Services\VasmaX\InitialSetup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class InitialSetupController extends Controller
{
    public function show(Request $request, InitialSetup $setup, SubscriptionCatalog $catalog): JsonResponse
    {
        return $this->success($setup->status($request, $catalog))->header('Cache-Control', 'no-store');
    }

    public function redeem(Request $request, InitialSetup $setup, SubscriptionCatalog $catalog): JsonResponse
    {
        $this->requireSameOrigin($request);
        $data = $request->validate(['code' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\z/']]);
        $setup->redeem($request, $data['code']);

        return $this->show($request, $setup, $catalog);
    }

    public function complete(Request $request, InitialSetup $setup, SubscriptionCatalog $catalog): JsonResponse
    {
        $this->requireSameOrigin($request);
        $setup->complete($request, $catalog);

        return $this->success(['status' => 'closed'])->header('Cache-Control', 'no-store');
    }

    private function requireSameOrigin(Request $request): void
    {
        // Mutations require a non-ambient admin bearer and an exact browser Origin.
        abort_unless($request->isJson() && $request->headers->get('Origin') === $request->getSchemeAndHttpHost(), 403);
    }
}
