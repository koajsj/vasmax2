<?php

namespace App\Exceptions;

use App\Helpers\ApiResponse;
use App\Services\Plugin\InterceptResponseException;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Support\Arr;
use Illuminate\View\ViewException;
use Throwable;

class Handler extends ExceptionHandler
{
    use ApiResponse;

    /**
     * A list of the exception types that are not reported.
     *
     * @var array<int, class-string<Throwable>>
     */
    protected $dontReport = [
        ApiException::class,
        InterceptResponseException::class
    ];

    /**
     * A list of the inputs that are never flashed for validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'password',
        'password_confirmation',
        'invitation_code',
        'old_password',
        'new_password',
        'new_password_confirmation',
        'current_password',
        'security_card_answers',
        'security_card_challenge_id',
        'char_captcha_input',
        'math_captcha_input',
        'recaptcha_data',
        'g-recaptcha-response',
        'cf-turnstile-response',
        'recaptcha_v3_token',
        'turnstile_token',
        'verify',
        'email_password',
        'server_token',
        'telegram_bot_token',
        'recaptcha_key',
        'recaptcha_v3_secret_key',
        'turnstile_secret_key',
        'config',
    ];

    /**
     * Report or log an exception.
     *
     * @param  \Throwable  $exception
     * @return void
     *
     * @throws \Throwable
     */
    public function report(Throwable $exception)
    {
        if ($exception instanceof \Illuminate\Database\QueryException) {
            logger()->error('Database operation failed', ['sqlstate' => $exception->getCode()]);
            return;
        }
        parent::report($exception);
    }

    /**
     * Render an exception into an HTTP response.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Throwable  $exception
     * @return \Symfony\Component\HttpFoundation\Response
     *
     * @throws \Throwable
     */
    public function render($request, Throwable $exception)
    {
        if ($request->routeIs('portal.*') && !$request->expectsJson()) {
            if ($exception instanceof ApiException && $exception->getCode() === 401) {
                return redirect()->route('portal.account')->withErrors(['portal' => $exception->getMessage()])
                    ->header('Cache-Control', 'no-store');
            }
            if ($exception instanceof TokenMismatchException) {
                return redirect()->route('portal.account')->withErrors(['portal' => '登录状态或页面已过期，请重新打开后再操作。'])
                    ->header('Cache-Control', 'no-store');
            }

            if ($exception instanceof ThrottleRequestsException) {
                $seconds = (int) ($exception->getHeaders()['Retry-After'] ?? 60);
                return response()->view('portal.rate-limit', ['seconds' => $seconds], 429, $exception->getHeaders())
                    ->header('Cache-Control', 'no-store');
            }
        }

        if ($exception instanceof \Illuminate\Database\QueryException) {
            return $this->fail([500, __('Database operation failed')]);
        }
        if ($exception instanceof ViewException) {
            return $this->fail([500, '主题渲染失败。如更新主题，参数可能发生变化请重新配置主题后再试。']);
        }
        // ApiException主动抛出错误
        if ($exception instanceof ApiException) {
            $code = $exception->getCode();
            $message = $exception->getMessage();
            $errors = $exception->errors();
            return $this->fail([$code, $message],null,$errors);
        }
        return parent::render($request, $exception);
    }

    /**
     * Register the exception handling callbacks for the application.
     */
    public function register(): void
    {
        $this->reportable(function (Throwable $e) {
            //
        });

        $this->renderable(function (InterceptResponseException $e) {
            return $e->getResponse();
        });
    }

    protected function convertExceptionToArray(Throwable $e)
    {
        return config('app.debug') ? [
            'message' => $e->getMessage(),
            'exception' => get_class($e),
            'file' => $e->getFile(),
            'line' => $e->getLine(),
            'trace' => collect($e->getTrace())->map(function ($trace) {
                return Arr::except($trace, ['args']);
            })->all(),
        ] : [
            'message' => $this->isHttpException($e) ? $e->getMessage() : __("Uh-oh, we've had some problems, we're working on it."),
        ];
    }
}
