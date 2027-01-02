<?php

namespace Tests\Feature;

use App\Models\MailLog;
use App\Models\ServerMachine;
use App\Models\ServerMachineLoadHistory;
use App\Models\TrafficResetLog;
use App\Models\User;
use App\Services\TrafficBatchReceiver;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class LogRetentionPruningTest extends TestCase
{
    use RefreshDatabase;

    public function test_prune_traffic_batches_deletes_old_completed_client_and_legacy_receipts_only(): void
    {
        $oldAt = now()->subDays(31)->timestamp;
        $recentAt = now()->subDays(10)->timestamp;

        $insertBatch = static function (string $source, ?int $completedAt, int $receivedAt): int {
            return DB::table('v2_traffic_batches')->insertGetId([
                'server_id' => 1,
                'batch_id' => (string) Str::uuid(),
                'digest' => str_repeat('a', 64),
                'source' => $source,
                'received_at' => $receivedAt,
                'record_at' => $receivedAt,
                'activity_type' => 'vless',
                'protocol' => 'vless',
                'stat_server_id' => 1,
                'rate' => 1,
                'completed_at' => $completedAt,
            ]);
        };

        $oldClient = $insertBatch(TrafficBatchReceiver::SOURCE_CLIENT, $oldAt, $oldAt);
        $oldLegacy = $insertBatch(TrafficBatchReceiver::SOURCE_LEGACY, $oldAt, $oldAt);
        $recentClient = $insertBatch(TrafficBatchReceiver::SOURCE_CLIENT, $recentAt, $recentAt);
        $incompleteClient = $insertBatch(TrafficBatchReceiver::SOURCE_CLIENT, null, $oldAt);
        $withPendingTask = $insertBatch(TrafficBatchReceiver::SOURCE_CLIENT, $oldAt, $oldAt);

        DB::table('v2_traffic_batch_tasks')->insert([
            'receipt_id' => $withPendingTask,
            'kind' => 'usage',
            'available_at' => $oldAt,
        ]);

        $this->artisan('traffic:prune-batches', ['--days' => 30])->assertSuccessful();

        $remaining = DB::table('v2_traffic_batches')->orderBy('id')->pluck('id')->all();
        $this->assertSame([$recentClient, $incompleteClient, $withPendingTask], $remaining);
        $this->assertNotContains($oldClient, $remaining);
        $this->assertNotContains($oldLegacy, $remaining);
    }

    public function test_reset_log_prunes_mail_reset_machine_history_and_idle_tokens(): void
    {
        $now = time();

        $oldMailId = DB::table('v2_mail_log')->insertGetId([
            'email' => 'old@example.com',
            'subject' => 'Old',
            'template_name' => 'notify',
            'created_at' => $now - (95 * 86400),
            'updated_at' => $now - (95 * 86400),
        ]);
        $recentMailId = DB::table('v2_mail_log')->insertGetId([
            'email' => 'recent@example.com',
            'subject' => 'Recent',
            'template_name' => 'notify',
            'created_at' => $now - (10 * 86400),
            'updated_at' => $now - (10 * 86400),
        ]);

        $oldReset = TrafficResetLog::create([
            'user_id' => 1,
            'reset_type' => 'monthly',
            'reset_time' => now()->subDays(185),
            'old_upload' => 10,
            'old_download' => 20,
            'old_total' => 30,
            'new_upload' => 0,
            'new_download' => 0,
            'new_total' => 0,
            'trigger_source' => 'cron',
        ]);
        $recentReset = TrafficResetLog::create([
            'user_id' => 1,
            'reset_type' => 'monthly',
            'reset_time' => now()->subDays(30),
            'old_upload' => 10,
            'old_download' => 20,
            'old_total' => 30,
            'new_upload' => 0,
            'new_download' => 0,
            'new_total' => 0,
            'trigger_source' => 'cron',
        ]);

        $machine = ServerMachine::create([
            'name' => 'Offline Machine',
            'token' => hash('sha256', 'machine-token'),
            'is_active' => false,
        ]);
        $oldHistory = ServerMachineLoadHistory::create([
            'machine_id' => $machine->id,
            'cpu' => 10,
            'mem_total' => 1000,
            'mem_used' => 500,
            'disk_total' => 1000,
            'disk_used' => 500,
            'recorded_at' => $now - (30 * 3600),
        ]);
        $recentHistory = ServerMachineLoadHistory::create([
            'machine_id' => $machine->id,
            'cpu' => 10,
            'mem_total' => 1000,
            'mem_used' => 500,
            'disk_total' => 1000,
            'disk_used' => 500,
            'recorded_at' => $now - 3600,
        ]);

        $insertToken = static function (string $name, ?string $lastUsedAt, ?string $expiresAt, string $createdAt): int {
            return DB::table('personal_access_tokens')->insertGetId([
                'tokenable_type' => User::class,
                'tokenable_id' => 1,
                'name' => $name,
                'token' => hash('sha256', $name . Str::random(16)),
                'abilities' => '["*"]',
                'last_used_at' => $lastUsedAt,
                'expires_at' => $expiresAt,
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
        };

        $idleToken = $insertToken('idle', now()->subDays(31)->toDateTimeString(), null, now()->subDays(60)->toDateTimeString());
        $neverUsedOldToken = $insertToken('never-used-old', null, null, now()->subDays(35)->toDateTimeString());
        $expiredToken = $insertToken('expired', now()->subHour()->toDateTimeString(), now()->subMinute()->toDateTimeString(), now()->subDays(2)->toDateTimeString());
        $activeToken = $insertToken('active', now()->subDays(5)->toDateTimeString(), null, now()->subDays(90)->toDateTimeString());
        $freshUnusedToken = $insertToken('fresh-unused', null, null, now()->subDays(3)->toDateTimeString());

        $this->artisan('reset:log')->assertSuccessful();

        $this->assertFalse(MailLog::whereKey($oldMailId)->exists());
        $this->assertTrue(MailLog::whereKey($recentMailId)->exists());

        $this->assertFalse(TrafficResetLog::whereKey($oldReset->id)->exists());
        $this->assertTrue(TrafficResetLog::whereKey($recentReset->id)->exists());

        $this->assertFalse(ServerMachineLoadHistory::whereKey($oldHistory->id)->exists());
        $this->assertTrue(ServerMachineLoadHistory::whereKey($recentHistory->id)->exists());

        $remainingTokens = DB::table('personal_access_tokens')->orderBy('id')->pluck('id')->all();
        $this->assertSame([$activeToken, $freshUnusedToken], $remainingTokens);
        $this->assertNotContains($idleToken, $remainingTokens);
        $this->assertNotContains($neverUsedOldToken, $remainingTokens);
        $this->assertNotContains($expiredToken, $remainingTokens);
    }

    public function test_schedule_registers_traffic_batch_and_failed_job_pruning(): void
    {
        $events = collect(app(Schedule::class)->events())->map(fn ($event) => (string) $event->command);

        $this->assertTrue($events->contains(fn (string $cmd) => str_contains($cmd, 'traffic:prune-batches') && str_contains($cmd, '--days=30')));
        $this->assertTrue($events->contains(fn (string $cmd) => str_contains($cmd, 'queue:prune-failed') && str_contains($cmd, '--hours=336')));
    }
}
