<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\Vite;

final class VasmaXWebController
{
    public static function adminPath(): string
    {
        return trim((string) admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))), '/');
    }

    public function admin(): Response
    {
        abort_unless(is_file(public_path('build/manifest.json')), 503, 'Web 模块资源尚未安装。');
        abort_if(app()->environment('production') && Vite::isRunningHot(), 503, '生产环境无法使用开发资源。');

        $nonce = Vite::useCspNonce();
        return response()->view('vasmax', [
            'title' => '管理中心 · ' . admin_setting('app_name', 'Xboard'),
            'entry' => 'frontend/admin/main.tsx',
            'nonce' => $nonce,
            'adminPath' => self::adminPath(),
        ])->header('Content-Security-Policy', self::contentSecurityPolicy($nonce))
            ->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public static function contentSecurityPolicy(string $nonce, bool $allowNoticeImages = false): string
    {
        $captcha = 'https://www.google.com https://www.recaptcha.net https://www.gstatic.com https://challenges.cloudflare.com';

        $images = $allowNoticeImages ? 'https:' : $captcha;

        return "default-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'; object-src 'none'; "
            . "script-src 'self' 'nonce-{$nonce}' {$captcha}; connect-src 'self' {$captcha}; "
            . "style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: {$images}; "
            . "font-src 'self'; frame-src {$captcha}; upgrade-insecure-requests";
    }
}
