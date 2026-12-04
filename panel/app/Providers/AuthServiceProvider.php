<?php

namespace App\Providers;

use App\Models\User;
use App\Services\Auth\AdminAccess;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Gate;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * 策略映射
     * @var array<class-string, class-string>
     */
    protected $policies = [
        // 'App\Model' => 'App\Policies\ModelPolicy',
    ];

    /**
     * 注册任何认证/授权服务
     * @return void
     */
    public function boot()
    {
        $this->registerPolicies();

        Gate::define('reset-managed-account-password', function (User $actor, User $target): bool {
            return AdminAccess::isFull($actor) && $actor->allowsWebLogin() && !$actor->must_change_password
                && $target->closed_at === null
                && ((!$target->is_admin && !$target->is_staff) || $actor->is($target));
        });
    }
}
