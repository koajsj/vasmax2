<?php

namespace App\Http\Controllers\V2\Admin\Server;

use App\Models\Server;
use App\Models\VasmaXNodeCredential;
use App\Services\Auth\WebCredentials;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class VasmaXCredentialController
{
    public function show(Request $request, string $serverId): JsonResponse
    {
        $this->requireSecureRequest($request);

        return $this->metadata(VasmaXNodeCredential::query()->findOrFail($serverId));
    }

    private function readKey(Request $request): string
    {
        $this->requireSecureRequest($request);
        $body = $request->getContent();
        abort_unless($request->isJson() && strlen($body) <= 1024, 422, 'Invalid credential payload');
        $payload = json_decode($body, false, 4);
        $secret = $payload->key ?? null;
        abort_unless(is_object($payload) && count(get_object_vars($payload)) === 1
            && is_string($secret) && preg_match('/\A[0-9a-f]{64}\z/', $secret), 422,
            'Provide key as 64 lowercase hexadecimal characters');

        return $secret;
    }

    // A lost response may be checked without ever reapplying a stale key.
    public function verify(Request $request, string $serverId): JsonResponse
    {
        $secret = $this->readKey($request);
        $active = VasmaXNodeCredential::query()->findOrFail($serverId);
        abort_unless($active->revoked_at === null && is_string($active->secret)
            && hash_equals($active->secret, $secret), 409, '有效密钥与本次生成的密钥不匹配。');
        return $this->metadata($active);
    }

    public function provision(Request $request, string $serverId): JsonResponse
    {
        $secret = $this->readKey($request);
        $credential = DB::transaction(function () use ($request, $serverId, $secret): VasmaXNodeCredential {
            $credential = VasmaXNodeCredential::query()->lockForUpdate()->find($serverId);
            $server = Server::query()->lockForUpdate()->findOrFail($serverId, ['id']);
            $credential ??= VasmaXNodeCredential::query()->lockForUpdate()->find($server->id) ?? new VasmaXNodeCredential();
            WebCredentials::lockSessionUser($request->user());
            $credential->server_id = $server->id;
            $credential->key_id = Str::uuid()->toString();
            $credential->secret = $secret;
            $credential->revoked_at = null;
            $credential->last_seen_at = null;
            $credential->capabilities = null;
            abort_unless($credential->save(), 500, '节点凭据变更未保存。');
            DB::table('v2_vasmax_node_nonces')->where('server_id', $server->id)->delete();
            DB::table('v2_vasmax_node_apply_state')->where('server_id', $server->id)->delete();
            DB::table('v2_vasmax_node_account_apply')->where('server_id', $server->id)
                ->update(['status' => 'pending', 'applied_at' => null]);
            DB::table('v2_vasmax_node_device_apply')->where('server_id', $server->id)->update([
                'status' => 'pending', 'applied_at' => null, 'error_code' => null,
            ]);

            return $credential;
        }, 3);

        return $this->metadata($credential);
    }

    public function revoke(Request $request, string $serverId): JsonResponse
    {
        $this->requireSecureRequest($request);
        $credential = DB::transaction(function () use ($request, $serverId): VasmaXNodeCredential {
            $credential = VasmaXNodeCredential::query()->lockForUpdate()->findOrFail($serverId);
            $server = Server::query()->lockForUpdate()->findOrFail($serverId, ['id']);
            WebCredentials::lockSessionUser($request->user());
            $credential->secret = null;
            $credential->revoked_at ??= now()->timestamp;
            abort_unless($credential->save(), 500, '节点凭据变更未保存。');
            DB::table('v2_vasmax_node_nonces')->where('server_id', $server->id)->delete();
            DB::table('v2_vasmax_node_apply_state')->where('server_id', $server->id)->delete();
            DB::table('v2_vasmax_node_account_apply')->where('server_id', $server->id)
                ->update(['status' => 'pending', 'applied_at' => null]);
            DB::table('v2_vasmax_node_device_apply')->where('server_id', $server->id)->update([
                'status' => 'pending', 'applied_at' => null, 'error_code' => null,
            ]);

            return $credential;
        }, 3);

        return $this->metadata($credential);
    }

    private function requireSecureRequest(Request $request): void
    {
        abort_unless($request->isSecure(), 400, 'HTTPS required');
        abort_if(str_contains($request->getRequestUri(), '?'), 400, 'Query parameters are not accepted');
    }

    private function metadata(VasmaXNodeCredential $credential): JsonResponse
    {
        return new JsonResponse(['data' => [
            'server_id' => (int) $credential->server_id,
            'key_id' => $credential->key_id,
            'revoked_at' => $credential->revoked_at,
            'last_seen_at' => $credential->last_seen_at,
            'capabilities' => $credential->capabilities ?? [],
        ]], 200, ['Cache-Control' => 'no-store']);
    }
}
