<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\MailService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SendEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;
    protected $params;

    public $tries = 3;
    public $timeout = 10;
    /**
     * Create a new job instance.
     *
     * @return void
     */
    public function __construct($params, $queue = 'send_email')
    {
        $this->onQueue($queue);
        $this->params = $params;
    }

    /**
     * Execute the job.
     *
     * @return void
     */
    public function handle()
    {
        if (isset($this->params['email']) && is_string($this->params['email'])) {
            $normalizedEmail = User::normalizeEmail($this->params['email']);
            $isBanned = DB::table('v2_user')
                ->where('email', $normalizedEmail)
                ->where('banned', 1)
                ->exists();

            if ($isBanned) {
                Log::info('Skipped email job for banned user');
                return;
            }
        }

        $mailLog = MailService::sendEmail($this->params);
        if (!empty($mailLog['error'])) {
            $this->release(); //发送失败将触发重试
        }
    }
}
