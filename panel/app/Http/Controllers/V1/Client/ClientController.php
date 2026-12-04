<?php

namespace App\Http\Controllers\V1\Client;

use App\Http\Controllers\Controller;
use App\Models\Server;
use App\Protocols\General;
use App\Services\Plugin\HookManager;
use App\Services\SubscriptionCatalog;
use App\Services\UserService;
use App\Utils\Helper;
use Illuminate\Http\Request;

class ClientController extends Controller
{
    /**
     * Protocol prefix mapping for server names
     */
    private const PROTOCOL_PREFIXES = [
        'hysteria' => [
            1 => '[Hy]',
            2 => '[Hy2]'
        ],
        'vless' => '[vless]',
        'shadowsocks' => '[ss]',
        'vmess' => '[vmess]',
        'trojan' => '[trojan]',
        'tuic' => '[tuic]',
        'socks' => '[socks]',
        'anytls' => '[anytls]'
    ];


    public function subscribe(Request $request, SubscriptionCatalog $catalog)
    {
        HookManager::call('client.subscribe.before');
        $selection = $request->validate([
            'types' => ['nullable', 'string', 'max:512'],
            'filter' => ['nullable', 'string'],
            'flag' => ['nullable', 'string'],
        ] + SubscriptionCatalog::selectionRules());

        $user = $request->user();
        $userService = new UserService();
        $format = $selection['format'] ?? null;
        $protocol = $selection['protocol'] ?? null;

        if (!$userService->isAvailable($user) || $catalog->status($user) !== 'active') {
            HookManager::call('client.subscribe.unavailable');
            return response('', 403, ['Content-Type' => 'text/plain']);
        }

        $deviceServers = null;
        $deviceUrl = null;
        $device = $request->attributes->get('subscription.device');
        if ($device !== null) {
            $deviceServers = $catalog->forDeviceServers($user, $device, $catalog->serversFor($user, $request));
            abort_if($deviceServers === [], 503, 'Device credentials are awaiting node confirmation');
            $deviceUrl = $catalog->deviceUrl($user, $device);
            abort_if($deviceUrl === null, 503, 'Subscription URL is not configured safely');
            $request->attributes->set('subscription.feed.url', $deviceUrl);
            $user = clone $user;
            $user->uuid = $device->credential_uuid;
        }

        if ($format !== null) {
            abort_if(app()->environment('production') && !$request->isSecure(), 403, 'HTTPS required');
            $matches = $catalog->selection($protocol);
            $servers = array_values(array_filter($deviceServers ?? $catalog->serversFor($user, $request), $matches));
            $client = $this->getClientInfo($request, useExplicitFlag: false);
            $matchesClient = app('protocols.manager')->matchProtocolClassName($client['flag']) === $catalog->serializer($format);
            $instance = $catalog->makeProtocol(
                $format,
                $user,
                $this->addPrefixToServerName($servers),
                $matchesClient ? $client['name'] : null,
                $matchesClient ? $client['version'] : null
            );
            $instance->restrictExportableServers($matches);
            if (in_array($format, ['surge', 'surfboard'], true)) {
                $url = $deviceUrl ?? $catalog->baseUrl($user);
                abort_if($url === null, 503, 'Subscription URL is not configured safely');
                $request->attributes->set('subscription.feed.url', $catalog->link($url, $format, $protocol));
            }
            return $instance->handle();
        }

        return $this->doSubscribe($request, $user, $deviceServers);
    }

    public function doSubscribe(Request $request, $user, $servers = null)
    {
        if ($servers === null) {
            $servers = app(SubscriptionCatalog::class)->serversFor($user, $request);
        }

        $clientInfo = $this->getClientInfo($request);

        $requestedTypes = $this->parseRequestedTypes($request->input('types'));
        $filterKeywords = $this->parseFilterKeywords($request->input('filter'));

        $protocolClassName = app('protocols.manager')->matchProtocolClassName($clientInfo['flag'])
            ?? General::class;

        $serversFiltered = $this->filterServers(
            servers: $servers,
            allowedTypes: $requestedTypes,
            filterKeywords: $filterKeywords
        );

        $this->setSubscribeInfoToServers($serversFiltered, $user, count($servers) - count($serversFiltered));
        $serversFiltered = $this->addPrefixToServerName($serversFiltered);

        // Instantiate the protocol class with filtered servers and client info
        $protocolInstance = app()->make($protocolClassName, [
            'user' => $user,
            'servers' => $serversFiltered,
            'clientName' => $clientInfo['name'] ?? null,
            'clientVersion' => $clientInfo['version'] ?? null
        ]);

        return $protocolInstance->handle();
    }

    /**
     * Parses the input string for requested server types.
     */
    private function parseRequestedTypes(?string $typeInputString): array
    {
        if (blank($typeInputString) || $typeInputString === 'all') {
            return Server::VALID_TYPES;
        }

        $requested = array_map(static function (string $type): ?string {
            $type = strtolower(trim($type));
            return $type === 'hysteria2' ? $type : Server::normalizeType($type);
        }, preg_split('/[|,｜]+/', $typeInputString));

        return array_values(array_intersect($requested, [...Server::VALID_TYPES, 'hysteria2']));
    }

