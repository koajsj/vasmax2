<?php

namespace App\Services;

use App\Services\Auth\SecurityCardGuard;
use App\Services\Auth\WebCredentials;
use App\Support\Setting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use ReCaptcha\ReCaptcha;

class CaptchaService
{
    /**
     * 验证所有已启用的验证码（支持叠加，区分前台/后台）
     *
     * 配置值说明：
     * - 0: 关闭
     * - 1: 前台启用
     * - 2: 后台启用
     * - 3: 前台+后台启用
     *
     * @param Request $request
     * @param string $scene 场景: 'frontend' 前台, 'admin' 后台
     */
    public function verify(Request $request, string $scene = 'frontend', ?string $expectedAction = null): array
    {
        app(Setting::class)->requireAvailable();

        // 1. 本地字符验证码
        if (self::isEnabledForScene('local_captcha_char_enable', $scene)) {
            $result = $this->verifyLocalCaptcha($request, 'char');
            if (!$result[0]) return $result;
        }

        // 2. 本地算术验证码
        if (self::isEnabledForScene('local_captcha_math_enable', $scene)) {
            $result = $this->verifyLocalCaptcha($request, 'math');
            if (!$result[0]) return $result;
        }

        // 3. 第三方验证码
        if (self::isEnabledForScene('captcha_enable', $scene)) {
            $captchaType = admin_setting('captcha_type', 'recaptcha');
            $result = match ($captchaType) {
                'turnstile' => $this->verifyTurnstile($request),
                'recaptcha-v3' => $this->verifyRecaptchaV3($request, $expectedAction),
                'recaptcha' => $this->verifyRecaptcha($request),
                default => [false, [400, __('Invalid captcha type')]]
            };
            if (!$result[0]) return $result;
        }

        return [true, null];
    }

    /**
     * 判断某个验证码是否在指定场景下启用
     * 配置值: 0=关闭, 1=前台, 2=后台, 3=前台+后台
     */
    private static function isEnabledForScene(string $settingKey, string $scene): bool
    {
        $val = (int) admin_setting($settingKey, 0);
        if ($val === 0) return false;
        if ($val === 3) return true;
        if ($val === 1 && $scene === 'frontend') return true;
        if ($val === 2 && $scene === 'admin') return true;
        return false;
    }

    /**
     * 获取指定场景下需要展示的验证码类型列表（供前端查询）
     */
    public static function getEnabledTypes(string $scene): array
    {
        app(Setting::class)->requireAvailable();
        $types = [];

        if (self::isEnabledForScene('local_captcha_char_enable', $scene)) {
            $types[] = [
                'type' => 'char',
                'charset' => admin_setting('local_captcha_charset', 'mixed'),
                'length' => (int) admin_setting('local_captcha_length', 4),
            ];
        }

        if (self::isEnabledForScene('local_captcha_math_enable', $scene)) {
            $types[] = ['type' => 'math'];
        }

        if (self::isEnabledForScene('captcha_enable', $scene)) {
            $provider = admin_setting('captcha_type', 'recaptcha');
            $types[] = [
                'type' => 'third_party',
                'provider' => $provider,
                'site_key' => match ($provider) {
                    'turnstile' => admin_setting('turnstile_site_key'),
                    'recaptcha-v3' => admin_setting('recaptcha_v3_site_key'),
                    'recaptcha' => admin_setting('recaptcha_site_key'),
                    default => null,
                },
            ];
        }

        // 密保卡仅后台
        if ($scene === 'admin' && SecurityCardGuard::required()) {
            $types[] = ['type' => 'security_card'];
        }

        return $types;
    }

