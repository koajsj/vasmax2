<?php

namespace App\Http\Controllers\V1\Passport;

use App\Http\Controllers\Controller;
use App\Http\Requests\Passport\CommSendEmailVerify;
use App\Jobs\SendEmailJob;
use App\Models\User;
use App\Services\CaptchaService;
use App\Utils\CacheKey;
use Illuminate\Support\Facades\Cache;

class CommController extends Controller
{

    public function sendEmailVerify(CommSendEmailVerify $request)
    {
        abort_if(app()->environment('production') && !$request->isSecure(), 403, 'HTTPS required');
        // 验证人机验证码（发送邮件验证码属于前台场景）
        $captchaService = app(CaptchaService::class);
        [$captchaValid, $captchaError] = $captchaService->verify($request, 'frontend');
        if (!$captchaValid) {
            return $this->fail($captchaError);
        }

        $user = User::where('email', $request->input('email'))->first();
        if (!$user || !$user->allowsWebLogin()) {
            return $this->success(true);
        }
        $email = $user->email;
        if (!Cache::add(CacheKey::get('LAST_SEND_EMAIL_VERIFY_TIMESTAMP', $email), time(), 60)) {
            return $this->fail([429, __('Email verification code has been sent, please request again later')]);
        }

        $code = random_int(100000, 999999);
        $subject = admin_setting('app_name', 'XBoard') . __('Email verification code');

        $codeKey = CacheKey::get('EMAIL_VERIFY_CODE', $email);
        abort_unless(Cache::put($codeKey, [
            'code' => (string) $code,
            'user_id' => $user->id,
            'session_version' => $user->web_session_version,
        ], 300), 503, '邮件验证暂不可用。');
        try {
            SendEmailJob::dispatch([
                'email' => $email,
                'subject' => $subject,
                'template_name' => 'verify',
                'template_value' => [
                    'name' => admin_setting('app_name', 'XBoard'),
                    'code' => $code,
                    'url' => admin_setting('app_url')
                ],
            ]);
        } catch (\Exception $error) {
            Cache::forget($codeKey);
            throw $error;
        }

        return $this->success(true);
    }
}
