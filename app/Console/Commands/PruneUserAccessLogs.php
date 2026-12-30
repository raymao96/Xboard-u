<?php

namespace App\Console\Commands;

use App\Models\UserLoginLog;
use Illuminate\Console\Command;

class PruneUserAccessLogs extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'logs:prune-user-access {--days=30 : 保留用戶登入日誌的天數}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '清理超過指定天數的用戶登入日誌';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $rawDays = $this->option('days');
        if (!is_numeric($rawDays) || (int) $rawDays < 1) {
            $this->error('參數 --days 必須為大於或等於 1 的整數。');
            return self::INVALID;
        }

        $days = (int) $rawDays;
        $cutoff = time() - ($days * 86400);
        $deletedTotal = 0;

        do {
            $deleted = UserLoginLog::query()
                ->where('created_at', '<', $cutoff)
                ->limit(1000)
                ->delete();
            $deletedTotal += $deleted;
        } while ($deleted === 1000);

        $this->info("已清理 {$deletedTotal} 筆超過 {$days} 天的用戶登入日誌。");

        return self::SUCCESS;
    }
}