    /**
     * 验证本地验证码
     */
    private function verifyLocalCaptcha(Request $request, string $type): array
    {
        $prefix = $type === 'math' ? 'math_' : 'char_';
        $captchaId = $request->input($prefix . 'captcha_id');
        $captchaInput = $request->input($prefix . 'captcha_input');

        if (!is_string($captchaId) || $captchaId === '' || !is_string($captchaInput) || $captchaInput === '') {
            $label = $type === 'math' ? '算术验证码' : '字符验证码';
            return [false, [400, $label . '不能为空']];
        }

        // 输入长度限制（验证码最长 10 位足够）
        if (strlen($captchaInput) > 10 || !preg_match('/\A[a-zA-Z0-9]{1,64}\z/', $captchaId)) {
            return [false, [400, '验证码参数无效']];
        }

        $expected = WebCredentials::consumeChallenge(self::challengeKey($type, $captchaId));
        if (!is_string($expected) || trim($captchaInput) !== $expected) {
            $label = $type === 'math' ? '算术验证码' : '字符验证码';
            return [false, [400, $label . '错误或已过期']];
        }

        return [true, null];
    }

    /**
     * 验证 Cloudflare Turnstile
     */
    private function verifyTurnstile(Request $request): array
    {
        $turnstileToken = $request->input('turnstile_token');
        if (!is_string($turnstileToken) || $turnstileToken === '' || strlen($turnstileToken) > 8192) {
            return [false, [400, __('Invalid code is incorrect')]];
        }

        try {
            $response = Http::connectTimeout(3)->timeout(8)->post('https://challenges.cloudflare.com/turnstile/v0/siteverify', [
                'secret' => admin_setting('turnstile_secret_key'),
                'response' => $turnstileToken,
                'remoteip' => $request->ip(),
            ]);
        } catch (ConnectionException) {
            return [false, [503, '验证码服务暂不可用。']];
        }

        if (!$response->successful() || $response->json('success') !== true) {
            return [false, [400, __('Invalid code is incorrect')]];
        }

        return [true, null];
    }

    /**
     * 验证 Google reCAPTCHA v3
     */
    private function verifyRecaptchaV3(Request $request, ?string $expectedAction): array
    {
        $recaptchaV3Token = $request->input('recaptcha_v3_token');
        if (!is_string($recaptchaV3Token) || $recaptchaV3Token === '' || strlen($recaptchaV3Token) > 8192) {
            return [false, [400, __('Invalid code is incorrect')]];
        }

        $recaptcha = new ReCaptcha(admin_setting('recaptcha_v3_secret_key'));
        $recaptchaResp = $recaptcha->verify($recaptchaV3Token, $request->ip());

        if (!$recaptchaResp->isSuccess()) {
            return [false, [400, __('Invalid code is incorrect')]];
        }

        $score = $recaptchaResp->getScore();
        $threshold = admin_setting('recaptcha_v3_score_threshold', 0.5);
        if ($score === null || $score < $threshold
            || ($expectedAction !== null && $recaptchaResp->getAction() !== $expectedAction)) {
            return [false, [400, __('Invalid code is incorrect')]];
        }

        return [true, null];
    }

    /**
     * 验证 Google reCAPTCHA v2
     */
    private function verifyRecaptcha(Request $request): array
    {
        $recaptchaData = $request->input('recaptcha_data');
        if (!is_string($recaptchaData) || $recaptchaData === '' || strlen($recaptchaData) > 8192) {
            return [false, [400, __('Invalid code is incorrect')]];
        }

        $recaptcha = new ReCaptcha(admin_setting('recaptcha_key'));
        $recaptchaResp = $recaptcha->verify($recaptchaData);

        if (!$recaptchaResp->isSuccess()) {
            return [false, [400, __('Invalid code is incorrect')]];
        }

        return [true, null];
    }

    public function bundle(string $scene): array
    {
        $types = self::getEnabledTypes($scene);
        $result = ['types' => $types];
        foreach ($types as $entry) {
            $type = $entry['type'];
            if ($type === 'security_card') {
                $result[$type] = SecurityCardGuard::issueChallenge();
            } elseif ($type === 'char' || $type === 'math') {
                $result[$type] = $this->generate($type);
            }
        }
        return $result;
    }

