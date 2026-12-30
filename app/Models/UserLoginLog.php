<?php

namespace App\Models;

use App\Support\ClientIp;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * App\Models\UserLoginLog
 *
 * @property int $id
 * @property int $user_id
 * @property string $ip
 * @property string|null $ip_subnet
 * @property string|null $ip_location
 * @property string|null $user_agent
 * @property string|null $device_summary
 * @property string $login_type
 * @property int $created_at
 */
class UserLoginLog extends Model
{
    public const TYPE_PASSWORD = 'password';
    public const TYPE_QUICK_LOGIN = 'quick_login';
    public const TYPE_REGISTER = 'register';

    protected $table = 'v2_user_login_logs';
    public $timestamps = false;
    protected $guarded = ['id'];
    protected $casts = [
        'id' => 'integer',
        'user_id' => 'integer',
        'created_at' => 'integer',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    /**
     * Safely persist a login/register audit entry without ever interrupting auth flow.
     */
    public static function record(
        int $userId,
        ?Request $request,
        string $loginType = self::TYPE_PASSWORD
    ): void {
        try {
            $ip = ClientIp::resolve($request);
            $subnet = ClientIp::subnet($ip);
            $location = ClientIp::resolveLocation($ip);
            $rawUa = $request ? trim((string) $request->userAgent()) : '';
            $userAgent = $rawUa !== '' ? mb_substr($rawUa, 0, 255, 'UTF-8') : null;
            $deviceSummary = ClientIp::summarizeUserAgent($rawUa);

            static::query()->create([
                'user_id' => $userId,
                'ip' => $ip,
                'ip_subnet' => $subnet !== '' ? $subnet : null,
                'ip_location' => $location,
                'user_agent' => $userAgent,
                'device_summary' => $deviceSummary,
                'login_type' => $loginType,
                'created_at' => time(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to record user login log', [
                'user_id' => $userId,
                'login_type' => $loginType,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
