<?php

namespace App\Http\Controllers;

use App\Services\LegacyAdminAssets;
use App\Services\UpdateService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Vite;

final class VasmaXWebController
{
    public static function adminPath(): string
    {
        return trim((string) admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))), '/');
    }

    public function legacyAdmin(): Response|RedirectResponse
    {
        $assets = LegacyAdminAssets::load();
        if ($assets === null) {
            return redirect()->route('vasmax.admin')->header('Cache-Control', 'no-store');
        }

        $nonce = Vite::useCspNonce();

        return response()->view('admin', [
            'assets' => $assets,
            'nonce' => $nonce,
            'title' => admin_setting('app_name', 'XBoard'),
            'version' => app(UpdateService::class)->getCurrentVersion(),
            'logo' => admin_setting('logo'),
            'secure_path' => self::adminPath(),
        ])->header('Content-Security-Policy', self::contentSecurityPolicy($nonce) . "; worker-src 'self' blob:")
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function account(Request $request): Response
    {
        $site = admin_setting('app_url');
        if ($site && admin_setting('safe_mode_enable', 0)) {
            abort_unless($request->getHost() === parse_url($site, PHP_URL_HOST), 403);
        }

        return $this->render('frontend/user/main.ts', '个人中心');
    }

    public function admin(): Response
    {
        return $this->render('frontend/admin/main.tsx', '管理中心');
    }

    private function render(string $entry, string $label): Response
    {
        abort_unless(is_file(public_path('build/manifest.json')), 503, 'Web 模块资源尚未安装。');

        $nonce = Vite::useCspNonce();
        $admin = str_contains($entry, '/admin/');

        return response()->view('vasmax', [
            'title' => $label . ' · ' . admin_setting('app_name', 'Xboard'),
            'entry' => $entry,
            'nonce' => $nonce,
            'adminPath' => $admin ? self::adminPath() : null,
            'legacyAdmin' => $admin && LegacyAdminAssets::load() !== null ? '/' . self::adminPath() : null,
        ])->header('Content-Security-Policy', self::contentSecurityPolicy($nonce))
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    private static function contentSecurityPolicy(string $nonce): string
    {
        $captcha = 'https://www.google.com https://www.recaptcha.net https://www.gstatic.com https://challenges.cloudflare.com';

        return "default-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'; object-src 'none'; "
            . "script-src 'self' 'nonce-{$nonce}' {$captcha}; connect-src 'self' {$captcha}; "
            . "style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: {$captcha}; "
            . "font-src 'self'; frame-src {$captcha}; upgrade-insecure-requests";
    }
}
