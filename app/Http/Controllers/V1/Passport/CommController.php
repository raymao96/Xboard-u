<?php

namespace App\Http\Controllers\V1\Passport;

use App\Http\Controllers\Controller;
use App\Http\Requests\Passport\CommSendEmailVerify;
use App\Jobs\SendEmailJob;
use App\Models\InviteCode;
use App\Models\User;
use App\Services\CaptchaService;
use App\Services\PlanService;
use App\Utils\CacheKey;
use App\Utils\Helper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class CommController extends Controller
{

    public function sendEmailVerify(CommSendEmailVerify $request)
    {
                // 验证人机验证码
        $captchaService = app(CaptchaService::class);
        [$captchaValid, $captchaError] = $captchaService->verify($request);
        if (!$captchaValid) {
            return $this->fail($captchaError);
        }

        $inputEmail = $request->input('email');
        $email = User::normalizeEmail($inputEmail);

        $registered = User::byEmail($email)->exists();

        // 检查白名单后缀限制
        if ((int) admin_setting('email_whitelist_enable', 0)) {
            if (!$registered) {
                if (!Helper::emailSuffixVerify($inputEmail, Helper::getEmailSuffix())) {
                    return $this->fail([400, __('Email suffix is not in whitelist')]);
                }
            }
        }

        if (!Cache::add(CacheKey::get('LAST_SEND_EMAIL_VERIFY_TIMESTAMP', $email), time(), 60)) {
            return $this->fail([400, __('Email verification code has been sent, please request again later')]);
        }
        $code = random_int(100000, 999999);
        $subject = __('Email verification code');

        SendEmailJob::dispatch([
            'email' => $email,
            'subject' => $subject,
            'template_name' => 'verify',
            'template_value' => [
                'name' => admin_setting('app_name', 'XBoard'),
                'code' => $code,
                'url' => admin_setting('app_url')
            ],
            'from_tw_site' => PlanService::isTWHost($request->getHost()),
        ]);

        Cache::put(CacheKey::get('EMAIL_VERIFY_CODE', $email), [
            'code' => $code, 'purpose' => $registered ? 'reset' : 'register',
        ], 300);
        return $this->success(true);
    }

    public function pv(Request $request)
    {
        $inviteCode = InviteCode::where('code', $request->input('invite_code'))->first();
        if ($inviteCode) {
            $inviteCode->pv = $inviteCode->pv + 1;
            $inviteCode->save();
        }

        return $this->success(true);
    }

}
