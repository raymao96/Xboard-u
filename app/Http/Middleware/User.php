<?php

namespace App\Http\Middleware;

use App\Exceptions\ApiException;
use Auth;
use Closure;

class User
{
    /**
     * Handle an incoming request.
     *
     * @param \Illuminate\Http\Request $request
     * @param \Closure $next
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        $user = Auth::guard('sanctum')->user();
        if (!$user || $user->banned) {
            throw new ApiException(__('Not logged in or login has expired'), 403);
        }
        return $next($request);
    }
}
