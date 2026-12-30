<?php

namespace App\Services;

use App\Models\Plan;
use App\Models\Order;
use App\Models\User;
use App\Exceptions\ApiException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class PlanService
{
    public const TW_REMARK_PREFIX = 'TW';

    public Plan $plan;

    public function __construct(Plan $plan)
    {
        $this->plan = $plan;
    }

    /**
     * 業務判斷：是否 TW 用戶（依備註 TW 或 TW-* 前綴判定）
     */
    public static function isTWUser(?User $user): bool
    {
        if (!$user || !$user->remarks) {
            return false;
        }

        $remark = strtoupper(trim($user->remarks));

        return $remark === self::TW_REMARK_PREFIX || str_starts_with($remark, self::TW_REMARK_PREFIX . '-');
    }

    /**
     * 判斷是否為有效訂閱中的同方案續訂／重置流量
     */
    public static function isActiveSamePlanRenewal(Plan $plan, User $user): bool
    {
        return $user->plan_id !== null
            && (int) $user->plan_id === (int) $plan->id
            && ($user->expired_at === null || $user->expired_at > time());
    }

    /**
     * 判斷用戶是否符合該方案的 TW / CN 分區資格
     * 僅有效訂閱中的同方案續訂／重置流量放行，其餘嚴格比對 plan.tw 與用戶備註
     */
    public static function isPlanRegionAllowed(Plan $plan, User $user): bool
    {
        if (self::isActiveSamePlanRenewal($plan, $user)) {
            return true;
        }

        return (int) $plan->tw === (self::isTWUser($user) ? 1 : 0);
    }

    /**
     * 正規化 Host（去除前後空白、協定、port、路徑與 IPv6 方括號並轉小寫）
     */
    public static function normalizeHost(?string $raw): string
    {
        $rawHost = trim((string) $raw);
        if ($rawHost === '') {
            return '';
        }

        if (str_contains($rawHost, '://')) {
            return strtolower(trim((string) (parse_url($rawHost, PHP_URL_HOST) ?? ''), '[]'));
        }

        $hostPart = explode('/', explode('?', explode('#', $rawHost, 2)[0], 2)[0], 2)[0];
        if (str_starts_with($hostPart, '[')) {
            return strtolower(trim((string) (parse_url('http://' . $hostPart, PHP_URL_HOST) ?? ''), '[]'));
        }

        return strtolower(explode(':', $hostPart, 2)[0]);
    }

    /**
     * 解析指定語系的前端基礎網址（去除尾斜線）
     */
    public static function getFrontendUrl(bool $isTW): string
    {
        $primaryKey = $isTW ? 'frontend_url_tw' : 'frontend_url_cn';
        $candidates = [
            admin_setting($primaryKey),
            admin_setting('app_url'),
            config('v2board.app_url'),
            config('app.url'),
        ];

        foreach ($candidates as $candidate) {
            $url = rtrim(trim((string) $candidate), '/');
            if ($url !== '') {
                return $url;
            }
        }

        return '';
    }

    /**
     * 判斷請求 Host 是否屬於 TW 網域（連動後台雙前端網域設定）
     */
    public static function isTWHost(?string $requestHost = null): bool
    {
        $host = self::normalizeHost($requestHost ?? request()?->getHost());
        if ($host === '') {
            return false;
        }

        $twHost = self::normalizeHost((string) admin_setting('frontend_url_tw', ''));
        $cnHost = self::normalizeHost((string) admin_setting('frontend_url_cn', ''));

        if ($twHost !== '' && $host === $twHost) {
            return true;
        }

        if ($cnHost !== '' && $host === $cnHost) {
            return false;
        }

        if ($twHost === '') {
            $fallbackUrl = (string) (
                admin_setting('app_url')
                ?: config('v2board.app_url')
                ?: ''
            );
            $configHost = self::normalizeHost($fallbackUrl);
            if ($configHost !== '' && $host === $configHost) {
                return true;
            }
        }

        return str_starts_with($host, 'tw.');
    }

    /**
     * 判斷 HTTP 請求來源是否屬於 TW 前端網域
     * 支援前後端分離（CORS Origin / Referer）與同源／反代（Host）架構
     */
    public static function isTWRequest(?\Illuminate\Http\Request $request = null): bool
    {
        $request ??= request();
        if (!$request) {
            return false;
        }

        $candidates = array_values(array_unique(array_filter([
            self::normalizeHost($request->headers->get('Origin')),
            self::normalizeHost($request->headers->get('Referer')),
            self::normalizeHost($request->getHost()),
        ], static fn (string $host): bool => $host !== '')));

        if ($candidates === []) {
            return false;
        }

        $twHost = self::normalizeHost((string) admin_setting('frontend_url_tw', ''));
        $cnHost = self::normalizeHost((string) admin_setting('frontend_url_cn', ''));

        foreach ($candidates as $host) {
            if ($twHost !== '' && $host === $twHost) {
                return true;
            }
            if ($cnHost !== '' && $host === $cnHost) {
                return false;
            }
        }

        return self::isTWHost($candidates[0]);
    }

    /**
     * 获取所有可销售的订阅计划列表
     * 条件：show 和 sell 为 true，且容量充足
     *
     * @return Collection
     */
    public function getAvailablePlans(): Collection
    {
        $plans = Plan::where('show', true)
            ->where('sell', true)
            ->orderBy('sort')
            ->get();
        $limitedIds = $plans->where('capacity_limit', '>', 0)->modelKeys();
        $counts = [];
        if ($limitedIds !== []) {
            $active = $this->activeSeatUsers(time())->whereIntegerInRaw('plan_id', $limitedIds)
                ->select('plan_id', 'id as user_id');
            $reserved = $this->reservationOrders()->whereIntegerInRaw('plan_id', $limitedIds)
                ->select('plan_id', 'user_id');
            $counts = DB::query()->fromSub($active->union($reserved), 'occupied')->groupBy('plan_id')
                ->selectRaw('plan_id, COUNT(*) AS seat_count')->pluck('seat_count', 'plan_id')->all();
        }
        return $plans->filter(function (Plan $plan) use ($counts) {
            $remaining = $plan->capacity_limit === null ? null : max(0, $plan->capacity_limit - ($counts[$plan->id] ?? 0));
            $plan->setAttribute('remaining_capacity', $remaining)->syncOriginalAttribute('remaining_capacity');
            return $remaining !== 0;
        });
    }

    /**
     * 获取指定订阅计划的可用状态
     * 条件：renew 和 sell 为 true
     *
     * @param int $planId
     * @return Plan|null
     */
    public function getAvailablePlan(int $planId): ?Plan
    {
        return Plan::where('id', $planId)
            ->where('sell', true)
            ->where('renew', true)
            ->first();
    }

    /**
     * 检查指定计划是否可用于指定用户
     * 
     * @param Plan $plan
     * @param User $user
     * @return bool
     */
    public function isPlanAvailableForUser(Plan $plan, User $user): bool
    {
        $renewal = (int) $user->plan_id === $plan->id;
        if ($renewal ? !$plan->renew : (!$plan->show || !$plan->sell)) {
            return false;
        }

        $now = time();
        return $this->loadRemainingCapacity($plan, $now) !== 0
            || ($renewal && $this->occupiesSeat($plan, $user, $now));
    }

    public function purchasePricesForUser(Plan $plan, User $user): ?array
    {
        $prices = $plan->prices ?? [];
        $canReset = self::canPurchaseReset($plan, $user);
        if ($this->isPlanAvailableForUser($plan, $user)) {
            return $canReset ? $prices : Arr::except($prices, Plan::PERIOD_RESET_TRAFFIC);
        }
        if ($canReset) {
            $this->loadRemainingCapacity($plan);
            return Arr::only($prices, Plan::PERIOD_RESET_TRAFFIC);
        }
        return null;
    }

    public static function canPurchaseReset(Plan $plan, User $user): bool
    {
        return (int) $user->plan_id === $plan->id
            && Plan::isSalePrice(Plan::PERIOD_RESET_TRAFFIC, $plan->prices[Plan::PERIOD_RESET_TRAFFIC] ?? null)
            && app(UserService::class)->isAvailable($user);
    }

    // Purchase views serialize this count. Order and gift resources do not need an inventory query.
    private function loadRemainingCapacity(Plan $plan, ?int $now = null): ?int
    {
        $remaining = $this->remainingCapacity($plan, null, $now);
        $plan->setAttribute('remaining_capacity', $remaining)->syncOriginalAttribute('remaining_capacity');
        return $remaining;
    }

    public function validatePurchase(User $user, string $period): void
    {
        if (!$this->plan) {
            throw new ApiException(__('Subscription plan does not exist'));
        }

        if (!self::isPlanRegionAllowed($this->plan, $user)) {
            throw new ApiException(__('Subscription plan does not exist'));
        }

        // 转换周期格式为新版格式
        $periodKey = self::getPeriodKey($period);
        $price = $this->plan->prices[$periodKey] ?? null;

        if (!Plan::isSalePrice($periodKey, $price)) {
            throw new ApiException(__('This payment period cannot be purchased, please choose another period'));
        }

        if ($periodKey === Plan::PERIOD_RESET_TRAFFIC) {
            $this->validateResetTrafficPurchase($user);
            return;
        }

        $this->validateSeat($user, $periodKey);

        $this->validatePlanAvailability($user);
    }

    /**
     * 智能转换周期格式为新版格式
     * 如果是新版格式直接返回，如果是旧版格式则转换为新版格式
     *
     * @param string $period
     * @return string
     */
    public static function getPeriodKey(string $period): string
    {
        // 如果是新版格式直接返回
        if (in_array($period, self::getNewPeriods())) {
            return $period;
        }

        // 如果是旧版格式则转换为新版格式
        return Plan::LEGACY_PERIOD_MAPPING[$period] ?? $period;
    }
    /**
     * 只能转换周期格式为旧版本
     */
    public static function convertToLegacyPeriod(string $period): string
    {
        $flippedMapping = array_flip(Plan::LEGACY_PERIOD_MAPPING);
        return $flippedMapping[$period] ?? $period;
    }

    /**
     * 获取所有支持的新版周期格式
     *
     * @return array
     */
    public static function getNewPeriods(): array
    {
        return array_values(Plan::LEGACY_PERIOD_MAPPING);
    }

    /**
     * 获取旧版周期格式
     *
     * @param string $period
     * @return string
     */
    public static function getLegacyPeriod(string $period): string
    {
        $flipped = array_flip(Plan::LEGACY_PERIOD_MAPPING);
        return $flipped[$period] ?? $period;
    }

    protected function validateResetTrafficPurchase(User $user): void
    {
        if (!self::canPurchaseReset($this->plan, $user)) {
            throw new ApiException(__('Subscription has expired or no active subscription, unable to purchase Data Reset Package'));
        }
    }

    protected function validatePlanAvailability(User $user): void
    {
        if ($user->plan_id !== $this->plan->id && (!$this->plan->show || !$this->plan->sell)) {
            throw new ApiException(__('This subscription has been sold out, please choose another subscription'));
        }

        if (!$this->plan->renew && $user->plan_id == $this->plan->id) {
            throw new ApiException(__('This subscription cannot be renewed, please change to another subscription'));
        }

        if (!$this->plan->show && $this->plan->renew && !app(UserService::class)->isAvailable($user)) {
            throw new ApiException(__('This subscription has expired, please change to another subscription'));
        }
    }

    // Limited sales serialize on the plan. Unlimited plans retain shared-lock concurrency.
    public static function lockForSale(Plan $snapshot): Plan
    {
        return self::lockForAllocation($snapshot->id, $snapshot)
            ?? throw (new ModelNotFoundException())->setModel(Plan::class, [$snapshot->id]);
    }

    public static function lockForAllocation(int $id, ?Plan $snapshot = null): ?Plan
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            // SQLite ignores FOR UPDATE. Acquire its writer lock before the transaction's first
            // read so a competing WAL checkout waits instead of upgrading a stale snapshot.
            DB::table((new Plan())->getTable())->where('id', $id)->whereNotNull('capacity_limit')
                ->update(['capacity_limit' => DB::raw('capacity_limit')]);
            return Plan::find($id);
        }
        $snapshot ??= Plan::query()->useWritePdo()->find($id);
        if (!$snapshot) {
            return null;
        }
        if ($snapshot->capacity_limit === null) {
            $plan = Plan::sharedLock()->find($id);
            if ($plan?->capacity_limit === null) {
                return $plan;
            }
        }
        return Plan::lockForUpdate()->find($id);
    }

    public static function validateCheckoutCapacity(Order $order): void
    {
        $plan = Plan::sharedLock()->findOrFail($order->plan_id);
        if ($plan->capacity_limit === null || self::getPeriodKey($order->period) === Plan::PERIOD_RESET_TRAFFIC) {
            return;
        }
        $user = User::sharedLock()->findOrFail($order->user_id);
        (new self($plan))->validateSeat($user, $order->period, $order);
    }

    public function validateSeat(User $user, string $period, ?Order $order = null): void
    {
        if (self::getPeriodKey($period) !== Plan::PERIOD_RESET_TRAFFIC && !$this->canHoldSeat($user, $order)) {
            throw new ApiException(__('Current product is sold out'));
        }
    }

    public function canHoldSeat(User $user, ?Order $order = null): bool
    {
        $now = time();
        return $this->occupiesSeat($this->plan, $user, $now) || $this->hasCapacity($this->plan, $order, $now);
    }

    // The caller holds the plan lock until the grant and user save commit.
    public function canGrantSeat(User $user): bool
    {
        $now = time();
        if ($this->plan->capacity_limit === null || $this->occupiesSeat($this->plan, $user, $now)) {
            return true;
        }
        $reservation = $user->exists ? $this->reservationOrders()->where('plan_id', $this->plan->id)->where('user_id', $user->id)
            ->orderBy('id')->sharedLock()->first(['id', 'user_id']) : null;
        return $this->remainingCapacity($this->plan, $reservation, $now, true) !== 0;
    }

    private function occupiesSeat(Plan $plan, User $user, int $now): bool
    {
        return (int) $user->plan_id === (int) $plan->id && ($user->expired_at === null || $user->expired_at >= $now);
    }

    public function hasCapacity(Plan $plan, ?Order $order = null, ?int $now = null): bool
    {
        return $this->remainingCapacity($plan, $order, $now) !== 0;
    }

    private function reservationOrders(): Builder
    {
        return Order::whereIn('status', [Order::STATUS_PENDING, Order::STATUS_PROCESSING])
            ->whereNotIn('period', [Plan::PERIOD_RESET_TRAFFIC, 'reset_price']);
    }

    private function activeSeatUsers(int $now): Builder
    {
        return User::where(fn ($query) => $query->where('expired_at', '>=', $now)->orWhereNull('expired_at'));
    }

    private function remainingCapacity(Plan $plan, ?Order $order, ?int $now, bool $currentRead = false): ?int
    {
        if ($plan->capacity_limit === null) {
            return null;
        }
        if ($plan->capacity_limit <= 0) {
            return 0;
        }

        $now ??= time();
        $active = $this->activeSeatUsers($now)->where('plan_id', $plan->id)->select('id');
        // An uncompleted subscription order is its owner's reservation. UNION counts renewals once.
        $reserved = $this->reservationOrders()->where('plan_id', $plan->id)->select('user_id');
        if ($order !== null) {
            // Existing sales can exceed the cap after an upgrade or an administrator lowers it.
            $reserved->where('id', '<', $order->id)->where('user_id', '!=', $order->user_id);
        }
        if (($currentRead || DB::transactionLevel() > 1) && DB::connection()->getDriverName() === 'mysql') {
            // The caller may already have a repeatable-read snapshot predating the plan lock.
            // Lock the source rows inside each UNION arm to count current committed reservations.
            $active->sharedLock();
            $reserved->sharedLock();
        }
        $occupied = DB::query()->fromSub($active->union($reserved), 'occupied')->count();
        return max(0, $plan->capacity_limit - $occupied);
    }

    public function getAvailablePeriods(Plan $plan): array
    {
        return array_filter(
            $plan->getActivePeriods(),
            fn($period) => isset($plan->prices[$period]) && $plan->prices[$period] > 0
        );
    }

    public function canResetTraffic(Plan $plan): bool
    {
        return $plan->reset_traffic_method !== Plan::RESET_TRAFFIC_NEVER
            && $plan->getResetTrafficPrice() > 0;
    }
}
