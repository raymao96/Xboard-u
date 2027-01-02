<?php

namespace App\Console\Commands;

use App\Services\TrafficBatchReceiver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class PruneTrafficBatches extends Command
{
    protected $signature = 'traffic:prune-batches {--days=30 : 保留已完成流量批次收據的天數}';

    protected $description = '清理超過指定天數且已完成的流量批次收據（含 client 與 legacy）';

    public function handle(): int
    {
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 36500],
        ]);
        if ($days === false) {
            $this->error('參數 --days 必須為 1 至 36500 之間的整數。');
            return self::INVALID;
        }

        if (!Schema::hasTable('v2_traffic_batches') || !Schema::hasColumn('v2_traffic_batches', 'source')) {
            return self::SUCCESS;
        }

        $cutoff = now()->subDays($days)->timestamp;
        $deletedTotal = 0;

        foreach ([TrafficBatchReceiver::SOURCE_CLIENT, TrafficBatchReceiver::SOURCE_LEGACY] as $source) {
            $eligible = DB::table('v2_traffic_batches')
                ->where('source', $source)
                ->whereNotNull('completed_at')
                ->where('completed_at', '<', $cutoff)
                ->whereNotExists(function ($query) {
                    $query->selectRaw('1')
                        ->from('v2_traffic_batch_tasks')
                        ->whereColumn('receipt_id', 'v2_traffic_batches.id');
                });

            $lastId = (clone $eligible)->max('id');
            if ($lastId === null) {
                continue;
            }

            (clone $eligible)
                ->where('id', '<=', $lastId)
                ->select('id')
                ->chunkById(500, function ($rows) use ($eligible, &$deletedTotal) {
                    $ids = $rows->pluck('id')->all();
                    if ($ids !== []) {
                        $deletedTotal += (clone $eligible)->whereIntegerInRaw('id', $ids)->delete();
                    }
                });
        }

        $this->info("已清理 {$deletedTotal} 筆超過 {$days} 天且已完成的流量批次收據。");

        return self::SUCCESS;
    }
}
