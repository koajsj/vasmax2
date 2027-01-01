<?php

namespace App\Http\Controllers\V2\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UserGenerate;
use App\Http\Requests\Admin\UserSendMail;
use App\Http\Requests\Admin\UserUpdate;
use App\Jobs\SendEmailJob;
use App\Models\Plan;
use App\Models\User;
use App\Services\Auth\WebCredentials;
use App\Services\SubscriptionCatalog;
use App\Services\UserService;
use App\Traits\QueryOperators;
use App\Utils\Helper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

class UserController extends Controller
{
    use QueryOperators;

    private const USER_QUERY_FIELDS = [
        'id', 'username', 'email', 'banned', 'suspended_at', 'closed_at', 'u', 'd', 'total_used',
        'transfer_enable', 'expired_at', 'created_at', 'updated_at', 'last_login_at',
        'plan_id', 'group_id', 'group_ids', 'remarks',
        'device_limit', 'speed_limit', 'is_admin', 'is_staff', 'reset_count',
    ];

    private const USER_FILTER_RELATIONS = ['plan.name', 'group.name'];

    public function resetSecret(Request $request)
    {
        $data = $request->validate(['id' => ['required', 'integer', 'min:1']]);
        DB::transaction(function () use ($data, $request): void {
            WebCredentials::lockSessionUser($request->user());
            $user = User::lockForUpdate()->findOrFail($data['id']);
            abort_if($user->is_admin || $user->is_staff || $user->closed_at !== null, 403);
            $user->token = bin2hex(random_bytes(16));
            $user->uuid = Helper::guid(true);
            $user->subscription_updated_at = time();
            $user->saveOrFail();
            WebCredentials::record($user, $request->user()->id, 'proxy_credentials_rotated_by_admin', $request->ip());
        });

        return $this->success(true)->header('Cache-Control', 'no-store');
    }

    /**
     * Apply filters and sorts to the query builder
     *
     * @param Request $request
     * @param Builder $builder
     * @return void
     */
    private function applyFiltersAndSorts(Request $request, Builder $builder): void
    {
        $this->applyFilters($request, $builder);
        $this->applySorting($request, $builder);
    }

    /**
     * Apply filters to the query builder
     *
     * @param Request $request
     * @param Builder $builder
     * @return void
     */
    private function applyFilters(Request $request, Builder $builder): void
    {
        if (!$request->has('filter')) {
            return;
        }

        $data = $request->validate([
            'filter' => ['array', 'max:20'],
            'filter.*.id' => ['required', 'string', \Illuminate\Validation\Rule::in([...self::USER_QUERY_FIELDS, ...self::USER_FILTER_RELATIONS])],
            'filter.*.value' => ['required'],
        ]);
        collect($data['filter'])->each(function ($filter) use ($builder) {
            $field = $filter['id'];
            $value = $filter['value'];
            abort_unless($value === null || is_scalar($value) || (is_array($value) && count($value) <= 100
                && collect($value)->every(fn ($item) => is_scalar($item))), 422);

            $builder->where(function ($query) use ($field, $value) {
                $this->buildFilterQuery($query, $field, $value);
            });
        });
    }

    /**
     * Build the filter query based on field and value
     *
     * @param Builder $query
     * @param string $field
     * @param mixed $value
     * @return void
     */
    private function buildFilterQuery(Builder $query, string $field, mixed $value): void
    {
        // 处理关联查询
        if (str_contains($field, '.')) {
            [$relation, $relationField] = explode('.', $field);
            $query->whereHas($relation, function ($q) use ($relationField, $value) {
                if (is_array($value)) {
                    $q->whereIn($relationField, $value);
                } else if (is_string($value) && str_contains($value, ':')) {
                    [$operator, $filterValue] = explode(':', $value, 2);
                    $this->applyQueryCondition($q, $relationField, $operator, $filterValue);
                } else {
                    $q->where($relationField, 'like', "%{$value}%");
                }
            });
            return;
        }

        // 处理数组值的 'in' 操作
        $field = match ($field) {
            'total_used' => DB::raw('(u + d)'),
            'group_ids' => 'group_id',
            default => $field,
        };
        if (is_array($value)) {
            $query->whereIn($field, $value);
            return;
        }
        if (is_int($value) || is_float($value) || is_bool($value)) {
            $query->where($field, $value);
            return;
        }

        // 处理基于运算符的过滤
        if (!is_string($value) || !str_contains($value, ':')) {
            $query->where($field, 'like', "%{$value}%");
            return;
        }

        [$operator, $filterValue] = explode(':', $value, 2);

        // 转换数字字符串为适当的类型
        if (is_numeric($filterValue)) {
            $filterValue = strpos($filterValue, '.') !== false
                ? (float) $filterValue
                : (int) $filterValue;
        }

        $this->applyQueryCondition($query, $field, $operator, $filterValue);
    }

