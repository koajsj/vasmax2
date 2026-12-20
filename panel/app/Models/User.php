<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * App\Models\User
 *
 * @property int $id 用户ID
 * @property string $email 邮箱
 * @property string $password 密码
 * @property string|null $password_algo 加密方式
 * @property string|null $password_salt 加密盐
 * @property string $token 订阅令牌
 * @property string $uuid
 * @property int|null $invite_user_id 邀请人
 * @property int|null $plan_id 订阅ID
 * @property int|null $group_id 权限组ID
 * @property int|null $transfer_enable 流量配额（字节）
 * @property int|null $speed_limit 限速Mbps
 * @property int|null $u 上行流量
 * @property int|null $d 下行流量
 * @property int|null $banned 是否封禁
 * @property int|null $remind_expire 到期提醒
 * @property int|null $remind_traffic 流量提醒
 * @property int|null $expired_at 过期时间
 * @property int|null $balance 余额
 * @property int|null $commission_balance 佣金余额
 * @property float $commission_rate 返佣比例
 * @property int|null $commission_type 返佣类型
 * @property int|null $device_limit 设备限制数量
 * @property int|null $discount 折扣
 * @property int|null $last_login_at 最后登录时间
 * @property int|null $parent_id 父账户ID
 * @property int|null $is_admin 是否管理员
 * @property int|null $next_reset_at 下次流量重置时间
 * @property int|null $last_reset_at 上次流量重置时间
 * @property int|null $telegram_id Telegram ID
 * @property int $reset_count 流量重置次数
 * @property int $created_at
 * @property int $updated_at
 * @property bool $commission_auto_check 是否自动计算佣金
 *
 * @property-read \App\Models\Plan|null $plan 用户订阅计划
 * @property-read ServerGroup|null $group 权限组
 * @property-read \Illuminate\Database\Eloquent\Collection<int, StatUser> $stat 统计信息
 * @property-read \Illuminate\Database\Eloquent\Collection<int, TrafficResetLog> $trafficResetLogs 流量重置记录
 * @property-read User|null $parent 父账户
 * @property-read string $subscribe_url 订阅链接（动态生成）
 */
class User extends Authenticatable
{
    use HasApiTokens;
    protected $table = 'v2_user';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'banned' => 'boolean',
        'must_change_password' => 'boolean',
        'web_session_version' => 'integer',
        'password_changed_at' => 'integer',
        'subscription_updated_at' => 'integer',
        'suspended_at' => 'integer',
        'closed_at' => 'integer',
        'allowed_protocols' => 'array',
        'allowed_node_ids' => 'array',
        'connection_limit' => 'integer',
        'daily_quota_bytes' => 'integer',
        'monthly_quota_bytes' => 'integer',
        'is_admin' => 'boolean',
        'is_staff' => 'boolean',
        'remind_expire' => 'boolean',
        'remind_traffic' => 'boolean',
        'commission_auto_check' => 'boolean',
        'commission_rate' => 'float',
        'next_reset_at' => 'timestamp',
        'last_reset_at' => 'timestamp',
    ];
    protected $hidden = [
        'password', 'password_algo', 'password_salt', 'web_session_version', 'remember_token',
        'balance', 'commission_balance', 'commission_rate', 'commission_type', 'commission_auto_check',
        'discount', 'invite_user_id',
    ];

    /**
     * 获取用户订阅计划
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class, 'plan_id', 'id');
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(ServerGroup::class, 'group_id', 'id');
    }

    public function stat(): HasMany
    {
        return $this->hasMany(StatUser::class, 'user_id', 'id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id', 'id');
    }

    /**
     * 关联流量重置记录
     */
    public function trafficResetLogs(): HasMany
    {
        return $this->hasMany(TrafficResetLog::class, 'user_id', 'id');
    }

    /**
     * 检查用户是否处于活跃状态
     */
    public function isActive(): bool
    {
        return !$this->proxyAccessBlocked() && $this->plan_id !== null;
    }

    public function loginHistory(int $page): array
    {
        $events = DB::table('v2_account_security_event')->where('user_id', $this->id)
            ->whereIn('action', ['login', 'password_changed', 'password_reset_by_admin', 'password_reset_via_email'])
            ->orderByDesc('created_at')->orderByDesc('id')
            ->simplePaginate(20, ['id', 'action', 'ip', 'created_at'], 'page', $page);
        return [
            'items' => array_map(static fn (object $event) => (array) $event, $events->items()),
            'has_more' => $events->hasMorePages(),
        ];
    }

    public function allowsWebLogin(): bool
    {
        return !$this->isAccessDisabled()
            && ($this->is_admin || $this->is_staff || !$this->isExpired());
    }

    // SQL counterpart of !proxyAccessBlocked(). Plan, quota and node checks belong to the caller.
    public function scopeProxyEligible(Builder $query): Builder
    {
        return $query->where('banned', false)->whereNull('suspended_at')->whereNull('closed_at')
            ->where(fn (Builder $expiry) => $expiry->whereNull('expired_at')->orWhere('expired_at', '>', time()));
    }

    public function proxyAccessBlocked(): bool
    {
        return $this->isAccessDisabled() || $this->isExpired();
    }

    public function isAccessDisabled(): bool
    {
        return $this->banned || $this->suspended_at !== null || $this->closed_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expired_at !== null && $this->expired_at <= time();
    }

    /** 
     * 检查用户是否可用节点流量且充足
     */
    public function isAvailable(): bool
    {     
        return $this->isActive() && $this->getRemainingTraffic() > 0;   
    }

    /**
     * 检查是否需要重置流量
     */
    public function shouldResetTraffic(): bool
    {
        return $this->isActive() &&
               $this->next_reset_at !== null &&
               $this->next_reset_at <= time();
    }

    /**
     * 获取总使用流量
     */
    public function getTotalUsedTraffic(): int
    {
        return ($this->u ?? 0) + ($this->d ?? 0);
    }

    /**
     * 获取剩余流量
     */
    public function getRemainingTraffic(): int
    {
        $used = $this->getTotalUsedTraffic();
        $total = $this->transfer_enable ?? 0;
        return max(0, $total - $used);
    }

    /**
     * 获取流量使用百分比
     */
    public function getTrafficUsagePercentage(): float
    {
        $total = $this->transfer_enable ?? 0;
        if ($total <= 0) {
            return 0;
        }
        
        $used = $this->getTotalUsedTraffic();
        return min(100, ($used / $total) * 100);
    }
}
