<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Auth\WebCredentials;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ResetPassword extends Command
{
    protected $signature = 'reset:password {email : Account email or username}';
    protected $description = '交互式重置账号的 Web 密码';

    public function handle(WebCredentials $credentials): int
    {
        if (!$this->input->isInteractive()) {
            $this->error('请在交互式终端中输入密码。');
            return self::FAILURE;
        }

        $identifier = $this->argument('email');
        $user = str_contains($identifier, '@')
            ? User::where('email', $identifier)->first()
            : User::where('username', strtolower($identifier))->first();
        if (!$user || $user->closed_at !== null) {
            $this->error('账号不可用。');
            return self::FAILURE;
        }

        $password = $this->secret('新密码');
        $validator = Validator::make([
            'password' => $password,
            'password_confirmation' => $this->secret('确认新密码'),
        ], ['password' => WebCredentials::passwordRules()]);
        if ($validator->fails()) {
            $this->error($validator->errors()->first('password'));
            return self::FAILURE;
        }

        DB::transaction(function () use ($user, $credentials, $password): void {
            $current = User::lockForUpdate()->findOrFail($user->id);
            abort_if($current->closed_at !== null, 409);
            $credentials->replace($current, $password, !$current->is_admin && !$current->is_staff);
            WebCredentials::record($current, null, 'password_reset_by_console', null);
        });
        $this->info('密码已重置，旧的 Web 登录会话已撤销。');
        return self::SUCCESS;
    }
}