    public function generate(string $type): array
    {
        return $type === 'math' ? $this->generateMathData() : $this->generateCharData();
    }

    private function generateCharData(): array
    {
        $length = (int) admin_setting('local_captcha_length', 4);
        $length = $length === 0 ? random_int(4, 6) : max(4, min(6, $length));
        $charset = admin_setting('local_captcha_charset', 'mixed');
        $chars = $this->getCharset($charset);
        $code = '';
        for ($i = 0; $i < $length; $i++) {
            $code .= $chars[random_int(0, strlen($chars) - 1)];
        }
        $captchaId = Str::random(32);
        $image = $this->renderChallenge($code);
        $this->storeChallenge('char', $captchaId, $code);
        return [
            'captcha_id' => $captchaId,
            'image' => $image,
        ];
    }

    /**
     * 生成算术验证码数据（内部用）
     */
    private function generateMathData(): array
    {
        $ops = ['+', '-', '×', '÷'];
        $op = $ops[random_int(0, 3)];
        switch ($op) {
            case '+': $a = random_int(1, 998); $b = random_int(1, 999 - $a); $answer = $a + $b; break;
            case '-': $a = random_int(2, 999); $b = random_int(1, $a - 1); $answer = $a - $b; break;
            case '×': $a = random_int(1, 99); $b = random_int(1, min(99, intdiv(999, $a))); $answer = $a * $b; break;
            case '÷': $b = random_int(1, 99); $answer = random_int(1, min(99, intdiv(999, $b))); $a = $b * $answer; break;
        }
        $expression = $a . strtr($op, ['×' => 'x', '÷' => '/']) . $b . '=?';
        $image = $this->renderChallenge($expression);
        $captchaId = Str::random(32);
        $this->storeChallenge('math', $captchaId, (string) $answer);
        return [
            'captcha_id' => $captchaId,
            'image' => $image,
        ];
    }

    /**
     * 获取字符集
     */
    private function getCharset(string $type): string
    {
        return match ($type) {
            'number' => '0123456789',
            'upper' => 'ABCDEFGHJKLMNPQRSTUVWXYZ',
            'lower' => 'abcdefghjkmnpqrstuvwxyz',
            default => '0123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz',
        };
    }

    // Rasterize before sending. Never include the answer as text in the image.
    private function renderChallenge(string $text): string
    {
        abort_unless(function_exists('imagepng'), 503, '本地验证码需要启用 GD 和 PNG 支持。');
        $length = strlen($text);
        $width = 12 + $length * 12;
        $image = imagecreatetruecolor($width, 24);
        imagefill($image, 0, 0, imagecolorallocate($image, 247, 248, 250));
        $noise = imagecolorallocate($image, 178, 188, 202);
        for ($i = 0; $i < 6; ++$i) {
            imageline($image, 0, random_int(0, 23), $width - 1, random_int(0, 23), $noise);
        }
        for ($i = 0; $i < $length; ++$i) {
            $ink = imagecolorallocate($image, random_int(15, 80), random_int(30, 80), random_int(40, 100));
            imagechar($image, 5, 6 + 12 * $i + random_int(-1, 1), random_int(1, 8), $text[$i], $ink);
        }
        ob_start();
        try {
            abort_unless(imagepng(imagescale($image, $width * 2, 48)), 503, '验证码生成失败。');
            $png = ob_get_contents();
            abort_if($png === false || $png === '', 503, '验证码生成失败。');
            return 'data:image/png;base64,' . base64_encode($png);
        } finally {
            ob_end_clean();
        }
    }

    private function storeChallenge(string $type, string $id, string $answer): void
    {
        abort_unless(Cache::put(self::challengeKey($type, $id), $answer, 300), 503, '验证码暂不可用。');
    }

    private static function challengeKey(string $type, string $id): string
    {
        return 'captcha:' . $type . ':' . $id;
    }
}
