<?php

namespace App\Http\Controllers\V2\Admin;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UserGenerate;
use App\Http\Requests\Admin\UserSendMail;
use App\Http\Requests\Admin\UserUpdate;
use App\Jobs\SendEmailJob;
use App\Models\Plan;
use App\Models\User;
use App\Models\UserLoginLog;
use App\Support\ClientIp;
use App\Services\AuthService;
use App\Services\NodeSyncService;
use App\Services\Plugin\HookManager;
use App\Services\UserService;
use App\Traits\QueryOperators;
use App\Utils\Helper;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\Request;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class UserController extends Controller
{
    use QueryOperators;

    public function resetSecret(Request $request)
    {
        $user = User::find($request->input('id'));
        if (!$user)
            return $this->fail([400202, '用户不存在']);
        $user->token = Helper::guid();
        $user->uuid = Helper::guid(true);
        $result = $user->save();

        if ($result) {
            HookManager::call('admin.user.secret.reset', [
                'user' => $user,
                'request' => $request,
            ]);
        }

        return $this->success($result);
    }

    // Apply filters and sorts to the query builder.
    private function applyFiltersAndSorts(Request $request, Builder|QueryBuilder $builder): void
    {
        \App\Support\AdminListQuery::validate($request, 'id email invite_user_id telegram_id plan_id group_id banned balance commission_balance commission_rate is_admin is_staff transfer_enable u d total_used online_count speed_limit device_limit expired_at last_login_at last_reset_at next_reset_at created_at updated_at', ['invite_user.email', 'group_ids', 'search', 'remarks', 'token']);
        $this->applyFilters($request, $builder);
        $this->applySorting($request, $builder);
    }

    // Apply filters to the query builder.
    private function applyFilters(Request $request, Builder|QueryBuilder $builder): void
    {
        if (!$request->has('filter')) {
            return;
        }

        collect($request->input('filter'))->each(function ($filter) use ($builder) {
            $field = $filter['id'];
            $value = $filter['value'];
            $logic = strtolower($filter['logic'] ?? 'and');

            if ($logic === 'or') {
                $builder->orWhere(function ($query) use ($field, $value) {
                    $this->buildFilterQuery($query, $field, $value);
                });
            } else {
                $builder->where(function ($query) use ($field, $value) {
                    $this->buildFilterQuery($query, $field, $value);
                });
            }
        });
    }

    // Build one filter query condition.
    private function buildFilterQuery(Builder|QueryBuilder $query, string $field, mixed $value): void
    {
        if ($field === 'search') {
            $keyword = trim((string) $value);
            if ($keyword === '') {
                return;
            }
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $keyword);
            $normalizedEmail = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], User::normalizeEmail($keyword));
            $query->where(function ($subQuery) use ($keyword, $escaped, $normalizedEmail) {
                $subQuery->where('email', 'like', "%{$normalizedEmail}%")
                    ->orWhere('remarks', 'like', "%{$escaped}%")
                    ->orWhere('token', 'like', "%{$escaped}%");
                if (ctype_digit($keyword)) {
                    $subQuery->orWhere('id', (int) $keyword);
                }
            });
            return;
        }

        // 处理关联查询
        if (str_contains($field, '.')) {
            if (!$query instanceof Builder) {
                throw \Illuminate\Validation\ValidationException::withMessages(['filter' => 'Relation filter requires a user query.']);
            }
            [$relation, $relationField] = explode('.', $field);
            $query->whereHas($relation, function ($q) use ($relationField, $value) {
                if (is_array($value)) {
                    $values = $relationField === 'email'
                        ? array_map(static fn ($value) => User::normalizeEmail((string) $value), $value)
                        : $value;
                    $q->whereIn($relationField, $values);
                } elseif (is_string($value) && str_contains($value, ':')) {
                    [$operator, $filterValue] = explode(':', $value, 2);
                    if ($relationField === 'email') {
                        $filterValue = User::normalizeEmail($filterValue);
                    }
                    $this->applyQueryCondition($q, $relationField, $operator, $filterValue);
                } else {
                    $filterValue = $relationField === 'email' ? User::normalizeEmail((string) $value) : $value;
                    $q->where($relationField, 'like', "%{$filterValue}%");
                }
            });
            return;
        }

        $queryField = match ($field) {
            'group_ids' => 'group_id',
            'total_used' => DB::raw('(u + d)'),
            default => $field,
        };

        // 处理数组值的 'in' 操作
        if (is_array($value)) {
            $values = $field === 'email'
                ? array_map(static fn ($value) => User::normalizeEmail((string) $value), $value)
                : $value;
            $query->whereIn($queryField, $values);
            return;
        }

        // 处理基于运算符的过滤
        if (!is_string($value) || !str_contains($value, ':')) {
            $filterValue = $field === 'email' ? User::normalizeEmail((string) $value) : $value;
            $query->where($queryField, 'like', "%{$filterValue}%");
            return;
        }

        [$operator, $filterValue] = explode(':', $value, 2);
        if ($field === 'email') {
            $filterValue = User::normalizeEmail($filterValue);
        }

        // 转换数字字符串为适当的类型
        if (is_numeric($filterValue)) {
            $filterValue = strpos($filterValue, '.') !== false
                ? (float) $filterValue
                : (int) $filterValue;
        }

        // 处理计算字段


        $this->applyQueryCondition($query, $queryField, $operator, $filterValue);
    }

    // Apply sorting rules to the query builder.
    private function applySorting(Request $request, Builder|QueryBuilder $builder): void
    {
        if (!$request->has('sort')) {
            return;
        }

        collect($request->input('sort'))->each(function ($sort) use ($builder) {
            $field = $sort['id'];
            $direction = filter_var($sort['desc'], FILTER_VALIDATE_BOOLEAN) ? 'DESC' : 'ASC';
            $builder->orderBy($field === 'total_used' ? DB::raw('(u + d)') : $field, $direction);
        });
    }

    // Resolve bulk operation scope and normalize user_ids.
    private function resolveScope(Request $request): array
    {
        $scope = $request->input('scope');
        $userIds = $request->input('user_ids');

        $hasSelection = is_array($userIds) && count(array_filter($userIds, static fn($v) => is_numeric($v))) > 0;
        $hasFilter = $request->has('filter') && !empty($request->input('filter'));

        if (!in_array($scope, ['selected', 'filtered', 'all'], true)) {
            if ($hasSelection) {
                $scope = 'selected';
            } elseif ($hasFilter) {
                $scope = 'filtered';
            } else {
                $scope = 'all';
            }
        }

        $normalizedIds = [];
        if ($scope === 'selected') {
            $normalizedIds = is_array($userIds) ? $userIds : [];
            $normalizedIds = array_values(array_unique(array_map(static function ($v) {
                return is_numeric($v) ? (int) $v : null;
            }, $normalizedIds)));
            $normalizedIds = array_values(array_filter($normalizedIds, static fn($v) => is_int($v)));
        }

        return [
            'scope' => $scope,
            'user_ids' => $normalizedIds,
        ];
    }

    private function resolveBulkWriteScope(Request $request): array
    {
        $request->validate([
            'scope' => 'sometimes|required|in:selected,filtered,all',
        ]);
        $target = $this->resolveScope($request);
        if ($target['scope'] === 'all' && !$request->has('scope') && $request->has('user_ids')) {
            $target['scope'] = 'selected';
        } elseif ($target['scope'] === 'all' && !$request->has('scope') && $request->has('filter')) {
            $target['scope'] = 'filtered';
        }
        if ($target['scope'] === 'selected') {
            $request->validate(['user_ids' => 'required|array|min:1', 'user_ids.*' => 'required|integer|min:1']);
        } elseif ($target['scope'] === 'filtered') {
            $request->validate(['filter' => 'required|array|min:1', 'filter.*' => 'required|array', 'filter.*.value' => 'required']);
            foreach ($request->input('filter') as $filter) {
                $value = $filter['value'];
                if (is_string($value) && str_contains($value, ':') && !in_array($value, ['null:', 'notnull:'], true)
                    && trim(explode(':', $value, 2)[1]) === '') {
                    throw \Illuminate\Validation\ValidationException::withMessages(['filter' => 'Empty filter value.']);
                }
            }
        }
        return $target;
    }

    // Fetch paginated user list (filters + sorting).
    public function fetch(Request $request)
    {
        $current = $request->input('current', 1);
        $pageSize = $request->input('pageSize', 10);

        $userModel = User::query()
            ->with(['plan:id,name', 'invite_user:id,email', 'group:id,name'])
            ->select((new User())->getTable() . '.*')
            ->selectRaw('(u + d) as total_used');

        $userModel = HookManager::filter('admin.user.fetch.query', $userModel, $request);

        $this->applyFiltersAndSorts($request, $userModel);

        $users = $userModel->orderBy('id', 'desc')
            ->paginate($pageSize, ['*'], 'page', $current);

        $users->getCollection()->transform(function ($user): array {
            return self::transformUserData($user);
        });

        return $this->paginate($users);
    }

    // Transform user fields for API response.
    public static function transformUserData(User $user): array
    {
        $model = $user;
        $user = $user->toArray();
        $user['balance'] = $user['balance'] / 100;
        $user['commission_balance'] = $user['commission_balance'] / 100;
        $user['subscribe_url'] = Helper::getSubscribeUrl($user['token']);
        return HookManager::filter('admin.user.transform', $user, $model);
    }

    public function getUserInfoById(Request $request)
    {
        $request->validate([
            'id' => 'required|numeric'
        ], [
            'id.required' => '用户ID不能为空'
        ]);
        $user = User::find($request->input('id'))->load('invite_user');
        $user = HookManager::filter('admin.user.detail', $user, $request);
        return $this->success($user);
    }

    /**
     * Fetch paginated login logs for a specific user (admin read-only).
     */
    public function loginLogs(Request $request)
    {
        $validated = $request->validate([
            'user_id' => 'required|integer|min:1',
            'page' => 'nullable|integer|min:1',
            'pageSize' => 'nullable|integer|min:1|max:100',
            'ip' => 'nullable|string|max:64',
        ]);

        $page = (int) ($validated['page'] ?? 1);
        $pageSize = (int) ($validated['pageSize'] ?? 10);
        $ip = trim((string) ($validated['ip'] ?? ''));

        $query = UserLoginLog::query()
            ->select([
                'id',
                'ip',
                'ip_subnet',
                'ip_location',
                'device_summary',
                'user_agent',
                'login_type',
                'created_at',
            ])
            ->where('user_id', (int) $validated['user_id']);

        if ($ip !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $ip);
            $query->where(function ($subQuery) use ($escaped) {
                $subQuery->where('ip', 'like', "%{$escaped}%")
                    ->orWhere('ip_subnet', 'like', "%{$escaped}%");
            });
        }

        $locale = ClientIp::resolveLocaleFromRequest($request);
        $logs = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($pageSize, ['*'], 'page', $page);

        $logs->getCollection()->transform(function (UserLoginLog $log) use ($locale) {
            $log->ip_location = ClientIp::resolveLocationForLocale($log->ip, $locale, $log->ip_location);
            return $log;
        });

        return $this->paginate($logs);
    }

    public function setInviteUser(Request $request)
    {
        $data = $request->validate([
            'id' => 'required|integer|exists:App\\Models\\User,id',
            'invite_user_id' => 'nullable|integer|different:id|exists:App\\Models\\User,id',
        ]);
        return DB::transaction(function () use ($data) {
            $user = User::lockForUpdate()->findOrFail($data['id']);
            $parent = $data['invite_user_id'] ?? null;
            $this->validateInviter($user, $parent);
            $user->update(['invite_user_id' => $parent]);
            return $this->success(true);
        }, 3);
    }

    // The caller holds the target row; keep every parent link stable until the change commits.
    private function validateInviter(User $user, ?int $parent): void
    {
        $seen = [$user->id => true];
        $id = $parent;
        while ($id !== null) {
            if (isset($seen[$id])) {
                throw new ApiException('邀请关系不能形成循环', 422);
            }
            $seen[$id] = true;
            $ancestor = User::lockForUpdate()->find($id, ['id', 'invite_user_id']);
            if (!$ancestor && $id === $parent) {
                throw new ApiException('邀请用户不存在');
            }
            $id = $ancestor?->invite_user_id;
        }
    }

    public function update(UserUpdate $request)
    {
        try {
            if ($request->hasAny(['password', 'invite_user_email', 'expected_balance', 'expected_commission_balance'])) {
                return DB::transaction(fn () => $this->updateUser($request, true), 3);
            }
            return $this->updateUser($request);
        } catch (ApiException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '保存失败']);
        }
    }

    private function updateUser(UserUpdate $request, bool $lockUser = false)
    {
        $params = $request->validated();

        $query = User::query()->useWritePdo();
        if ($lockUser) {
            $query->lockForUpdate();
        }
        $user = $query->find($request->input('id'));
        if (!$user) {
            return $this->fail([400202, '用户不存在']);
        }
        foreach (['balance', 'commission_balance'] as $field) {
            $expected = 'expected_' . $field;
            if (isset($params[$field], $params[$expected])
                && (int) round($params[$expected] * 100) !== (int) $user->{$field}) {
                return $this->fail([409, '余额已发生变化，请重新打开用户资料后再保存']);
            }
            unset($params[$expected]);
        }
        if (isset($params['email'])) {
            $existingUser = User::byEmail($params['email'])->first();
            if ($existingUser && $existingUser->id !== $user->id) {
                return $this->fail([400201, '邮箱已被使用']);
            }
        }
        // 处理密码（若與現有密碼相同，避免瀏覽器自動填入觸發重複雜湊與踢除登入）
        if (isset($params['password'])) {
            if (Helper::multiPasswordVerify($user->password_algo, $user->password_salt, $params['password'], $user->password)) {
                unset($params['password']);
            } else {
                $params['password'] = password_hash($params['password'], PASSWORD_DEFAULT);
                $params['password_algo'] = NULL;
            }
        } else {
            unset($params['password']);
        }
        // 处理订阅计划
        if (isset($params['plan_id'])) {
            $plan = Plan::query()->useWritePdo()->find($params['plan_id']);
            if (!$plan) {
                return $this->fail([400202, '订阅计划不存在']);
            }
            $params['group_id'] = $plan->group_id;
        } elseif (array_key_exists('plan_id', $params)) {
            $params['group_id'] = null;
        }
        // 处理邀请用户
        if (array_key_exists('invite_user_email', $params)) {
            $email = $params['invite_user_email'];
            unset($params['invite_user_email']);
            $params['invite_user_id'] = null;
            if ($email !== null) {
                $inviter = User::byEmail($email)->lockForUpdate()->first(['id']);
                if (!$inviter) {
                    return $this->fail([400202, '邀请用户不存在']);
                }
                $params['invite_user_id'] = $inviter->id;
            }
        }

        if (isset($params['balance'])) {
            $params['balance'] = (int) round($params['balance'] * 100);
        }
        if (isset($params['commission_balance'])) {
            $params['commission_balance'] = (int) round($params['commission_balance'] * 100);
        }

        $params = HookManager::filter('admin.user.update.params', $params, $request, $user);
        if (!$lockUser && (array_key_exists('invite_user_id', $params) || isset($params['password']))) {
            // A plugin can add an inviter to an otherwise ordinary edit.
            return DB::transaction(function () use ($user, $params, $request) {
                $lockedUser = User::lockForUpdate()->findOrFail($user->id);
                return $this->saveUserUpdate($request, $lockedUser, $params);
            }, 3);
        }
        return $this->saveUserUpdate($request, $user, $params);
    }

    private function saveUserUpdate(UserUpdate $request, User $user, array $params)
    {
        if (array_key_exists('invite_user_id', $params)) {
            $this->validateInviter($user, $params['invite_user_id']);
        }
        if (isset($params['banned']) && (int) $params['banned'] === 1) {
            $authService = new AuthService($user);
            $authService->removeAllSessions();
        }

        HookManager::call('admin.user.update.before', [
            'user' => $user,
            'params' => $params,
            'request' => $request,
        ]);

        $user->fill($params);
        $revokeSessions = $user->isDirty('password');
        if (!$user->save()) {
            throw new \RuntimeException('User update failed');
        }
        if ($revokeSessions) {
            (new AuthService($user))->removeAllSessions();
        }

        HookManager::call('admin.user.update.after', [
            'user' => $user->refresh(),
            'params' => $params,
            'request' => $request,
        ]);

        return $this->success(true);
    }

    // Export users to CSV.
    public function dumpCSV(Request $request)
    {
        gc_enable(); // 启用垃圾回收

        $scopeInfo = $this->resolveScope($request);
        $scope = $scopeInfo['scope'];
        $userIds = $scopeInfo['user_ids'];

        if ($scope === 'selected') {
            if (empty($userIds)) {
                return $this->fail([422, 'user_ids不能为空']);
            }
        }

        // 优化查询：使用with预加载plan关系，避免N+1问题
        $query = User::query()
            ->with('plan:id,name')
            ->orderBy('id', 'asc')
            ->select([
                'email',
                'balance',
                'commission_balance',
                'transfer_enable',
                'u',
                'd',
                'expired_at',
                'token',
                'plan_id'
            ]);

        if ($scope === 'selected') {
            $query->whereIn('id', $userIds);
        } elseif ($scope === 'filtered') {
            $this->applyFiltersAndSorts($request, $query);
        } // all: ignore filter/sort

        $filename = 'users_' . date('Y-m-d_His') . '.csv';

        return response()->streamDownload(function () use ($query) {
            // 打开输出流
            $output = fopen('php://output', 'w');

            // 添加BOM标记，确保Excel正确显示中文
            fprintf($output, chr(0xEF) . chr(0xBB) . chr(0xBF));

            // 写入CSV头部
            fputcsv($output, [
                '邮箱',
                '余额',
                '推广佣金',
                '总流量',
                '剩余流量',
                '套餐到期时间',
                '订阅计划',
                '订阅地址'
            ]);

            // 分批处理数据以减少内存使用
            $query->chunk(500, function ($users) use ($output) {
                foreach ($users as $user) {
                    try {
                        $row = [
                            $user->email,
                            number_format($user->balance / 100, 2),
                            number_format($user->commission_balance / 100, 2),
                            Helper::trafficConvert($user->transfer_enable),
                            Helper::trafficConvert($user->transfer_enable - ($user->u + $user->d)),
                            $user->expired_at ? date('Y-m-d H:i:s', $user->expired_at) : '长期有效',
                            $user->plan ? $user->plan->name : '无订阅',
                            Helper::getSubscribeUrl($user->token)
                        ];
                        fputcsv($output, $row);
                    } catch (\Exception $e) {
                        Log::error('CSV导出错误: ' . $e->getMessage(), [
                            'user_id' => $user->id,
                            'email' => $user->email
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
            'Content-Disposition' => 'attachment; filename="' . $filename . '"'
        ]);
    }

    public function generate(UserGenerate $request)
    {
        if ($request->input('generate_count')) {
            return $this->multiGenerate($request);
        }

        if ($request->filled('email_prefix')) {
            // Single user generation with email_prefix
            $email = User::normalizeEmail($request->input('email_prefix') . '@' . $request->input('email_suffix'));

            if (User::byEmail($email)->exists()) {
                return $this->fail([400201, '邮箱已存在于系统中']);
            }

            $userService = app(UserService::class);
            $user = $userService->createAndSaveUser([
                'email' => $email,
                'password' => $request->input('password') ?? $email,
                'plan_id' => $request->input('plan_id'),
                'expired_at' => $request->input('expired_at'),
            ]);

            if (!$user) {
                return $this->fail([500, '生成失败']);
            }
            return $this->success(true);
        }
    }

    private function saveGeneratedUsers(array $usersData): array
    {
        $userService = app(UserService::class);
        return DB::transaction(function () use ($usersData, $userService) {
            $users = [];
            foreach ($usersData as $data) {
                $users[] = $userService->createAndSaveUser($data) ?? throw new \RuntimeException('生成失败');
            }
            return $users;
        }, 3);
    }

    private function multiGenerate(Request $request)
    {
        $prefix = $request->filled('email_prefix') ? $request->input('email_prefix') : null;
        $suffix = $request->input('email_suffix');
        $count = (int) $request->input('generate_count');
        $usersData = [];
        for ($i = 1; $i <= $count; $i++) {
            $local = $prefix === null ? Helper::randomChar(6) : "{$prefix}_{$i}";
            $email = User::normalizeEmail("{$local}@{$suffix}");
            $usersData[] = [
                'email' => $email,
                'password' => $request->input('password') ?? $email,
                'plan_id' => $request->input('plan_id'),
                'expired_at' => $request->input('expired_at'),
            ];
        }

        // UserGenerate limits each batch to 500. On conflict let the database
        // compare addresses in input order using its own collation.
        if ($prefix !== null && User::whereIn('email', array_column($usersData, 'email'))->exists()) {
            foreach ($usersData as $data) {
                if (User::byEmail($data['email'])->exists()) {
                    return $this->fail([400201, '邮箱 ' . $data['email'] . ' 已存在于系统中']);
                }
            }
        }

        try {
            $users = $this->saveGeneratedUsers($usersData);
        } catch (\Exception $e) {
            return $this->fail([500, '生成失败']);
        }

        // 判断是否导出 CSV
        if ($request->input('download_csv')) {
            $headers = [
                'Content-Type' => 'text/csv',
                'Content-Disposition' => 'attachment; filename="users.csv"',
            ];
            $callback = function () use ($users, $request) {
                $handle = fopen('php://output', 'w');
                fputcsv($handle, ['账号', '密码', '过期时间', 'UUID', '创建时间', '订阅地址']);
                foreach (array_chunk($users, 100) as $batch) {
                    $ids = array_map(fn (User $user) => $user->getKey(), $batch);
                    $fresh = User::query()->useWritePdo()->findOrFail($ids)->keyBy('id');
                    foreach ($ids as $id) {
                        $row = $this->generatedUserRow($fresh->get($id), $request);
                        fputcsv($handle, [$row['email'], $row['password'], $row['expired_at'],
                            $row['uuid'], $row['created_at'], $row['subscribe_url']]);
                    }
                }
                fclose($handle);
            };
            return response()->streamDownload($callback, 'users.csv', $headers);
        }

        return response()->json([
            'code' => 0,
            'message' => '批量生成成功',
            'data' => array_map(fn (User $user) => $this->generatedUserRow($user, $request), $users),
        ]);
    }

    private function generatedUserRow(User $user, Request $request): array
    {
        return [
            'email' => $user->email,
            'password' => $request->input('password') ?? $user->email,
            'expired_at' => $user->expired_at === null ? '长期有效' : date('Y-m-d H:i:s', $user->expired_at),
            'uuid' => $user->uuid,
            'created_at' => date('Y-m-d H:i:s', $user->created_at),
            'subscribe_url' => Helper::getSubscribeUrl($user->token),
        ];
    }

    public function sendMail(UserSendMail $request)
    {
        $scopeInfo = $this->resolveBulkWriteScope($request);
        $scope = $scopeInfo['scope'];
        $userIds = $scopeInfo['user_ids'];

        if ($scope === 'selected') {
            if (empty($userIds)) {
                return $this->fail([422, 'user_ids不能为空']);
            }
        }



        $builder = User::query()
            ->with('plan:id,name')
            ->orderBy('id', 'desc');

        if ($scope === 'filtered') {
            // filtered: apply filters/sort
            $this->applyFiltersAndSorts($request, $builder);
        } elseif ($scope === 'selected') {
            $builder->whereIn('id', $userIds);
        } // all: ignore filter/sort

        $subject = $request->input('subject');
        $content = $request->input('content');
        $appName = admin_setting('app_name', 'XBoard');
        $appUrl = admin_setting('app_url');

        $chunkSize = 1000;

        $builder->chunk($chunkSize, function ($users) use ($subject, $content, $appName, $appUrl) {
            foreach ($users as $user) {
                $vars = [
                    'app.name' => $appName,
                    'app.url' => $appUrl,
                    'now' => now()->format('Y-m-d H:i:s'),
                    'user.id' => $user->id,
                    'user.email' => $user->email,
                    'user.uuid' => $user->uuid,
                    'user.plan_name' => $user->plan?->name ?? '',
                    'user.expired_at' => $user->expired_at ? date('Y-m-d H:i:s', $user->expired_at) : '',
                    'user.transfer_enable' => (int) ($user->transfer_enable ?? 0),
                    'user.transfer_used' => (int) (($user->u ?? 0) + ($user->d ?? 0)),
                    'user.transfer_left' => (int) (($user->transfer_enable ?? 0) - (($user->u ?? 0) + ($user->d ?? 0))),
                ];

                $templateValue = [
                    'name' => $appName,
                    'url' => $appUrl,
                    'content' => $content,
                    'vars' => $vars,
                    'content_mode' => 'text',
                ];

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

    public function ban(Request $request)
    {
        $scopeInfo = $this->resolveBulkWriteScope($request);
        $scope = $scopeInfo['scope'];
        $userIds = $scopeInfo['user_ids'];

        if ($scope === 'selected') {
            if (empty($userIds)) {
                return $this->fail([422, 'user_ids不能为空']);
            }
        }



        $builder = User::query()->orderBy('id', 'desc');

        if ($scope === 'filtered') {
            // filtered: keep current semantics
            $this->applyFiltersAndSorts($request, $builder);
        } elseif ($scope === 'selected') {
            $builder->whereIn('id', $userIds);
        } // all: ignore filter/sort

        $affectedUsers = collect();

        try {
            DB::transaction(function () use ($builder, &$affectedUsers): void {
                $affectedUsers = (clone $builder)->reorder()->lockForUpdate()->get(['id', 'group_id']);
                $ids = $affectedUsers->pluck('id');
                foreach ($ids->chunk(500) as $chunk) {
                    User::whereKey($chunk->all())->update(['banned' => 1]);
                    \Laravel\Sanctum\PersonalAccessToken::where('tokenable_type', (new User())->getMorphClass())
                        ->whereIn('tokenable_id', $chunk)->delete();
                }
            });
        } catch (\Exception $e) {
            Log::error($e);
            return $this->fail([500, '处理失败']);
        }

        foreach ($affectedUsers->groupBy('group_id') as $groupId => $users) {
            if (!$groupId) {
                continue;
            }
            NodeSyncService::notifyUsersRemovedFromGroup($users->pluck('id')->all(), (int) $groupId);
        }

        return $this->success(true);
    }

    // Delete user and related data.
    public function destroy(Request $request)
    {
        $request->validate([
            'id' => 'required|exists:App\Models\User,id'
        ], [
            'id.required' => '用户ID不能为空',
            'id.exists' => '用户不存在'
        ]);
        $user = User::find($request->input('id'));
        HookManager::call('admin.user.destroy.before', [
            'user' => $user,
            'request' => $request,
        ]);

        try {
            DB::beginTransaction();
            $user->orders()->delete();
            $user->codes()->delete();
            $user->stat()->delete();
            $user->tickets()->delete();
            $user->delete();
            DB::commit();

            HookManager::call('admin.user.destroy.after', [
                'user' => $user,
                'request' => $request,
            ]);

            return $this->success(true);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error($e);
            return $this->fail([500, '删除失败']);
        }
    }
}
