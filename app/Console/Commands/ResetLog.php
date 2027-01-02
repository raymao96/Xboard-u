<?php

namespace App\Console\Commands;

use App\Models\AdminAuditLog;
use App\Models\MailLog;
use App\Models\ServerMachineLoadHistory;
use App\Models\StatServer;
use App\Models\StatUser;
use App\Models\StatUserServer;
use App\Models\TrafficResetLog;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ResetLog extends Command
{
    protected $builder;
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'reset:log';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = '清空日志';

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        $now = time();

        $this->deleteInChunks(StatUser::query()->where('record_at', '<', strtotime('-2 month', $now)));
        $this->deleteInChunks(StatUserServer::query()->where('record_at', '<', strtotime('-2 month', $now)));
        $this->deleteInChunks(StatServer::query()->where('record_at', '<', strtotime('-1 year', $now)));
        $this->deleteInChunks(AdminAuditLog::query()->where('created_at', '<', strtotime('-3 month', $now)));
        $this->deleteInChunks(MailLog::query()->where('created_at', '<', $now - (90 * 86400)));

        if (Schema::hasTable('v2_traffic_reset_logs')) {
            $this->deleteInChunks(TrafficResetLog::query()->where('reset_time', '<', now()->subDays(180)));
        }

        if (Schema::hasTable('v2_server_machine_load_history')) {
            $this->deleteInChunks(ServerMachineLoadHistory::query()->where('recorded_at', '<', $now - 86400));
        }

        if (Schema::hasTable('personal_access_tokens')) {
            $tokenCutoff = now()->subDays(30);
            $currentTime = now();
            $this->deleteInChunks(
                DB::table('personal_access_tokens')->where(function ($query) use ($tokenCutoff, $currentTime) {
                    $query->where('last_used_at', '<', $tokenCutoff)
                        ->orWhere(function ($neverUsed) use ($tokenCutoff) {
                            $neverUsed->whereNull('last_used_at')
                                ->where('created_at', '<', $tokenCutoff);
                        })
                        ->orWhere(function ($expired) use ($currentTime) {
                            $expired->whereNotNull('expires_at')
                                ->where('expires_at', '<', $currentTime);
                        });
                })
            );
        }
    }

    private function deleteInChunks(EloquentBuilder|QueryBuilder $query, int $chunkSize = 1000): int
    {
        $lastId = (clone $query)->max('id');
        if ($lastId === null) {
            return 0;
        }

        $deleted = 0;
        (clone $query)
            ->where('id', '<=', $lastId)
            ->select('id')
            ->chunkById($chunkSize, function ($rows) use ($query, &$deleted) {
                $ids = $rows->pluck('id')->all();
                if ($ids !== []) {
                    $deleted += (clone $query)->whereIntegerInRaw('id', $ids)->delete();
                }
            });

        return $deleted;
    }
}
