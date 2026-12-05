<?php

namespace App\Http\Controllers\V1\Client;

use App\Http\Controllers\Controller;
use App\Protocols\Clash;
use App\Services\SubscriptionCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Symfony\Component\Yaml\Yaml;

class AppController extends Controller
{
    public function getConfig(Request $request, SubscriptionCatalog $catalog)
    {
        $servers = [];
        $user = $request->user();
        if ($catalog->status($user) === 'active') {
            $servers = $catalog->serversFor($user, $request);
        }
        $defaultConfig = base_path() . '/resources/rules/app.clash.yaml';
        $customConfig = base_path() . '/resources/rules/custom.app.clash.yaml';
        if (File::exists($customConfig)) {
            $config = Yaml::parseFile($customConfig);
        } else {
            $config = Yaml::parseFile($defaultConfig);
        }
        $proxy = [];
        $proxies = [];
        $serializer = new Clash($user, $servers);

        foreach ($serializer->getExportableServers() as $node) {
            $entry = match ($node['type']) {
                'shadowsocks' => Clash::buildShadowsocks($node['password'], $node),
                'vmess' => Clash::buildVmess($node['password'], $node),
                'trojan' => Clash::buildTrojan($node['password'], $node),
                default => null,
            };
            if ($entry !== null) {
                $proxy[] = $entry;
                $proxies[] = $node['name'];
            }
        }

        $config['proxies'] = array_merge($config['proxies'] ?? [], $proxy);
        foreach ($config['proxy-groups'] ?? [] as $k => $group) {
            $config['proxy-groups'][$k]['proxies'] = array_merge($group['proxies'] ?? [], $proxies);
        }
        return response(Yaml::dump($config))->header('Content-Type', 'text/yaml; charset=UTF-8');
    }

    public function getVersion(Request $request)
    {
        $agent = $request->userAgent() ?? '';
        if (str_contains($agent, 'tidalab/4.0.0') || str_contains($agent, 'tunnelab/4.0.0')) {
            if (str_contains($agent, 'Win64')) {
                $data = [
                        'version' => admin_setting('windows_version'),
                        'download_url' => admin_setting('windows_download_url')
                ];
            } else {
                $data = [
                        'version' => admin_setting('macos_version'),
                        'download_url' => admin_setting('macos_download_url')
                ];
            }
        }else{
            $data = [
                'windows_version' => admin_setting('windows_version'),
                'windows_download_url' => admin_setting('windows_download_url'),
                'macos_version' => admin_setting('macos_version'),
                'macos_download_url' => admin_setting('macos_download_url'),
                'android_version' => admin_setting('android_version'),
                'android_download_url' => admin_setting('android_download_url')
            ];
        }
        return $this->success($data);
    }
}
