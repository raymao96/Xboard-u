<?php

namespace App\Jobs;

use App\Models\StatUser;
use App\Models\StatUserServer;
use App\Support\TrafficBatch;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;

class StatUserJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    protected array $data;
    protected array $server;
    protected string $protocol;
    protected string $recordType;
    protected ?int $recordAt = null;
    public $tries = 3;
    public $timeout = 60;
    public $maxExceptions = 3;

    public function backoff(): array { return [1, 5, 10]; }

    public function __construct(array $server, array $data, string $protocol, string $recordType = 'd', ?int $recordAt = null)
    {
        $this->onQueue('stat');
        $this->data = $data;
        $this->server = $server;
        $this->protocol = $protocol;
        $this->recordType = $recordType;
        $this->recordAt = $recordAt ?? ($recordType === 'm' ? strtotime(date('Y-m-01')) : strtotime(date('Y-m-d')));
    }

    public function handle(): void
    {
        $recordAt = $this->recordAt ?? ($this->recordType === 'm' ? strtotime(date('Y-m-01')) : strtotime(date('Y-m-d')));
        $now = time();
        $rows = [];
        $serverRows = [];
        $serverId = $this->server['id'] ?? null;
        $serverRateKey = number_format($this->server['rate'], 2, '.', '');
        $multiply = TrafficBatch::byteMultiplier($this->server['rate'], dailyStat: true);
        foreach ($this->data as $uid => $v) {
            $u = $multiply($v[0]);
            $d = $multiply($v[1]);
            $rows[] = ['user_id' => (int) $uid, 'server_rate' => $this->server['rate'],
                'record_at' => $recordAt, 'record_type' => $this->recordType,
                'u' => $u, 'd' => $d,
                'created_at' => $now, 'updated_at' => $now];
            if ($serverId !== null) {
                $serverRows[] = ['user_id' => (int) $uid, 'server_id' => (int) $serverId,
                    'server_rate' => $serverRateKey, 'record_at' => $recordAt, 'record_type' => $this->recordType,
                    'u' => $u, 'd' => $d, 'created_at' => $now, 'updated_at' => $now];
            }
        }
        usort($rows, fn ($a, $b) => $a['user_id'] <=> $b['user_id']);
        usort($serverRows, fn ($a, $b) => $a['user_id'] <=> $b['user_id']);
        DB::transaction(function () use ($rows, $serverRows, $serverId, $serverRateKey, $recordAt, $now) {
            $driver = DB::connection()->getDriverName();
            if ($driver === 'sqlite') {
                // Older SQLite deployments have no unique stat-user index.
                // Preserve that schema and serialize the read/increment/insert.
                foreach (array_chunk($rows, 100) as $chunk) {
                    $existing = StatUser::whereIn('user_id', array_column($chunk, 'user_id'))
                        ->where('server_rate', $this->server['rate'])->where('record_at', $recordAt)
                        ->where('record_type', $this->recordType)->orderBy('id')->get()
                        ->groupBy('user_id')->map->first();
                    $increments = $insert = [];
                    foreach ($chunk as $row) {
                        if (isset($existing[$row['user_id']])) {
                            $increments[$existing[$row['user_id']]->id] = [$row['u'], $row['d']];
                        } else { $insert[] = $row; }
                    }
                    TrafficBatch::increment((new StatUser())->getTable(), $increments, ['updated_at' => $now]);
                    if ($insert !== []) StatUser::insert($insert);
                }
                foreach (array_chunk($serverRows, 100) as $chunk) {
                    $existing = StatUserServer::whereIn('user_id', array_column($chunk, 'user_id'))
                        ->where('server_id', (int) $serverId)
                        ->where('server_rate', $serverRateKey)->where('record_at', $recordAt)
                        ->where('record_type', $this->recordType)->orderBy('id')->get()
                        ->groupBy('user_id')->map->first();
                    $increments = $insert = [];
                    foreach ($chunk as $row) {
                        if (isset($existing[$row['user_id']])) {
                            $increments[$existing[$row['user_id']]->id] = [$row['u'], $row['d']];
                        } else { $insert[] = $row; }
                    }
                    TrafficBatch::increment((new StatUserServer())->getTable(), $increments, ['updated_at' => $now]);
                    if ($insert !== []) StatUserServer::insert($insert);
                }
                return;
            }
            $pgsql = $driver === 'pgsql';
            $table = DB::connection()->getQueryGrammar()->wrapTable((new StatUser())->getTable());
            foreach (array_chunk($rows, 500) as $chunk) {
                StatUser::upsert($chunk,
                    $pgsql ? ['user_id', 'server_rate', 'record_at'] : ['user_id', 'server_rate', 'record_at', 'record_type'],
                    ['u' => DB::raw($pgsql ? "{$table}.u + EXCLUDED.u" : 'u + VALUES(u)'),
                     'd' => DB::raw($pgsql ? "{$table}.d + EXCLUDED.d" : 'd + VALUES(d)'), 'updated_at' => $now]);
            }
            $serverTable = DB::connection()->getQueryGrammar()->wrapTable((new StatUserServer())->getTable());
            foreach (array_chunk($serverRows, 500) as $chunk) {
                StatUserServer::upsert($chunk,
                    ['user_id', 'server_id', 'server_rate', 'record_at', 'record_type'],
                    ['u' => DB::raw($pgsql ? "{$serverTable}.u + EXCLUDED.u" : 'u + VALUES(u)'),
                     'd' => DB::raw($pgsql ? "{$serverTable}.d + EXCLUDED.d" : 'd + VALUES(d)'), 'updated_at' => $now]);
            }
        }, 3);
    }
}
