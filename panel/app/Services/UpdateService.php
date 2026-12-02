<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

class UpdateService
{
    private const RELEASES = 'https://github.com/koajsj/vasmax2/releases';
    private const RELEASE_API = 'https://api.github.com/repos/koajsj/vasmax2/releases/latest';
    private const REVISION_CACHE = 'vasmax2.panel.revision';
    private const RELEASE_CACHE = 'vasmax2.panel.releases';

    public function getCurrentVersion(): string
    {
        return Cache::rememberForever(self::REVISION_CACHE, fn (): string => $this->readRevision());
    }

    public function updateVersionCache(): void
    {
        Cache::forever(self::REVISION_CACHE, $this->readRevision());
    }

    public function checkForUpdates(): array
    {
        $version = (string) config('vasmax.product_version');
        $current = $version !== '' ? $version : $this->getCurrentVersion();
        $fallback = [
            'status' => 'unavailable',
            'has_update' => false,
            'is_local_newer' => false,
            'current_version' => $current,
            'latest_version' => null,
            'update_logs' => [],
            'download_url' => self::RELEASES,
            'published_at' => '',
            'author' => '',
        ];

        return Cache::remember(self::RELEASE_CACHE . ':' . $current, 3600, function () use ($version, $fallback): array {
            $request = Http::accept('application/vnd.github+json')
                ->withHeaders(['User-Agent' => 'VasmaX2-Update-Checker', 'X-GitHub-Api-Version' => '2022-11-28'])
                ->withoutRedirecting()->connectTimeout(3)->timeout(5);
            $token = config('vasmax.release_read_token');
            if (is_string($token) && $token !== '') {
                $request = $request->withToken($token);
            }
            try {
                $response = $request->get(self::RELEASE_API);
            } catch (\Illuminate\Http\Client\ConnectionException) {
                return $fallback;
            }

            $tag = $response->successful() ? $response->json('tag_name') : null;
            if (!is_string($tag) || !preg_match('/\Av[0-9]+\.[0-9]+\.[0-9]+\z/', $tag)) {
                return $fallback;
            }

            $comparable = preg_match('/\Av[0-9]+\.[0-9]+\.[0-9]+\z/', $version) === 1;
            return array_replace($fallback, [
                'status' => $comparable ? 'available' : 'version_unknown',
                'has_update' => $comparable && version_compare(substr($tag, 1), substr($version, 1), '>'),
                'is_local_newer' => $comparable && version_compare(substr($version, 1), substr($tag, 1), '>'),
                'latest_version' => $tag,
                'download_url' => self::RELEASES . '/tag/' . $tag,
                'published_at' => (string) $response->json('published_at', ''),
                'author' => (string) $response->json('author.login', ''),
            ]);
        });
    }

    public function executeUpdate(): array
    {
        return [
            'success' => false,
            'message' => '请使用部署账号切换到已核验的 VasmaX2 面板镜像或源码版本。',
            'download_url' => self::RELEASES,
        ];
    }

    private function readRevision(): string
    {
        $revision = (string) config('vasmax.panel_revision');
        if (!preg_match('/\A[0-9a-f]{40}\z/', $revision) && is_dir(dirname(base_path()) . '/.git')) {
            $local = Process::path(base_path())->timeout(2)->run(['git', 'rev-parse', 'HEAD']);
            $revision = $local->successful() ? trim($local->output()) : '';
        }
        return preg_match('/\A[0-9a-f]{40}\z/', $revision) ? substr($revision, 0, 7) : 'unknown';
    }
}
