<?php

namespace Tests\Feature\Server;

use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\ServerMachineLoadHistory;
use App\Models\User;
use App\Services\ServerService;
use App\Utils\CacheKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NodeVersionTest extends TestCase
{
    use RefreshDatabase;

    private const LOAD = ['cpu' => 12, 'mem' => ['total' => 2048, 'used' => 512]];
    private string $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        admin_setting(['server_token' => 'node-token', 'server_ws_enable' => 0]);
        $this->admin = '/api/v2/' . hash('crc32b', config('app.key')) . '/server';
    }

    private function login(bool $admin = true): void
    {
        Sanctum::actingAs(User::withoutEvents(fn () => User::forceCreate([
            'email' => Str::random(8) . '@example.test', 'password' => 'unused', 'is_admin' => $admin,
            'uuid' => (string) Str::uuid(), 'token' => Str::random(32),
        ])));
    }

    private function node(?int $machineId = null): Server
    {
        return Server::create(['name' => 'test', 'type' => Server::TYPE_VMESS, 'host' => 'localhost',
            'port' => 443, 'server_port' => 443, 'rate' => 1, 'machine_id' => $machineId, 'enabled' => true]);
    }

    public function test_machine_is_the_only_version_source_for_its_nodes_and_history_stays_unchanged(): void
    {
        Http::fake();
        $machine = ServerMachine::create(['name' => 'host', 'token' => 'machine-a', 'is_active' => true]);
        $node = $this->node($machine->id);
        $auth = ['machine_id' => $machine->id, 'token' => 'machine-a'];
        $url = '/api/v2/server/machine/status';
        $this->postJson($url, $auth + self::LOAD + ['agent_version' => ' v2.5.0-rc1 '])->assertOk();
        $this->postJson('/api/v2/server/report', $auth + [
            'node_id' => $node->id, 'status' => self::LOAD + ['agent_version' => 'dev'],
        ])->assertOk();
        $this->login();
        $this->getJson($this->admin . '/machine/fetch')->assertOk()
            ->assertJsonPath('data.0.load_status.agent_version', 'v2.5.0-rc1');
        $load = $this->getJson($this->admin . '/manage/getNodes')->assertOk()->json('data.0.load_status');
        $this->assertArrayNotHasKey('agent_version', $load);
        $this->assertEquals(12, $load['cpu']);
        $this->assertArrayNotHasKey('agent_version', ServerMachineLoadHistory::sole()->getAttributes());
        $this->postJson('/api/v2/server/machine/nodes', $auth)->assertOk();
        $this->assertSame('v2.5.0-rc1', $machine->fresh()->load_status['agent_version']);
        $this->postJson($url, $auth + self::LOAD)->assertOk();
        $this->assertArrayHasKey('agent_version', $machine->fresh()->load_status);
        $this->assertNull($machine->fresh()->load_status['agent_version']);
        Http::assertNothingSent();
    }

    public function test_independent_node_uses_existing_snapshot_ttl_and_bad_version_does_not_block_traffic(): void
    {
        admin_setting(['server_push_interval' => 120]);
        $node = $this->node();
        $auth = ['node_id' => $node->id, 'token' => 'node-token'];
        $url = '/api/v2/server/report';
        $this->postJson($url, $auth + ['status' => self::LOAD + ['agent_version' => '2.5.10+custom']])->assertOk();
        $this->login();
        $this->getJson($this->admin . '/manage/getNodes')->assertOk()
            ->assertJsonPath('data.0.load_status.agent_version', '2.5.10+custom');
        $key = CacheKey::get('SERVER_VMESS_LOAD_STATUS', $node->id);
        $this->travel(310)->seconds();
        $this->postJson($url, $auth)->assertOk();
        $this->assertSame('2.5.10+custom', cache($key)['agent_version']);
        $this->travel(51)->seconds();
        $this->assertNull(cache($key));
        foreach (['', 'bad tag', ['v2.5.0'], str_repeat('a', 65)] as $invalid) {
            $this->postJson($url, $auth + [
                'status' => self::LOAD + ['agent_version' => $invalid], 'traffic' => [1 => [22, 17]],
            ])->assertOk();
            $this->assertArrayHasKey('agent_version', cache($key));
            $this->assertNull(cache($key)['agent_version']);
        }
        $this->assertDatabaseHas('v2_traffic_batches', ['server_id' => $node->id, 'raw_u' => 22, 'raw_d' => 17]);
    }

    public function test_source_changes_only_clear_own_old_and_new_keys_after_commit(): void
    {
        $parent = $this->node();
        $child = $this->node();
        $key = CacheKey::get('SERVER_VMESS_LOAD_STATUS', $child->id);
        $other = CacheKey::get('SERVER_VLESS_LOAD_STATUS', $child->id);
        $parentKey = CacheKey::get('SERVER_VMESS_LOAD_STATUS', $parent->id);
        $heartbeat = CacheKey::get('SERVER_VMESS_LAST_CHECK_AT', $child->id);
        ServerService::processStatus($parent, self::LOAD + ['agent_version' => 'v2.4.1']);
        ServerService::processStatus($child, self::LOAD + ['agent_version' => 'v2.4.2']);
        Cache::put($heartbeat, 123);
        $child->update(['name' => 'renamed', 'sort' => 3]);
        DB::beginTransaction();
        $child->update(['parent_id' => $parent->id]);
        DB::rollBack();
        $this->assertSame('v2.4.2', cache($key)['agent_version']);
        $child->refresh()->update(['parent_id' => $parent->id]);
        $this->assertNull(cache($key));
        $this->assertSame('v2.4.1', $child->fresh()->load_status['agent_version']);
        ServerService::processStatus($child, self::LOAD);
        $child->update(['parent_id' => null]);
        $this->assertNull(cache($key));
        Cache::put($other, self::LOAD);
        Cache::put($key, self::LOAD);
        $machine = ServerMachine::create(['name' => 'host', 'token' => 'machine-a', 'is_active' => true]);
        $child->update(['machine_id' => $machine->id, 'type' => Server::TYPE_VLESS]);
        $this->assertNull(cache($key));
        $this->assertNull(cache($other));
        ServerService::processStatus($child, self::LOAD + ['agent_version' => 'dev']);
        $this->assertArrayNotHasKey('agent_version', cache($other));
        $this->login();
        $this->postJson($this->admin . '/machine/drop', ['id' => $machine->id])->assertOk();
        $this->assertNull($child->fresh()->machine_id);
        $this->assertNull(cache($other));
        $this->assertSame('v2.4.1', cache($parentKey)['agent_version']);
        $this->assertSame(123, cache($heartbeat));
    }

    public function test_batch_binding_keeps_unchanged_nodes_and_unbinding_drops_the_old_load(): void
    {
        $machine = ServerMachine::create(['name' => 'host', 'token' => 'machine-a', 'is_active' => true]);
        $moving = $this->node();
        $staying = $this->node($machine->id);
        $key = CacheKey::get('SERVER_VMESS_LOAD_STATUS', $moving->id);
        $other = CacheKey::get('SERVER_VMESS_LOAD_STATUS', $staying->id);
        ServerService::processStatus($moving, self::LOAD + ['agent_version' => 'v2.4.9']);
        ServerService::processStatus($staying, self::LOAD, true);
        $before = cache($other);
        $this->login();
        $this->postJson($this->admin . '/manage/batchUpdate', [
            'ids' => [$moving->id, $staying->id], 'machine_id' => $machine->id,
        ])->assertOk();
        $this->assertNull(cache($key));
        $this->assertSame($before, cache($other));
        $this->postJson($this->admin . '/manage/update', ['id' => $moving->id, 'machine_id' => null])->assertOk();
        $this->assertNull($moving->fresh()->load_status);
        $this->assertSame($before, cache($other));
    }

    public function test_temporary_release_errors_are_not_cached(): void
    {
        Http::fakeSequence()->pushFailedConnection()->pushStatus(429)->push(['tag_name' => 'v2.5.9']);
        $this->login();
        $url = $this->admin . '/machine/latestNodeVersion';
        $this->getJson($url)->assertStatus(503);
        $this->getJson($url)->assertStatus(503);
        $this->getJson($url)->assertOk()->assertJsonPath('data.version', 'v2.5.9');
    }

    public function test_only_admins_can_check_and_the_success_cache_has_a_fixed_lifetime(): void
    {
        Http::fakeSequence('https://api.github.com/repos/Toto0912/xboard-node-u/releases/latest')
            ->push(['tag_name' => '2.5.9'])->pushStatus(503)
            ->push(['tag_name' => 'v2.6.0', 'prerelease' => true])
            ->push(['tag_name' => 'v2.6.0', 'draft' => true])
            ->push(['tag_name' => 'v2.6.0-rc1'])->push(['tag_name' => 'v2.5.10']);
        $url = $this->admin . '/machine/latestNodeVersion';
        $this->getJson($url)->assertForbidden();
        $this->login(false);
        $this->getJson($url)->assertForbidden();
        Http::assertNothingSent();
        $this->login();
        $this->getJson($url)->assertOk()->assertJsonPath('data', ['version' => 'v2.5.9']);
        $this->travel(1799)->seconds();
        $this->login();
        $this->getJson($url)->assertOk()->assertJsonPath('data.version', 'v2.5.9');
        Http::assertSentCount(1);
        $this->travel(2)->seconds();
        for ($i = 0; $i < 4; $i++) {
            $this->getJson($url)->assertStatus(503)->assertJsonPath('message', '暂时无法获取最新正式版');
        }
        $this->getJson($url)->assertOk()->assertJsonPath('data.version', 'v2.5.10');
        Http::assertSentCount(6);
    }
}