    /**
     * Parses the input string for filter keywords.
     */
    private function parseFilterKeywords(?string $filterInputString): ?array
    {
        if (blank($filterInputString) || mb_strlen($filterInputString) > 20) {
            return null;
        }

        return collect(preg_split('/[|,｜]+/', $filterInputString))
            ->map(fn($keyword) => trim($keyword))
            ->filter() // Remove empty strings
            ->all();
    }

    /**
     * Filters servers based on allowed types and keywords.
     */
    private function filterServers(array $servers, array $allowedTypes, ?array $filterKeywords): array
    {
        return collect($servers)->filter(function ($server) use ($allowedTypes, $filterKeywords) {
            $type = $server['type'];
            $selectedHysteria2 = $type === Server::TYPE_HYSTERIA
                && (int) data_get($server, 'protocol_settings.version', 1) === 2
                && in_array('hysteria2', $allowedTypes, true);
            if (!in_array($type, $allowedTypes, true) && !$selectedHysteria2) {
                return false;
            }

            // Condition 2: If filterKeywords are provided, at least one keyword must match
            if (!empty($filterKeywords)) { // Check if $filterKeywords is not empty
                $keywordMatch = collect($filterKeywords)->contains(function ($keyword) use ($server) {
                    return stripos($server['name'], $keyword) !== false
                        || in_array($keyword, $server['tags'] ?? []);
                });
                if (!$keywordMatch) {
                    return false; // Filter out if no keywords match
                }
            }
            // Keep the server if its type is allowed AND (no filter keywords OR at least one keyword matched)
            return true;
        })->values()->all();
    }

    private function getClientInfo(Request $request, bool $useExplicitFlag = true): array
    {
        $explicitFlag = $useExplicitFlag ? $request->input('flag') : null;
        $flag = strtolower($explicitFlag ?? $request->header('User-Agent', ''));

        $clientName = null;
        $clientVersion = null;

        if (preg_match('/([a-zA-Z0-9\-_]+)[\/\s]+(v?[0-9]+(?:\.[0-9]+){0,2})/', $flag, $matches)) {
            $potentialName = strtolower($matches[1]);
            $clientVersion = preg_replace('/^v/', '', $matches[2]);

            if (in_array($potentialName, app('protocols.flags'))) {
                $clientName = $potentialName;
            }
        }

        if (!$clientName) {
            $flags = collect(app('protocols.flags'))->sortByDesc(fn($f) => strlen($f))->values()->all();
            foreach ($flags as $name) {
                if (stripos($flag, $name) !== false) {
                    $clientName = $name;
                    if (!$clientVersion) {
                        $pattern = '/' . preg_quote($name, '/') . '[\/\s]+(v?[0-9]+(?:\.[0-9]+){0,2})/i';
                        if (preg_match($pattern, $flag, $vMatches)) {
                            $clientVersion = preg_replace('/^v/', '', $vMatches[1]);
                        }
                    }
                    break;
                }
            }
        }

        if (!$clientVersion) {
            if (preg_match('/\/v?(\d+(?:\.\d+){0,2})/', $flag, $matches)) {
                $clientVersion = $matches[1];
            }
        }

        return [
            'flag' => $flag,
            'name' => $clientName,
            'version' => $clientVersion
        ];
    }

    private function setSubscribeInfoToServers(&$servers, $user, $rejectServerCount = 0)
    {
        if (!isset($servers[0]))
            return;
        if ($rejectServerCount > 0) {
            array_unshift($servers, array_merge($servers[0], [
                'name' => "过滤掉{$rejectServerCount}条线路",
            ]));
        }
        if (!(int) admin_setting('show_info_to_server_enable', 0))
            return;
        $useTraffic = $user['u'] + $user['d'];
        $totalTraffic = $user['transfer_enable'];
        $remainingTraffic = Helper::trafficConvert($totalTraffic - $useTraffic);
        $expiredDate = $user['expired_at'] ? date('Y-m-d', $user['expired_at']) : __('长期有效');
        $userService = new UserService();
        $resetDay = $userService->getResetDay($user);
        array_unshift($servers, array_merge($servers[0], [
            'name' => "套餐到期：{$expiredDate}",
        ]));
        if ($resetDay) {
            array_unshift($servers, array_merge($servers[0], [
                'name' => "距离下次重置剩余：{$resetDay} 天",
            ]));
        }
        array_unshift($servers, array_merge($servers[0], [
            'name' => "剩余流量：{$remainingTraffic}",
        ]));
    }

    private function addPrefixToServerName(array $servers): array
    {
        if (!admin_setting('show_protocol_to_server_enable', false)) {
            return $servers;
        }
        return collect($servers)
            ->map(function (array $server): array {
                $server['name'] = $this->getPrefixedServerName($server);
                return $server;
            })
            ->all();
    }

    private function getPrefixedServerName(array $server): string
    {
        $type = $server['type'] ?? '';
        if (!isset(self::PROTOCOL_PREFIXES[$type])) {
            return $server['name'] ?? '';
        }
        $prefix = is_array(self::PROTOCOL_PREFIXES[$type])
            ? self::PROTOCOL_PREFIXES[$type][$server['protocol_settings']['version'] ?? 1] ?? ''
            : self::PROTOCOL_PREFIXES[$type];
        return $prefix . ($server['name'] ?? '');
    }
}