    /**
     * Apply sorting to the query builder
     *
     * @param Request $request
     * @param Builder $builder
     * @return void
     */
    private function applySorting(Request $request, Builder $builder): void
    {
        if (!$request->has('sort')) {
            return;
        }

        $data = $request->validate([
            'sort' => ['array', 'max:5'],
            'sort.*.id' => ['required', 'string', \Illuminate\Validation\Rule::in(self::USER_QUERY_FIELDS)],
            'sort.*.desc' => ['required', 'boolean'],
        ]);
        collect($data['sort'])->each(function ($sort) use ($builder) {
            $field = match ($sort['id']) {
                'total_used' => DB::raw('(u + d)'),
                'group_ids' => 'group_id',
                default => $sort['id'],
            };
            $direction = $sort['desc'] ? 'DESC' : 'ASC';
            $builder->orderBy($field, $direction);
        });
    }

    /**
     * Fetch paginated user list with filters and sorting
     *
     * @param Request $request
     * @return \Illuminate\Http\Response
     */
    public function fetch(Request $request)
    {
        $page = $request->validate([
            'current' => ['sometimes', 'integer', 'min:1'],
            'pageSize' => ['sometimes', 'integer', 'min:1', 'max:200'],
        ]);
        $current = (int) ($page['current'] ?? 1);
        $pageSize = (int) ($page['pageSize'] ?? 10);

        $userModel = User::with(['plan:id,name', 'group:id,name'])
            ->select(DB::raw('*, (u+d) as total_used'));

        $this->applyFiltersAndSorts($request, $userModel);

        $users = $userModel->orderBy('id', 'desc')
            ->paginate($pageSize, ['*'], 'page', $current);

        $users->getCollection()->transform(function ($user): array {
            return self::transformUserData($user);
        });

        return $this->paginate($users)->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    /**
     * Transform user data for response
     *
     * @param User $user
     * @return array<string, mixed>
     */
    public static function transformUserData(User $user): array
    {
        return $user->toArray() + ['subscribe_url' => app(SubscriptionCatalog::class)->baseUrl($user)];
    }

    public function getUserInfoById(Request $request)
    {
        $request->validate([
            'id' => 'required|numeric'
        ], [
            'id.required' => '用户ID不能为空'
        ]);
        $user = User::findOrFail($request->input('id'));
        return $this->success($user)->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function update(UserUpdate $request, WebCredentials $credentials)
    {
        $params = $request->validated();
        $id = $params['id'];
        $password = $params['password'] ?? null;
        unset($params['id'], $params['password'], $params['password_confirmation']);

        $actor = $request->user();
        if ((int) $id === (int) $actor->id
            && ((array_key_exists('email', $params) && $params['email'] !== $actor->email)
                || (isset($params['username']) && strtolower($params['username']) !== $actor->username))) {
            $confirmation = $request->validate(['current_password' => ['required', 'string', 'max:1024']]);
            abort_unless(WebCredentials::verifies($confirmation['current_password'], $actor), 403, '当前密码错误。');
        }

        try {
            DB::transaction(function () use ($id, $params, $password, $credentials, $request): void {
                $plan = isset($params['plan_id'])
                    ? Plan::whereNull('archived_at')->lockForUpdate()->findOrFail($params['plan_id'])
                    : null;
                $actor = WebCredentials::lockSessionUser($request->user());
                $user = (int) $id === (int) $actor->id ? $actor : User::lockForUpdate()->findOrFail($id);
                abort_if($user->closed_at !== null, 409);
                abort_if(($user->is_admin || $user->is_staff) && $user !== $actor, 403);

                // A legacy edit form may echo counters read before the last reset.
                if (isset($params['reset_count']) && (isset($params['u']) || isset($params['d']))) {
                    abort_if((int) $params['reset_count'] !== (int) $user->reset_count, 409, '流量已重置，请刷新账号后再调整用量。');
                }
                unset($params['reset_count']);

                if (array_key_exists('banned', $params) && $params['banned'] && ($user->is_admin || $user->is_staff)) {
                    abort(403);
                }
                if ($password !== null) {
                    Gate::forUser($actor)->authorize('reset-managed-account-password', $user);
                }
                if (array_key_exists('email', $params) && $params['email'] === null
                    && (!$user->username || $user->is_admin || $user->is_staff)) {
                    abort(422, '此账号需要保留邮箱');
                }
                if (isset($params['username'])) {
                    $params['username'] = strtolower($params['username']);
                }
                $user->fill($params);
                if ($user->isDirty('banned') && $user->banned) {
                    UserService::revokeProxyAccess($user);
                    WebCredentials::record($user, $request->user()->id, 'account_banned_and_revoked', $request->ip());
                }
                if ($user->isDirty('plan_id')) {
                    $user->group_id = $plan?->group_id;
                    if ($plan !== null) {
                        $user->fill(array_diff_key($plan->accountLimits(), $params));
                    }
                }
                if ($password !== null) {
                    $credentials->replace($user, $password, true);
                    WebCredentials::record($user, $request->user()->id, 'password_reset_by_admin', $request->ip());
                } elseif ($user->isDirty(['banned', 'email', 'username', 'is_admin', 'is_staff', 'expired_at'])) {
                    $credentials->revoke($user);
                } else {
                    $user->saveOrFail();
                }
            });
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            return $this->fail([409, '用户名或邮箱已被使用']);
        }

        return $this->success(true);
    }

    /**
     * 导出用户数据为CSV格式
     *
     * @param Request $request
     * @return \Symfony\Component\HttpFoundation\StreamedResponse
     */
    public function dumpCSV(Request $request, SubscriptionCatalog $catalog)
    {

        // 优化查询：使用with预加载plan关系，避免N+1问题
        $query = User::with('plan:id,name')
            ->orderBy('id', 'asc')
            ->select([
                'id',
                'email',
                'transfer_enable',
                'u',
                'd',
                'expired_at',
                'token',
                'plan_id'
            ]);

        $this->applyFilters($request, $query);

        $filename = 'users_' . date('Y-m-d_His') . '.csv';

        return response()->streamDownload(function () use ($query, $catalog) {
            // 打开输出流
            $output = fopen('php://output', 'w');

            // 添加BOM标记，确保Excel正确显示中文
            fprintf($output, chr(0xEF) . chr(0xBB) . chr(0xBF));

            // 写入CSV头部
            fputcsv($output, [
                '邮箱',
                '总流量',
                '剩余流量',
                '套餐到期时间',
                '订阅计划',
                '订阅地址'
            ]);

            // 分批处理数据以减少内存使用
            $query->chunkById(500, function ($users) use ($output, $catalog) {
                foreach ($users as $user) {
                    try {
                        $row = [
                            self::csvCell($user->email),
                            Helper::trafficConvert($user->transfer_enable),
                            Helper::trafficConvert($user->transfer_enable - ($user->u + $user->d)),
                            $user->expired_at ? date('Y-m-d H:i:s', $user->expired_at) : '长期有效',
                            $user->plan ? self::csvCell($user->plan->name) : '无订阅',
                            $catalog->baseUrl($user)
                        ];
                        fputcsv($output, $row);
                    } catch (\Exception $e) {
                        Log::error('用户 CSV 行导出失败', [
                            'user_id' => $user->id,
                            'exception' => $e::class,
                        ]);
                        continue; // 继续处理下一条记录
                    }
                }

                // 清理内存
                gc_collect_cycles();
            });

            fclose($output);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'no-store',
            'Referrer-Policy' => 'no-referrer'
        ]);
    }

    private static function csvCell(?string $value): ?string
    {
        return $value !== null && preg_match('/^(?:[\t\r\n]|\s*[=+@-])/', $value) ? "'" . $value : $value;
    }

    public function generate(UserGenerate $request, UserService $users)
    {
        $data = $request->validated();
        $amount = isset($data['email_prefix']) ? 1 : $data['generate_count'];
        try {
            $accounts = DB::transaction(function () use ($request, $data, $amount, $users): array {
                $accounts = [];
                for ($index = 0; $index < $amount; $index++) {
                    $prefix = $data['email_prefix'] ?? bin2hex(random_bytes(8));
                    $user = $users->createUser([
                        'email' => $prefix . '@' . $data['email_suffix'],
                        'password' => $data['password'],
                        'plan_id' => $data['plan_id'] ?? null,
                    ] + array_intersect_key($data, ['expired_at' => true]));
                    $user->password_changed_at = time();
                    $user->must_change_password = true;
                    $user->saveOrFail();
                    WebCredentials::record($user, $request->user()->id, 'account_created', $request->ip());
                    $accounts[] = ['email' => $user->email, 'id' => $user->id];
                }
                // Hashing a batch may outlive the issuing session. Recheck before commit.
                WebCredentials::lockSessionUser($request->user());
                return $accounts;
            });
        } catch (\Illuminate\Database\UniqueConstraintViolationException) {
            return $this->fail([409, '邮箱已被使用']);
        }

        if ($request->boolean('download_csv')) {
            return response()->streamDownload(function () use ($accounts) {
                $output = fopen('php://output', 'w');
                fputcsv($output, ['账号', '用户ID']);
                foreach ($accounts as $account) {
                    fputcsv($output, [self::csvCell($account['email']), $account['id']]);
                }
                fclose($output);
            }, 'users.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
        }

        return $this->success(isset($data['email_prefix']) ? true : $accounts);
    }

    public function sendMail(UserSendMail $request)
    {
        $builder = User::whereNotNull('email')->whereNull('closed_at');
        $this->applyFilters($request, $builder);

        $subject = $request->input('subject');
        $content = $request->input('content');
        $templateValue = [
            'name' => admin_setting('app_name', 'XBoard'),
            'url' => admin_setting('app_url'),
            'content' => $content
        ];

        $chunkSize = 1000;

        $builder->chunkById($chunkSize, function ($users) use ($subject, $templateValue) {
            foreach ($users as $user) {
                dispatch(new SendEmailJob([
                    'email' => $user->email,
                    'subject' => $subject,
                    'template_name' => 'notify',
                    'template_value' => $templateValue
                ], 'send_email_mass'));
            }
        });

        return $this->success(true);
    }

    public function ban(Request $request, WebCredentials $credentials)
    {
        $data = $request->validate([
            'filter' => ['required_without:ids', 'array', 'min:1'],
            'ids' => ['required_without:filter', 'array', 'min:1', 'max:500'],
            'ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'reason' => ['required', 'string', 'max:512'],
        ]);

        $count = DB::transaction(function () use ($request, $data, $credentials): int {
            WebCredentials::lockSessionUser($request->user());
            $users = User::where('is_admin', false)->where('is_staff', false)
                ->where('banned', false)->whereNull('closed_at');
            if (isset($data['ids'])) {
                $users->whereIn('id', $data['ids']);
            }
            $this->applyFilters($request, $users);
            $targets = $users->orderBy('id')->limit(501)->lockForUpdate()->get();
            abort_if($targets->count() > 500, 422, '每次最多封禁 500 个账号');
            foreach ($targets as $target) {
                $target->banned = true;
                $target->suspended_at = null;
                UserService::revokeProxyAccess($target);
                $credentials->revoke($target);
                WebCredentials::record($target, $request->user()->id, 'account_banned_and_revoked', $request->ip(), $data['reason']);
            }
            return $targets->count();
        });

        return $this->success(['count' => $count, 'node_sync_confirmed' => false]);
    }

    public function destroy(Request $request, WebCredentials $credentials)
    {
        $request->merge(['state' => 'closed', 'reason' => $request->input('reason', '管理员关闭账号')]);
        return app(ManagedAccountController::class)->state($request, $credentials);
    }
}
