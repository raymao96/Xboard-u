<?php

namespace App\Models;

use App\Support\ClientIp;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * App\Models\Ticket
 *
 * @property int $id
 * @property int $user_id 用户ID
 * @property string $subject 工单主题
 * @property string|null $level 工单等级
 * @property int $status 工单状态
 * @property int|null $reply_status 回复状态
 * @property int|null $last_reply_user_id 最后回复人
 * @property string|null $client_ip
 * @property string|null $client_ip_subnet
 * @property string|null $client_ip_location
 * @property string|null $client_device_summary
 * @property int|null $client_ip_recorded_at
 * @property int $created_at
 * @property int $updated_at
 * 
 * @property-read User $user 关联的用户
 * @property-read \Illuminate\Database\Eloquent\Collection<int, TicketMessage> $messages 关联的工单消息
 */
class Ticket extends Model
{
    protected $table = 'v2_ticket';
    protected $dateFormat = 'U';
    protected $guarded = ['id'];
    protected $hidden = [
        'client_ip',
        'client_ip_subnet',
        'client_ip_location',
        'client_device_summary',
        'client_ip_recorded_at',
    ];
    protected $casts = [
        'created_at' => 'timestamp',
        'updated_at' => 'timestamp',
        'client_ip_recorded_at' => 'integer',
    ];

    /**
     * Safely extract client IP metadata from a user ticket request.
     *
     * @return array<string, mixed>
     */
    public static function captureClientIpAttributes(?Request $request): array
    {
        if (!$request) {
            return [];
        }

        try {
            $ip = ClientIp::resolve($request);
            if ($ip === '') {
                return [];
            }

            $subnet = ClientIp::subnet($ip);
            $location = ClientIp::resolveLocation($ip);
            $rawUa = trim((string) $request->userAgent());
            $deviceSummary = ClientIp::summarizeUserAgent($rawUa);

            return [
                'client_ip' => $ip,
                'client_ip_subnet' => $subnet !== '' ? $subnet : null,
                'client_ip_location' => $location,
                'client_device_summary' => $deviceSummary,
                'client_ip_recorded_at' => time(),
            ];
        } catch (\Throwable $e) {
            Log::warning('Failed to capture ticket client IP', [
                'error' => $e->getMessage(),
            ]);
            return [];
        }
    }

    const STATUS_OPENING = 0;
    const STATUS_CLOSED = 1;
    public static $statusMap = [
        self::STATUS_OPENING => '开启',
        self::STATUS_CLOSED => '关闭'
    ];

    const REPLY_STATUS_WAITING = 0;
    const REPLY_STATUS_REPLIED = 1;

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    public function hiddenUser(): HasOne
    {
        return $this->hasOne(TicketHiddenUser::class, 'user_id', 'user_id');
    }

    // Admin-only filtering: never apply this as a global scope.
    public function scopeAdminVisibility(Builder $query, string $visibility = 'normal'): Builder
    {
        return match ($visibility) {
            'hidden' => $query->whereHas('hiddenUser'),
            'all' => $query,
            default => $query->whereDoesntHave('hiddenUser'),
        };
    }
    
    /**
     * 关联的工单消息
     */
    public function messages(): HasMany
    {
        return $this->hasMany(TicketMessage::class, 'ticket_id', 'id');
    }
    
    // 即将删除
    public function message(): HasMany
    {
        return $this->hasMany(TicketMessage::class, 'ticket_id', 'id');
    }
}
