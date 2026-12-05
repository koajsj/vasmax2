<?php

namespace App\Http\Controllers\V2\Admin\Server;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;

/**
 * 解析 VasmaX 分享链接，返回可用于添加节点的字段。
 * POST /api/v2/{secure_path}/server/manage/parse-share-link
 */
class ParseShareLinkController extends Controller
{
    public function parse(Request $request): JsonResponse
    {
        $input = $request->validate(['link' => ['required', 'string', 'max:8192']]);

        try {
            $result = $this->parseLink(trim($input['link']));
            $host = $result['host'];
            if (!is_string($host) || (!filter_var($host, FILTER_VALIDATE_IP)
                && !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))
                || !is_int($result['port']) || $result['port'] < 1 || $result['port'] > 65535) {
                throw new \InvalidArgumentException('Invalid host or port');
            }
            return response()->json(['data' => $result])->header('Cache-Control', 'no-store');
        } catch (\InvalidArgumentException) {
            return response()->json(['message' => '分享链接格式错误或协议不受支持'], 422)->header('Cache-Control', 'no-store');
        }
    }

    private function parseLink(string $link): array
    {
        // 检测协议类型
        if (str_starts_with($link, 'vless://')) {
            return $this->parseVless($link);
        } elseif (str_starts_with($link, 'vmess://')) {
            return $this->parseVmess($link);
        } elseif (str_starts_with($link, 'trojan://')) {
            return $this->parseTrojan($link);
        } elseif (str_starts_with($link, 'hysteria2://') || str_starts_with($link, 'hy2://')) {
            return $this->parseHysteria2($link);
        } elseif (str_starts_with($link, 'tuic://')) {
            return $this->parseTuic($link);
        } elseif (str_starts_with($link, 'anytls://')) {
            return $this->parseAnytls($link);
        }

        throw new \InvalidArgumentException('不支持的协议类型');
    }

    /**
     * 解析 vless:// 链接
     * 格式: vless://uuid@host:port?params#name
     */
    private function parseVless(string $link): array
    {
        $link = substr($link, 8); // 去掉 vless://
        [$hostPort, $params] = $this->parseURI($link);

        $host = $hostPort['host'];
        $port = $hostPort['port'];
        $type = $params['type'] ?? 'tcp';
        $security = $params['security'] ?? 'tls';
        $flow = $params['flow'] ?? '';
        $sni = $params['sni'] ?? '';
        $fp = $params['fp'] ?? '';

        $result = [
            'type' => 'vless',
            'host' => $host,
            'port' => $port,
            'server_port' => $port,
            'protocol_settings' => [
                'network' => $type,
                'flow' => $flow,
            ],
        ];

        // TLS / Reality
        if ($security === 'reality') {
            $result['protocol_settings']['tls'] = 2; // reality
            $result['protocol_settings']['reality_settings'] = [
                'server_name' => $params['sni'] ?? '',
                'public_key' => $params['pbk'] ?? '',
                'short_id' => $params['sid'] ?? '',
            ];
            if ($fp) {
                $result['protocol_settings']['utls'] = ['enabled' => true, 'fingerprint' => $fp];
            }
        } elseif ($security === 'tls') {
            $result['protocol_settings']['tls'] = 1;
            $result['protocol_settings']['tls_settings'] = [
                'server_name' => $sni,
            ];
        } else {
            $result['protocol_settings']['tls'] = 0;
        }

        // 传输层设置
        $networkSettings = [];
        if ($type === 'ws') {
            $networkSettings['path'] = $params['path'] ?? '/';
            $networkSettings['headers'] = ['Host' => $params['host'] ?? $host];
        } elseif ($type === 'grpc') {
            $networkSettings['serviceName'] = $params['serviceName'] ?? '';
        } elseif ($type === 'xhttp') {
            $networkSettings['path'] = $params['path'] ?? '/';
        } elseif ($type === 'httpupgrade') {
            $networkSettings['path'] = $params['path'] ?? '/';
            $networkSettings['host'] = $params['host'] ?? $host;
        }
        if (!empty($networkSettings)) {
            $result['protocol_settings']['network_settings'] = $networkSettings;
        }

        return $result;
    }

    /**
     * 解析 vmess:// 链接
     * 格式: vmess://base64json
     */
    private function parseVmess(string $link): array
    {
        $encoded = substr($link, 8);
        $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);
        $json = $decoded === false ? null : json_decode($decoded, true, 8);
        if (!is_array($json)) {
            throw new \InvalidArgumentException('VMess 链接 Base64 解码失败');
        }

        foreach (['add', 'net', 'tls', 'sni', 'path', 'host'] as $field) {
            if (isset($json[$field]) && !is_string($json[$field])) {
                throw new \InvalidArgumentException('Expected scalar VMess fields');
            }
        }
        $host = $json['add'] ?? '';
        $port = filter_var($json['port'] ?? 443, FILTER_VALIDATE_INT);
        $net = $json['net'] ?? 'tcp';
        $tls = ($json['tls'] ?? '') === 'tls' ? 1 : 0;

        $result = [
            'type' => 'vmess',
            'host' => $host,
            'port' => $port,
            'server_port' => $port,
            'protocol_settings' => [
                'tls' => $tls,
                'network' => $net,
            ],
        ];

        if ($tls && !empty($json['sni'])) {
            $result['protocol_settings']['tls_settings'] = [
                'server_name' => $json['sni'],
            ];
        }

        $networkSettings = [];
        if ($net === 'ws') {
            $networkSettings['path'] = $json['path'] ?? '/';
            $networkSettings['headers'] = ['Host' => $json['host'] ?? $host];
        } elseif ($net === 'grpc') {
            $networkSettings['serviceName'] = $json['path'] ?? '';
        } elseif ($net === 'httpupgrade') {
            $networkSettings['path'] = $json['path'] ?? '/';
            $networkSettings['host'] = $json['host'] ?? $host;
        }
        if (!empty($networkSettings)) {
            $result['protocol_settings']['network_settings'] = $networkSettings;
        }

        return $result;
    }

    /**
     * 解析 trojan:// 链接
     * 格式: trojan://password@host:port?params#name
     */
    private function parseTrojan(string $link): array
    {
        $link = substr($link, 9);
        [$hostPort, $params] = $this->parseURI($link);

        $host = $hostPort['host'];
        $port = $hostPort['port'];
        $type = $params['type'] ?? 'tcp';
        $sni = $params['sni'] ?? '';

        $result = [
            'type' => 'trojan',
            'host' => $host,
            'port' => $port,
            'server_port' => $port,
            'protocol_settings' => [
                'network' => $type,
                'server_name' => $sni,
            ],
        ];

        $networkSettings = [];
        if ($type === 'grpc') {
            $networkSettings['serviceName'] = $params['serviceName'] ?? '';
        } elseif ($type === 'ws') {
            $networkSettings['path'] = $params['path'] ?? '/';
            $networkSettings['headers'] = ['Host' => $params['host'] ?? $host];
        }
        if (!empty($networkSettings)) {
            $result['protocol_settings']['network_settings'] = $networkSettings;
        }

        return $result;
    }

    /**
     * 解析 hysteria2:// 链接
     * 格式: hysteria2://password@host:port?params#name
     */
    private function parseHysteria2(string $link): array
    {
        // 统一处理 hy2:// 和 hysteria2://
        if (str_starts_with($link, 'hy2://')) {
            $link = substr($link, 6);
        } else {
            $link = substr($link, 12);
        }
        [$hostPort, $params] = $this->parseURI($link);

        $host = $hostPort['host'];
        $port = $hostPort['port'];
        $sni = $params['sni'] ?? '';
        $insecure = ($params['insecure'] ?? '0') === '1';
        $obfsType = $params['obfs'] ?? '';
        $obfsPassword = $params['obfs-password'] ?? '';

        $result = [
            'type' => 'hysteria',
            'host' => $host,
            'port' => $port,
            'server_port' => $port,
            'protocol_settings' => [
                'version' => 2,
                'tls' => [
                    'server_name' => $sni,
                    'allow_insecure' => $insecure,
                ],
            ],
        ];

        if ($obfsType) {
            $result['protocol_settings']['obfs'] = [
                'open' => true,
                'type' => $obfsType,
                'password' => $obfsPassword,
            ];
        }

        return $result;
    }

    /**
     * 解析 tuic:// 链接
     * 格式: tuic://uuid:password@host:port?params#name
     */
    private function parseTuic(string $link): array
    {
        $link = substr($link, 7);
        [$hostPort, $params] = $this->parseURI($link);

        $host = $hostPort['host'];
        $port = $hostPort['port'];
        $sni = $params['sni'] ?? '';
        $alpn = $params['alpn'] ?? '';
        $insecure = ($params['insecure'] ?? '0') === '1';

        return [
            'type' => 'tuic',
            'host' => $host,
            'port' => $port,
            'server_port' => $port,
            'protocol_settings' => [
                'version' => 5,
                'tls' => [
                    'server_name' => $sni,
                    'allow_insecure' => $insecure,
                ],
                'alpn' => $alpn,
            ],
        ];
    }

    /**
     * 解析 anytls:// 链接
     * 格式: anytls://password@host:port?params#name
     */
    private function parseAnytls(string $link): array
    {
        $link = substr($link, 9);
        [$hostPort, $params] = $this->parseURI($link);

        $host = $hostPort['host'];
        $port = $hostPort['port'];
        $sni = $params['sni'] ?? '';
        $insecure = ($params['insecure'] ?? '0') === '1';

        return [
            'type' => 'anytls',
            'host' => $host,
            'port' => $port,
            'server_port' => $port,
            'protocol_settings' => [
                'tls' => [
                    'server_name' => $sni,
                    'allow_insecure' => $insecure,
                ],
            ],
        ];
    }

    private function parseURI(string $uri): array
    {
        $main = explode('#', $uri, 2)[0];
        [$authority, $query] = array_pad(explode('?', $main, 2), 2, '');
        $at = strpos($authority, '@');
        if ($at !== false) {
            $authority = substr($authority, $at + 1);
        }
        $endpoint = parse_url('tcp://' . $authority);
        if (!$endpoint || !isset($endpoint['host']) || array_diff(array_keys($endpoint), ['scheme', 'host', 'port']) !== []) {
            throw new \InvalidArgumentException('Invalid share link endpoint');
        }
        if (substr_count($query, '&') >= 128) {
            throw new \InvalidArgumentException('Too many share link parameters');
        }
        parse_str($query, $params);
        foreach ($params as $value) {
            if (!is_string($value)) {
                throw new \InvalidArgumentException('Expected scalar share link parameters');
            }
        }
        return [['host' => trim($endpoint['host'], '[]'), 'port' => $endpoint['port'] ?? 443], $params];
    }
}
