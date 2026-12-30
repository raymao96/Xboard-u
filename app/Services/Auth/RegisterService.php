<?php

namespace App\Services\Auth;

use App\Exceptions\ApiException;
use App\Models\InviteCode;
use App\Models\User;
use App\Models\UserLoginLog;
use App\Services\CaptchaService;
use App\Services\Plugin\HookManager;
use App\Services\UserService;
use App\Utils\CacheKey;
use App\Utils\Dict;
use App\Utils\Helper;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class RegisterService
{
    /**
     * 验证用户注册请求
     *
     * @param Request $request 请求对象
     * @return array [是否通过, 错误消息]
     */
    public function validateRegister(Request $request): array
    {
        $emailIdentity = User::normalizeEmail((string) $request->input('email'));

        // 检查IP注册限制
        if ((int) admin_setting('register_limit_by_ip_enable', 0)) {
            $registerCountByIP = Cache::get(CacheKey::get('REGISTER_IP_RATE_LIMIT', $request->ip())) ?? 0;
            if ((int) $registerCountByIP >= (int) admin_setting('register_limit_count', 3)) {
                return [
                    false,
                    [
                        429,
                        __('Register frequently, please try again after :minute minute', [
                            'minute' => admin_setting('register_limit_expire', 60)
                        ])
                    ]
                ];
            }
        }

        // 检查验证码
        $captchaService = app(CaptchaService::class);
        [$captchaValid, $captchaError] = $captchaService->verify($request);
        if (!$captchaValid) {
            return [false, $captchaError];
        }

        // 检查邮箱白名单
        if ((int) admin_setting('email_whitelist_enable', 0)) {
            if (
                !Helper::emailSuffixVerify(
                    $request->input('email'),
                    admin_setting('email_whitelist_suffix', Dict::EMAIL_WHITELIST_SUFFIX_DEFAULT)
                )
            ) {
                return [false, [400, __('Email suffix is not in the Whitelist')]];
            }
        }

        // 检查Gmail限制
        if ((int) admin_setting('email_gmail_limit_enable', 0)) {
            $prefix = explode('@', $request->input('email'))[0];
            if (strpos($prefix, '.') !== false || strpos($prefix, '+') !== false) {
                return [false, [400, __('Gmail alias is not supported')]];
            }
        }

        // 检查是否关闭注册
        if ((int) admin_setting('stop_register', 0)) {
            return [false, [400, __('Registration has closed')]];
        }

        // 检查邀请码要求
        if ((int) admin_setting('invite_force', 0)) {
            if (empty($request->input('invite_code'))) {
                return [false, [422, __('You must use the invitation code to register')]];
            }
        }

        // 检查邮箱验证
        if ((int) admin_setting('email_verify', 0)) {
            $emailCode = $request->input('email_code');
            if (!is_scalar($emailCode) || !preg_match('/^\d{6}$/', (string) $emailCode)) {
                return [false, [422, __('Email verification code cannot be empty')]];
            }

            $attemptKey = CacheKey::get('EMAIL_VERIFY_CODE', $emailIdentity) . ':register';
            if (!AttemptBudget::reserve($attemptKey, 3, 300)) {
                return [false, [429, __('Sending frequently, please try again later')]];
            }
            if (!EmailChallenge::matches($emailIdentity, 'register', (string) $emailCode)) {
                return [false, [400, __('Incorrect email verification code')]];
            }
            AttemptBudget::release($attemptKey);
        }

        // 检查邮箱是否存在
        $exist = User::byEmail($emailIdentity)->first();
        if ($exist) {
            return [false, [400201, __('Email already exists')]];
        }

        return [true, null];
    }

    /**
     * 处理邀请码
     *
     * @param string $inviteCode 邀请码
     * @return int|null 邀请人ID
     */
    public function handleInviteCode(string $inviteCode): int|null
    {
        $invite = $this->findInviteCode($inviteCode);
        if ($invite && !(int) admin_setting('invite_never_expire', 0)) {
            $this->claimInviteCode($invite);
        }
        return $invite?->user_id;
    }

    private function findInviteCode(string $inviteCode): ?InviteCode
    {
        $invite = InviteCode::where('code', $inviteCode)
            ->useWritePdo()
            ->orderBy('id')
            ->first();

        if ($invite?->status || (!$invite && (int) admin_setting('invite_force', 0))) {
            throw new ApiException(__('Invalid invitation code'));
        }
        return $invite;
    }

    private function claimInviteCode(InviteCode $invite): void
    {
        $claimed = InviteCode::whereKey($invite->id)
            ->where('status', InviteCode::STATUS_UNUSED)
            ->update(['status' => InviteCode::STATUS_USED]);
        if (!$claimed) {
            throw new ApiException(__('Invalid invitation code'));
        }
    }

    private function createInvitedUser(UserService $userService, array $data, string $inviteCode): ?User
    {
        $invite = $this->findInviteCode($inviteCode);
        $data['invite_user_id'] = $invite?->user_id;
        if (!$invite || (int) admin_setting('invite_never_expire', 0)) {
            return $userService->createAndSaveUser($data);
        }

        // Make the guarded update the first statement so SQLite can wait for a competing writer.
        return DB::transaction(function () use ($userService, $data, $invite) {
            $this->claimInviteCode($invite);
            return $userService->createAndSaveUser($data) ?? throw new ApiException(__('Register failed'), 500);
        }, 3);
    }

    /**
     * 注册用户
     *
     * @param Request $request 请求对象
     * @return array [成功状态, 用户对象或错误信息]
     */
    public function register(Request $request): array
    {
        // 验证注册数据
        [$valid, $error] = $this->validateRegister($request);
        if (!$valid) {
            return [false, $error];
        }

        HookManager::call('user.register.before', $request);

        $email = User::normalizeEmail((string) $request->input('email'));
        $inviteCode = $request->input('invite_code');
        $data = [
            'email' => $email,
            'password' => $request->input('password'),
            'host' => $request->getHost(),
        ];

        // 创建用户
        $userService = app(UserService::class);
        // The unique index is the final guard against concurrent registrations.
        try {
            $user = $inviteCode
                ? $this->createInvitedUser($userService, $data, $inviteCode)
                : $userService->createAndSaveUser($data);
            if (!$user) {
                return [false, [500, __('Register failed')]];
            }
        } catch (UniqueConstraintViolationException $exception) {
            if (User::byEmail($email)->exists()) {
                return [false, [400201, __('Email already exists')]];
            }

            throw $exception;
        }

        HookManager::call('user.register.after', $user);

        // 清除邮箱验证码
        if ((int) admin_setting('email_verify', 0)) {
            Cache::forget(CacheKey::get('EMAIL_VERIFY_CODE', $email));
        }

        // 更新最近登录时间
        $user->last_login_at = time();
        $user->save();

        UserLoginLog::record($user->id, $request, UserLoginLog::TYPE_REGISTER);

        // 更新IP注册计数
        if ((int) admin_setting('register_limit_by_ip_enable', 0)) {
            $registerCountByIP = Cache::get(CacheKey::get('REGISTER_IP_RATE_LIMIT', $request->ip())) ?? 0;
            Cache::put(
                CacheKey::get('REGISTER_IP_RATE_LIMIT', $request->ip()),
                (int) $registerCountByIP + 1,
                (int) admin_setting('register_limit_expire', 60) * 60
            );
        }

        return [true, $user];
    }
}
