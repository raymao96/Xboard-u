<?php

namespace Tests\Feature\Admin;

use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\User;
use App\Services\Plugin\HookManager;
use App\Services\ServerService;
use App\WebSocket\NodeWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class BatchNodeGroupsTest extends TestCase
{
    use RefreshDatabase;

    private string $url;
    private array $messages = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->url = '/api/v2/'.hash('crc32b', config('app.key')).'/server/manage/batchUpdate';
        $admin = User::withoutEvents(fn () => User::forceCreate(['email' => 'admin@example.test',
            'password' => 'fixture', 'uuid' => 'admin', 'token' => 'admin', 'is_admin' => true]));
        Sanctum::actingAs($admin);
        foreach ([1, 7, 8, 9] as $id) {
            ServerGroup::forceCreate(['id' => $id, 'name' => "Group $id"]);
        }
        Cache::put(NodeWorker::HEARTBEAT_CACHE_KEY, time(), 60);
        Redis::shouldReceive('publish')->andReturnUsing(function ($channel, $json) {
            $this->messages[] = json_decode($json, true);
            return 1;
        });
    }

    private function node(int $id, ?array $groups): Server
    {
        $node = Server::withoutEvents(fn () => Server::forceCreate(['id' => $id, 'name' => "node $id",
            'group_ids' => $groups, 'host' => 'example.test', 'type' => 'vless',
            'port' => 443, 'server_port' => 443, 'rate' => 1, 'enabled' => true, 'show' => 1]));
        Cache::put("node_ws_alive:$id", true, 60);
        return $node;
    }

    private function batch(string $action, array $groups, array $nodes = [101, 102, 103])
    {
        return $this->postJson($this->url, ['ids' => $nodes, 'group_action' => $action, 'group_ids' => $groups]);
    }

    public function test_heterogeneous_nodes_and_idempotent_retries(): void
    {
        $a = $this->node(101, [1, '9', 1]);
        $b = $this->node(102, [1, '7', 7]);
        $c = $this->node(103, null);
        $other = $this->node(104, []);
        $raw = $b->fresh()->getRawOriginal();
        $this->batch('add', ['007', 7], [103, '101', 102, 101])->assertOk()->assertJsonPath('data', [
            'selected_count' => 3, 'changed_count' => 2, 'unchanged_count' => 1, 'became_empty_count' => 0]);
        $this->assertSame(['1', '9', '7'], $a->fresh()->group_ids);
        $this->assertSame($raw, $b->fresh()->getRawOriginal());
        $this->assertSame(['7'], $c->fresh()->group_ids);
        $this->assertSame([101,101,103,103], array_column($this->messages, 'node_id'));
        $this->assertSame(['sync.config','sync.users','sync.config','sync.users'], array_column($this->messages, 'event'));
        $this->messages = [];
        $this->batch('add', [7])->assertOk()->assertJsonPath('data.changed_count', 0);
        $this->assertSame([], $this->messages);
        $this->batch('remove', [7])->assertOk()->assertJsonPath('data.became_empty_count', 1)->assertJsonPath('data.changed_count', 3);
        $this->assertSame([], $c->fresh()->group_ids);
        $this->assertSame([], ServerService::getAvailableUsers($c->fresh())->all());
        $this->batch('add', [8, 7])->assertOk();
        $this->assertSame(['1', '9', '8', '7'], $a->fresh()->group_ids);
        $this->batch('remove', [8, 7])->assertOk();
        $this->messages = [];
        $this->batch('remove', [8, 7])->assertJsonPath('data.changed_count', 0);
        $this->assertSame([], $this->messages);
        $this->assertSame([], $other->fresh()->group_ids);
    }

    public function test_validation_conflicts_and_authorization_are_atomic(): void
    {
        $n = $this->node(101, [1]);
        $body = ['ids' => [101], 'group_action' => 'add', 'group_ids' => [7]];
        foreach (['enabled' => null, 'show' => 0, 'machine_id' => null] as $key => $value) {
            $this->postJson($this->url, $body + [$key => $value])->assertUnprocessable();
        }
        foreach (['ids', 'group_ids'] as $key) {
            foreach ([[], [false], [0], ['7.1'], [2.5], ['-2'], ['7e0'], ['9999999999999999999999']] as $bad) {
                $this->postJson($this->url, array_replace($body, [$key => $bad]))->assertUnprocessable();
            }
        }
        $this->batch('add', [7], range(1,501))->assertUnprocessable();
        $this->batch('edit', [7])->assertUnprocessable();
        foreach (['group_action', 'group_ids'] as $key) {
            $this->postJson($this->url, array_diff_key($body, [$key => true]))->assertUnprocessable();
        }
        $this->batch('add', [7,99], [101,999])->assertStatus(409)
            ->assertJsonPath('data.missing_node_ids', [999])->assertJsonPath('data.missing_group_ids', [99]);
        Sanctum::actingAs(new User(['is_admin' => false]));
        $this->postJson($this->url, $body)->assertForbidden();
        $this->assertSame([1], $n->fresh()->group_ids);
        $this->assertSame([], $this->messages);
    }

    public function test_full_sync_isolates_a_failing_node_and_respects_the_roster_filter(): void
    {
        $a = $this->node(101, []);
        $b = $this->node(102, []);
        foreach ([71, 72] as $id) {
            User::withoutEvents(fn () => User::forceCreate(['id' => $id, 'group_id' => 7, 'plan_id' => 1,
                'email' => "u$id@example.test", 'password' => 'fixture', 'token' => "token$id",
                'uuid' => "user$id", 'transfer_enable' => 1000, 'expired_at' => null]));
        }
        HookManager::registerFilter('server.users.get', static function ($users, $node) {
            if ($node->id === 101) throw new \RuntimeException('Injected roster failure');
            return $users->where('id', 72)->all();
        });
        try {
            $this->batch('add', [7], [101,102])->assertOk()->assertJsonPath('data.changed_count', 2);
            $this->assertSame(['7'], $a->fresh()->group_ids);
            $this->assertSame(['7'], $b->fresh()->group_ids);
            $this->assertSame([101,102,102], array_column($this->messages, 'node_id'));
            $this->assertSame(['sync.config','sync.config','sync.users'], array_column($this->messages, 'event'));
            $this->assertSame([72], array_column($this->messages[2]['data']['users'], 'id'));
            $this->assertSame([72], ServerService::getAvailableUsers($b->fresh())->pluck('id')->all());
        } finally {
            HookManager::remove('server.users.get');
        }
    }

    public function test_existing_admin_operations_remain_compatible(): void
    {
        $base = '/api/v2/'.hash('crc32b', config('app.key'));
        $node = $this->node(101, [1]);
        $machine = \App\Models\ServerMachine::forceCreate(['name' => 'QA', 'token' => 'machine']);
        foreach ([['show' => 0], ['enabled' => false], ['machine_id' => $machine->id]] as $update) {
            $this->postJson($this->url, ['ids' => [101]] + $update)->assertOk()->assertJsonPath('data', true);
        }
        $this->postJson("$base/server/manage/save", ['id' => 101, 'name' => 'edited', 'host' => 'example.test',
            'type' => 'vless', 'port' => 443, 'server_port' => 443, 'rate' => 1, 'group_ids' => [9,'9'],
            'protocol_settings' => ['tls' => 0, 'network' => 'tcp']])
            ->assertOk()->assertJsonPath('data', true);
        $node->refresh();
        $this->assertSame(['9'], $node->group_ids);
        $this->batch('add', [8], [101])->assertOk();
        $node->refresh();
        $this->assertSame(['9','8'], $node->group_ids);
        $this->assertFalse((bool) $node->show);
        $this->assertFalse((bool) $node->enabled);
        $this->assertEquals($machine->id, $node->machine_id);
        $updateCheck = $this->getJson("$base/update/check")->assertOk();
        $this->assertMatchesRegularExpression('/^v2\.5\.2(?: \([0-9a-f]{7}\))?$/', (string) $updateCheck->json('data.current_version'));
    }

    public function test_stale_editor_cannot_undo_batch_membership_changes(): void
    {
        $node = $this->node(101, [1, '7']);
        $url = str_replace('batchUpdate', 'save', $this->url);
        $form = ['id' => 101, 'type' => 'vless', 'host' => 'example.test', 'port' => 443,
            'server_port' => 443, 'name' => 'renamed', 'rate' => 1, 'protocol_settings' => ['tls' => 0, 'network' => 'tcp']];
        $this->batch('remove', [7], [101])->assertOk();
        $this->postJson($url, $form)->assertOk();
        $this->assertSame(['1'], $node->fresh()->group_ids);
        $this->batch('add', [8], [101])->assertOk();
        $this->postJson($url, ['name' => 'conflicting', 'group_ids' => [], 'original_group_ids' => [1]] + $form)
            ->assertStatus(409);
        $this->assertSame('renamed', $node->fresh()->name);
        $this->assertSame(['1','8'], $node->fresh()->group_ids);
        $this->postJson($url, ['group_ids' => [], 'original_group_ids' => ['8',1,1]] + $form)->assertOk();
        $this->assertSame([], $node->fresh()->group_ids);
        $this->postJson($url, ['group_ids' => [7], 'original_group_ids' => []] + $form)->assertOk();
        $this->assertSame(['7'], $node->fresh()->group_ids);
    }

    public function test_roster_refresh_reloads_a_previously_fetched_node(): void
    {
        $old = $this->node(101, [7]);
        User::withoutEvents(fn () => User::forceCreate(['group_id' => 7, 'plan_id' => 1,
            'email' => 'old@example.test', 'uuid' => 'test7', 'password' => 'fixture',
            'token' => 'old', 'transfer_enable' => 128, 'expired_at' => null]));
        $this->batch('remove', [7], [101])->assertOk();
        \App\Services\NodeSyncService::pushNodeUsers($old);
        $this->assertSame([], end($this->messages)['data']['users']);
    }

    public function test_failed_second_save_rolls_back_and_retry_notifies_once(): void
    {
        $a = $this->node(101, [1]);
        $b = $this->node(102, [1]);
        $fail = true;
        Server::saving(function ($node) use (&$fail) {
            return !($fail && $node->id === 102);
        });
        $this->batch('add', [7], [101,102])->assertStatus(500);
        $this->assertSame([1], $a->fresh()->group_ids);
        $this->assertSame([1], $b->fresh()->group_ids);
        $this->assertSame([], $this->messages);
        $fail = false;
        $this->batch('add', [7], [101,102])->assertOk()->assertJsonPath('data.changed_count', 2);
        $this->assertCount(4, $this->messages);
    }
}
