<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use InvalidArgumentException;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * App\Models\Plan
 *
 * @property int $id
 * @property string $name 访问策略名称
 * @property int|null $group_id 权限组ID
 * @property int $transfer_enable 流量（GiB）
 * @property int|null $speed_limit 速度限制Mbps
 * @property array|null $tags 标签
 * @property int $sort 排序
 * @property string|null $content 访问策略描述
 * @property int|null $reset_traffic_method 流量重置方式
 * @property int|null $capacity_limit 订阅人数限制
 * @property int|null $device_limit 设备数量限制
 * @property int $created_at
 * @property int $updated_at
 * 
 * @property-read ServerGroup|null $group 关联的权限组
 */
class Plan extends Model
{
    use HasFactory;

    protected $table = 'v2_plan';
    protected $dateFormat = 'U';

    // 定义流量重置方式
    public const RESET_TRAFFIC_FOLLOW_SYSTEM = null;    // 跟随系统设置
    public const RESET_TRAFFIC_FIRST_DAY_MONTH = 0;  // 每月1号
    public const RESET_TRAFFIC_MONTHLY = 1;          // 按月重置
    public const RESET_TRAFFIC_NEVER = 2;            // 不重置
    public const RESET_TRAFFIC_FIRST_DAY_YEAR = 3;   // 每年1月1日
    public const RESET_TRAFFIC_YEARLY = 4;           // 按年重置

    protected $hidden = ['prices', 'show', 'sell', 'renew'];

    protected $fillable = [
        'group_id',
        'transfer_enable',
        'name',
        'speed_limit',
        'sort',
        'content',
        'reset_traffic_method',
        'daily_quota_bytes',
        'monthly_quota_bytes',
        'connection_limit',
        'validity_days',
        'device_limit',
        'tags',
        'allowed_protocols',
        'allowed_node_ids',
        'upload_mbps',
        'download_mbps',
    ];

    protected $casts = [
        'archived_at' => 'integer',
        'daily_quota_bytes' => 'integer',
        'monthly_quota_bytes' => 'integer',
        'connection_limit' => 'integer',
        'validity_days' => 'integer',
        'allowed_protocols' => 'array',
        'allowed_node_ids' => 'array',
        'upload_mbps' => 'integer',
        'download_mbps' => 'integer',
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'group_id' => 'integer',
        'tags' => 'array',
        'reset_traffic_method' => 'integer',
    ];

    /**
     * 获取所有可用的流量重置方式
     *
     * @return array
     */
    public static function getResetTrafficMethods(): array
    {
        return [
            self::RESET_TRAFFIC_FOLLOW_SYSTEM => '跟随系统设置',
            self::RESET_TRAFFIC_FIRST_DAY_MONTH => '每月1号',
            self::RESET_TRAFFIC_MONTHLY => '按月重置',
            self::RESET_TRAFFIC_NEVER => '不重置',
            self::RESET_TRAFFIC_FIRST_DAY_YEAR => '每年1月1日',
            self::RESET_TRAFFIC_YEARLY => '按年重置',
        ];
    }

    public function accountLimits(): array
    {
        return [
            'group_id' => $this->group_id,
            'transfer_enable' => $this->transfer_enable * 1073741824,
            'speed_limit' => $this->speed_limit,
            'device_limit' => $this->device_limit,
            'daily_quota_bytes' => $this->daily_quota_bytes,
            'monthly_quota_bytes' => $this->monthly_quota_bytes,
            'connection_limit' => $this->connection_limit,
        ];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function group(): HasOne
    {
        return $this->hasOne(ServerGroup::class, 'id', 'group_id');
    }

    /**
     * 设置流量重置方式
     *
     * @param int $method
     * @return void
     * @throws InvalidArgumentException
     */
    public function setResetTrafficMethod(int $method): void
    {
        if (!array_key_exists($method, self::getResetTrafficMethods())) {
            throw new InvalidArgumentException("Invalid reset traffic method: {$method}");
        }

        $this->reset_traffic_method = $method;
    }

}
