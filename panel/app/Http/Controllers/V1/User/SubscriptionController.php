<?php

namespace App\Http\Controllers\V1\User;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\WebCredentials;
use App\Services\SubscriptionCatalog;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\ByteMatrix;
use BaconQrCode\Encoder\Encoder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class SubscriptionController extends Controller
{
    public function __construct(private SubscriptionCatalog $catalog)
    {
    }

    public function show(Request $request): JsonResponse
    {
        return $this->success($this->catalog->forUser($request->user('sanctum'), $request));
    }

    public function reset(Request $request): JsonResponse
    {
        $data = $request->validate(['current_password' => ['required', 'string', 'max:4096']]);
        $user = $request->user('sanctum');
        $catalog = DB::transaction(function () use ($request, $user, $data): array {
            $locked = User::lockForUpdate()->findOrFail($user->id);
            if (!$locked->allowsWebLogin() || $locked->must_change_password
                || $locked->web_session_version !== $user->web_session_version) {
                throw new ApiException('账户目前无法重置订阅链接', 403);
            }
            if (!WebCredentials::verifies($data['current_password'], $locked)) {
                throw new ApiException('当前密码错误', 403);
            }

            $locked->token = bin2hex(random_bytes(16));
            $locked->subscription_updated_at = time();
            if (!$locked->save()) {
                throw new ApiException('重置订阅链接失败', 500);
            }
            WebCredentials::record($locked, $locked->id, 'subscription_token_rotated', $request->ip());
            return $this->catalog->forUser($locked, $request);
        });

        return $this->success($catalog);
    }

    public function share(Request $request): JsonResponse
    {
        $data = $request->validate([
            'node_id' => ['required', 'integer', 'min:1'],
            'protocol' => SubscriptionCatalog::selectionRules()['protocol'],
            'device' => SubscriptionCatalog::selectionRules()['device'],
        ]);
        $user = $request->user('sanctum');
        abort_unless($this->catalog->status($user) === 'active', 403, '当前账号没有可用订阅');
        $matches = $this->catalog->selection($data['protocol'] ?? null);
        $device = isset($data['device']) ? $this->catalog->device($user, $data['device']) : null;
        $servers = $this->catalog->serversFor($user, $request, forDevice: $device !== null);
        if ($device !== null) {
            $servers = $this->catalog->forDeviceServers($user, $device, $servers);
            $user = clone $user;
            $user->uuid = $device->credential_uuid;
        }
        $servers = array_values(array_filter($servers,
            fn (array $server) => (string) ($server['id'] ?? '') === (string) $data['node_id'] && $matches($server)));
        $serializer = $this->catalog->makeProtocol('general', $user, $servers);
        $serializer->restrictExportableServers($matches);
        abort_unless(count($serializer->getExportableServers()) === 1, 404, '节点不可用');
        $encoded = $serializer->handle()->getContent();
        $uri = is_string($encoded) ? base64_decode($encoded, true) : false;
        abort_unless(is_string($uri) && trim($uri) !== '', 422, '该节点无法生成分享链接');
        return $this->success(['uri' => trim($uri)])->header('Cache-Control', 'no-store, private');
    }

    public function qr(Request $request): JsonResponse
    {
        $url = $this->qrUrl($request);
        $matrix = $this->matrix($url);
        $size = $matrix->getWidth() + 8;
        $path = '';
        for ($y = 0; $y < $matrix->getHeight(); $y++) {
            for ($x = 0; $x < $matrix->getWidth(); $x++) {
                if ($matrix->get($x, $y) === 1) {
                    $path .= 'M' . ($x + 4) . ' ' . ($y + 4) . 'h1v1h-1z';
                }
            }
        }

        return $this->success([
            'svg' => '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $size . ' ' . $size
                . '" width="240" height="240" shape-rendering="crispEdges"><rect width="100%" height="100%" fill="#fff"/>'
                . '<path d="' . $path . '" fill="#000"/></svg>',
            'url' => $url,
        ]);
    }

    public function downloadQr(Request $request): Response
    {
        abort_unless(function_exists('gzcompress'), 503, 'PNG encoding is unavailable');
        $matrix = $this->matrix($this->qrUrl($request));
        $scale = 4;
        $size = ($matrix->getWidth() + 8) * $scale;
        // PNG scanlines use greyscale bytes, a filter byte, and a four-module quiet zone.
        $quietLine = "\x00" . str_repeat("\xff", $size);
        $pixels = str_repeat($quietLine, 4 * $scale);
        $quietMargin = str_repeat("\xff", 4 * $scale);
        for ($y = 0; $y < $matrix->getHeight(); $y++) {
            $row = "\x00" . $quietMargin;
            for ($x = 0; $x < $matrix->getWidth(); $x++) {
                $row .= str_repeat($matrix->get($x, $y) === 1 ? "\x00" : "\xff", $scale);
            }
            $pixels .= str_repeat($row . $quietMargin, $scale);
        }
        $pixels .= str_repeat($quietLine, 4 * $scale);
        $data = gzcompress($pixels);
        abort_if($data === false, 500, 'QR encoding failed');

        $png = "\x89PNG\r\n\x1a\n"
            . $this->pngChunk('IHDR', pack('NNCCCCC', $size, $size, 8, 0, 0, 0, 0))
            . $this->pngChunk('IDAT', $data)
            . $this->pngChunk('IEND', '');

        return response($png, 200, [
            'Content-Type' => 'image/png',
            'Content-Disposition' => 'attachment; filename="subscription-qr.png"',
        ]);
    }

    private function pngChunk(string $type, string $data): string
    {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    }

    private function matrix(string $url): ByteMatrix
    {
        return Encoder::encode($url, ErrorCorrectionLevel::M(), 'UTF-8')->getMatrix();
    }

    private function qrUrl(Request $request): string
    {
        $selection = $request->validate(SubscriptionCatalog::selectionRules());
        $catalog = $this->catalog->forUser($request->user('sanctum'), $request);
        $url = $catalog['subscribe_url'];

        if ($format = $selection['format'] ?? null) {
            $formats = $catalog['formats'];
            if ($protocol = $selection['protocol'] ?? null) {
                $formats = collect($catalog['groups'])->firstWhere('id', $protocol)['formats'] ?? [];
            }
            $url = collect($formats)->firstWhere('id', $format)['url'] ?? null;
        }

        abort_if(!$url || strlen($url) > 512, 422, '当前订阅链接无法生成二维码');
        return $url;
    }
}
