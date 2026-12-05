<?php

namespace App\Services;

use App\Jobs\SendEmailJob;
use App\Models\MailLog;
use App\Models\User;
use App\Utils\CacheKey;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class MailService
{
    /**
     * 获取需要发送提醒的用户总数
     */
    public function getTotalUsersNeedRemind(): int
    {
        return $this->reminderCandidates()->count();
    }

    private function reminderCandidates(): Builder
    {
        return User::where(function (Builder $query): void {
            $query->where('remind_expire', true)
                ->orWhere('remind_traffic', true);
        })
            ->where('banned', false)
            ->whereNull('suspended_at')
            ->whereNull('closed_at')
            ->whereNotNull('email');
    }

    /**
     * 分块处理用户提醒邮件
     */
    public function processUsersInChunks(int $chunkSize, ?callable $progressCallback = null): array
    {
        $statistics = [
            'processed_users' => 0,
            'expire_emails' => 0,
            'traffic_emails' => 0,
            'errors' => 0,
            'skipped' => 0,
        ];

        $this->reminderCandidates()
            ->select('id', 'email', 'expired_at', 'transfer_enable', 'u', 'd', 'remind_expire', 'remind_traffic')
            ->chunkById($chunkSize, function ($users) use (&$statistics, $progressCallback) {
                $this->processUserChunk($users, $statistics);

                if ($progressCallback) {
                    $progressCallback();
                }

                // 定期清理内存
                if ($statistics['processed_users'] % 2500 === 0) {
                    gc_collect_cycles();
                }
            });

        return $statistics;
    }

    /**
     * 处理用户块
     */
    private function processUserChunk($users, array &$statistics): void
    {
        foreach ($users as $user) {
            try {
                $statistics['processed_users']++;
                $emailsSent = 0;

                // 检查并发送过期提醒
                if ($this->remindExpire($user)) {
                    $statistics['expire_emails']++;
                    $emailsSent++;
                }

                // 检查并发送流量提醒
                if ($this->remindTraffic($user)) {
                    $statistics['traffic_emails']++;
                    $emailsSent++;
                }

                if ($emailsSent === 0) {
                    $statistics['skipped']++;
                }

            } catch (\Exception $e) {
                $statistics['errors']++;

                Log::error('发送提醒邮件失败', [
                    'user_id' => $user->id,
                    'exception' => $e::class
                ]);
            }
        }
    }

    /**
     * 检查是否应该发送过期提醒
     */
    private function shouldSendExpireRemind(User $user): bool
    {
        if ($user->expired_at === NULL) {
            return false;
        }
        $expiredAt = $user->expired_at;
        $now = time();
        if (($expiredAt - 86400) < $now && $expiredAt > $now) {
            return true;
        }
        return false;
    }

    public function remindTraffic(User $user): bool
    {
        if (!$user->email || !$user->remind_traffic || $user->transfer_enable <= 0) {
            return false;
        }

        $usageRatio = ($user->u + $user->d) / $user->transfer_enable;
        if ($usageRatio < 0.8 || $usageRatio >= 1) {
            return false;
        }

        $flag = CacheKey::get('LAST_SEND_EMAIL_REMIND_TRAFFIC', $user->id);
        if (!Cache::add($flag, 1, 24 * 3600)) {
            return false;
        }

        try {
            SendEmailJob::dispatch([
                'email' => $user->email,
                'subject' => __('The traffic usage in :app_name has reached 80%', [
                    'app_name' => admin_setting('app_name', 'XBoard'),
                ]),
                'template_name' => 'remindTraffic',
                'template_value' => [
                    'name' => admin_setting('app_name', 'XBoard'),
                    'url' => admin_setting('app_url'),
                ],
            ]);
        } catch (\Exception $e) {
            Cache::forget($flag);
            throw $e;
        }

        return true;
    }

    public function remindExpire(User $user): bool
    {
        if (!$user->email || !$user->remind_expire || !$this->shouldSendExpireRemind($user)) {
            return false;
        }

        SendEmailJob::dispatch([
            'email' => $user->email,
            'subject' => __('The service in :app_name is about to expire', [
                'app_name' => admin_setting('app_name', 'XBoard'),
            ]),
            'template_name' => 'remindExpire',
            'template_value' => [
                'name' => admin_setting('app_name', 'XBoard'),
                'url' => admin_setting('app_url'),
            ],
        ]);

        return true;
    }

    /**
     * 发送邮件
     *
     * @param array $params 包含邮件参数的数组，必须包含以下字段：
     *   - email: 收件人邮箱地址
     *   - subject: 邮件主题
     *   - template_name: 邮件模板名称，例如 "welcome" 或 "password_reset"
     *   - template_value: 邮件模板变量，一个关联数组，包含模板中需要替换的变量和对应的值
     * @return array 包含邮件发送结果的数组，包含以下字段：
     *   - email: 收件人邮箱地址
     *   - subject: 邮件主题
     *   - template_name: 邮件模板名称
     *   - error: 如果邮件发送失败，包含错误信息；否则为 null
     * @throws \InvalidArgumentException 如果 $params 参数缺少必要的字段，抛出此异常
     */
    public static function sendEmail(array $params)
    {
        $email = $params['email'];
        $subject = $params['subject'];
        $template = $params['template_name'];
        $params['template_name'] = 'mail.' . admin_setting('email_template', 'default') . '.' . $template;
        try {
            $driver = config('mail.driver');
            if ($driver === 'log' && in_array($template, ['verify', 'mailLogin'], true)) {
                throw new \RuntimeException('Authentication email requires a non-logging transport.');
            }
            $host = admin_setting('email_host');
            $mailer = $host && $driver === 'smtp' ? self::configuredSmtp($host) : Mail::mailer();
            $mailer->send(
                $params['template_name'],
                $params['template_value'],
                function ($message) use ($email, $subject) {
                    $message->to($email)->subject($subject);
                }
            );
            $error = null;
        } catch (\Exception $e) {
            Log::warning('Mail delivery failed', ['exception' => $e::class]);
            $error = 'MAIL_DELIVERY_FAILED';
        }
        $log = [
            'email' => $params['email'],
            'subject' => $params['subject'],
            'template_name' => $params['template_name'],
            'error' => $error,
        ];
        MailLog::create($log);
        return $log;
    }
    private static function configuredSmtp(string $host): \Illuminate\Mail\Mailer
    {
        $mode = admin_setting('email_encryption') ?: config('mail.encryption');
        $mailer = Mail::build([
            'name' => 'panel-smtp',
            'transport' => 'smtp',
            'host' => $host,
            'port' => (int) (admin_setting('email_port') ?: config('mail.port')),
            'username' => admin_setting('email_username', config('mail.username')),
            'password' => admin_setting('email_password', config('mail.password')),
            'scheme' => $mode === 'ssl' ? 'smtps' : 'smtp',
            'require_tls' => in_array($mode, ['tls', 'ssl'], true),
            'timeout' => 8,
        ]);
        $mailer->alwaysFrom(
            admin_setting('email_from_address') ?: config('mail.from.address'),
            admin_setting('app_name', 'XBoard'),
        );
        return $mailer;
    }

}
