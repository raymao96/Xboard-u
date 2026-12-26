<?php

namespace App\Http\Middleware;

use App\Services\PlanService;
use Closure;
use Illuminate\Support\Facades\App;

class Language
{
    public function handle($request, Closure $next)
    {
        $locale = null;

        // 1. header（前端/APP 主動指定）
        if ($request->header('content-language')) {
            $locale = $request->header('content-language');
        }

        // 2. user（登入後優先）
        $user = $request->user();
        if (!$locale && $user && $user->remarks) {
            $locale = PlanService::isTWUser($user) ? 'zh-TW' : 'zh-CN';
        }

        // 3. fallback domain（未登入 or 無設定）
        if (!$locale) {
            $locale = PlanService::isTWHost($request->getHost()) ? 'zh-TW' : 'zh-CN';
        }

        App::setLocale($locale);

        return $next($request);
    }
}
