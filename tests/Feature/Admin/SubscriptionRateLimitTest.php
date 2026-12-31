<?php

namespace Tests\Feature\Admin;

use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SubscriptionRateLimitTest extends TestCase
{
    use RefreshDatabase;

    private string $api;
    private User $admin;
    private User $userA;
    private User $userB;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        app(\App\Support\Setting::class)->flush();
        $this->api = '/api/v2/' . hash('crc32b', config('app.key')) . '/config';
        $this->admin = User::create([
            'uuid' => '11111111-1111-4111-8111-111111111111',
            'token' => str_repeat('a', 32),
            'email' => 'admin-sublimit@example.test',
            'password' => 'unused',
            'group_id' => 1,
            'u' => 0,
            'd' => 0,
            'transfer_enable' => 10000,
            'expired_at' => null,
            'is_admin' => true,
        ]);
        $this->userA = User::create([
            'uuid' => '22222222-2222-4222-8222-222222222222',
            'token' => '0123456789abcdef0123456789abcdef',
            'email' => 'user-a@example.test',
            'password' => 'unused',
            'group_id' => 1,
            'u' => 10,
            'd' => 20,
            'transfer_enable' => 10000,
            'expired_at' => null,
        ]);
        $this->userB = User::create([
            'uuid' => '33333333-3333-4333-8333-333333333333',
            'token' => 'fedcba9876543210fedcba9876543210',
            'email' => 'user-b@example.test',
            'password' => 'unused',
            'group_id' => 1,
            'u' => 30,
            'd' => 40,
            'transfer_enable' => 10000,
            'expired_at' => null,
        ]);
        Server::create([
            'name' => 'SS-1',
            'type' => 'shadowsocks',
            'host' => 'ss.example.test',
            'port' => 8388,
            'server_port' => 8388,
            'group_ids' => [1],
            'show' => true,
            'enabled' => true,
            'rate' => 1,
            'protocol_settings' => ['cipher' => 'aes-128-gcm'],
        ]);
    }

    public function test_config_fetch_defaults_save_and_validation_bounds(): void
    {
        Sanctum::actingAs($this->admin);

        $fetched = $this->getJson("{$this->api}/fetch?key=safe")->assertOk();
        $safe = $fetched->json('data.safe');
        $this->assertFalse($safe['subscribe_limit_by_ip_enable']);
        $this->assertSame(60, $safe['subscribe_limit_ip_count']);
        $this->assertSame(1, $safe['subscribe_limit_ip_expire']);
        $this->assertFalse($safe['subscribe_limit_by_token_enable']);
        $this->assertSame(15, $safe['subscribe_limit_token_count']);
        $this->assertSame(1, $safe['subscribe_limit_token_expire']);

        $this->postJson("{$this->api}/save", [
            'subscribe_limit_by_ip_enable' => true,
            'subscribe_limit_ip_count' => 120,
            'subscribe_limit_ip_expire' => 5,
            'subscribe_limit_by_token_enable' => true,
            'subscribe_limit_token_count' => 30,
            'subscribe_limit_token_expire' => 2,
        ])->assertOk();

        $updated = $this->getJson("{$this->api}/fetch?key=safe")->assertOk()->json('data.safe');
        $this->assertTrue($updated['subscribe_limit_by_ip_enable']);
        $this->assertSame(120, $updated['subscribe_limit_ip_count']);
        $this->assertSame(5, $updated['subscribe_limit_ip_expire']);
        $this->assertTrue($updated['subscribe_limit_by_token_enable']);
        $this->assertSame(30, $updated['subscribe_limit_token_count']);
        $this->assertSame(2, $updated['subscribe_limit_token_expire']);

        $invalidCases = [
            'subscribe_limit_ip_count' => [0, -1, 100001, 'abc', 1.5],
            'subscribe_limit_ip_expire' => [0, -1, 1441, 'abc', 1.5],
            'subscribe_limit_token_count' => [0, -1, 100001, 'abc', 1.5],
            'subscribe_limit_token_expire' => [0, -1, 1441, 'abc', 1.5],
        ];

        foreach ($invalidCases as $field => $values) {
            foreach ($values as $value) {
                $this->postJson("{$this->api}/save", [$field => $value])
                    ->assertUnprocessable()
                    ->assertJsonValidationErrors($field);
            }
        }
    }

    public function test_disabled_by_default_allows_frequent_requests_without_rate_limit_headers(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $res = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.10'])
                ->get('/s/' . $this->userA->token . '?flag=general')
                ->assertOk();
            $this->assertNull($res->headers->get('X-RateLimit-Limit'));
            $this->assertNull($res->headers->get('Retry-After'));
        }
    }

    public function test_per_ip_limit_is_shared_across_routes_users_and_blocks_before_db(): void
    {
        admin_setting([
            'subscribe_limit_by_ip_enable' => true,
            'subscribe_limit_ip_count' => 2,
            'subscribe_limit_ip_expire' => 1,
            'subscribe_limit_by_token_enable' => false,
        ]);

        // 1st request: short route, user A
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->get('/s/' . $this->userA->token . '?flag=general')
            ->assertOk();

        // 2nd request: legacy API route, user B, same IP
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->get('/api/v1/client/subscribe?token=' . $this->userB->token . '&flag=general')
            ->assertOk();

        // 3rd request from same IP must return lightweight 429 BEFORE querying v2_user or v2_server
        DB::flushQueryLog();
        DB::enableQueryLog();
        $blocked = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->get('/s/' . $this->userA->token . '?flag=general');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $blocked->assertStatus(429);
        $this->assertSame('Too Many Requests', $blocked->getContent());
        $this->assertStringContainsString('text/plain', (string) $blocked->headers->get('Content-Type'));
        $this->assertGreaterThan(0, (int) $blocked->headers->get('Retry-After'));
        $this->assertTrue($blocked->headers->hasCacheControlDirective('private'));
        $this->assertTrue($blocked->headers->hasCacheControlDirective('no-store'));
        $this->assertFalse($blocked->headers->hasCacheControlDirective('public'));
        $this->assertContains('User-Agent', $blocked->getVary());
        $this->assertNull($blocked->headers->get('Subscription-Userinfo'));

        foreach ($queries as $q) {
            $sql = strtolower($q['query']);
            $this->assertStringNotContainsString('v2_user', $sql);
            $this->assertStringNotContainsString('v2_server', $sql);
        }

        // Different IP still succeeds
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.11'])
            ->get('/s/' . $this->userA->token . '?flag=general')
            ->assertOk();

        // Malformed tokens also consume IP quota (403, 403, then 429)
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.20'])
            ->get('/s/not-a-valid-token')
            ->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.20'])
            ->get('/api/v1/client/subscribe?token=bad!')
            ->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.20'])
            ->get('/s/another-bad-token')
            ->assertStatus(429);

        // Window expiry resets quota
        $this->travel(61)->seconds();
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->get('/s/' . $this->userA->token . '?flag=general')
            ->assertOk();
    }

    public function test_per_token_limit_is_shared_across_ips_routes_case_and_hashes_token(): void
    {
        admin_setting([
            'subscribe_limit_by_ip_enable' => false,
            'subscribe_limit_by_token_enable' => true,
            'subscribe_limit_token_count' => 2,
            'subscribe_limit_token_expire' => 1,
        ]);

        // 1st request: IP 1, short route, lowercase token
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.1'])
            ->get('/s/' . $this->userA->token . '?flag=general')
            ->assertOk();

        // 2nd request: IP 2, legacy route, uppercase token.
        // SQLite compares token case-sensitively (returning 403 in Client middleware),
        // while the rate limiter normalizes to lowercase so both share the same bucket.
        $upper = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.2'])
            ->get('/api/v1/client/subscribe?token=' . strtoupper($this->userA->token) . '&flag=general');
        $this->assertContains($upper->getStatusCode(), [200, 403]);

        // 3rd request: IP 3, same token -> 429 before querying v2_user/v2_server
        DB::flushQueryLog();
        DB::enableQueryLog();
        $blocked = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.3'])
            ->get('/s/' . $this->userA->token . '?flag=general');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $blocked->assertStatus(429);
        $this->assertSame('Too Many Requests', $blocked->getContent());
        $this->assertStringContainsString('text/plain', (string) $blocked->headers->get('Content-Type'));
        $this->assertGreaterThan(0, (int) $blocked->headers->get('Retry-After'));
        $this->assertTrue($blocked->headers->hasCacheControlDirective('private'));
        $this->assertTrue($blocked->headers->hasCacheControlDirective('no-store'));
        $this->assertContains('User-Agent', $blocked->getVary());
        $this->assertNull($blocked->headers->get('Subscription-Userinfo'));

        foreach ($queries as $q) {
            $sql = strtolower($q['query']);
            $this->assertStringNotContainsString('v2_user', $sql);
            $this->assertStringNotContainsString('v2_server', $sql);
        }

        // Different user token still succeeds
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.3'])
            ->get('/s/' . $this->userB->token . '?flag=general')
            ->assertOk();

        // Raw token must NOT appear anywhere in cache keys (array store in testing)
        $store = Cache::store()->getStore();
        $this->assertInstanceOf(\Illuminate\Cache\ArrayStore::class, $store);
        $ref = new \ReflectionProperty($store, 'storage');
        $keys = array_keys($ref->getValue($store));
        $this->assertNotEmpty($keys);
        foreach ($keys as $key) {
            $this->assertStringNotContainsString($this->userA->token, $key);
            $this->assertStringNotContainsString(strtoupper($this->userA->token), $key);
        }
        $expectedKey = md5('subscribe' . 'sub:tok:' . hash('sha256', strtolower($this->userA->token)));
        $this->assertGreaterThanOrEqual(2, RateLimiter::attempts($expectedKey));
        $this->assertSame(0, RateLimiter::attempts('sub:tok:' . $this->userA->token));

        // Malformed token with IP limit off skips token limiter and returns 403 cleanly
        for ($i = 0; $i < 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.99'])
                ->get('/s/malformed-token-value')
                ->assertForbidden();
        }
    }

    public function test_shared_ip_rejections_do_not_spend_token_quota_on_another_network(): void
    {
        admin_setting([
            'subscribe_limit_by_ip_enable' => true,
            'subscribe_limit_ip_count' => 3,
            'subscribe_limit_ip_expire' => 1,
            'subscribe_limit_by_token_enable' => true,
            'subscribe_limit_token_count' => 2,
            'subscribe_limit_token_expire' => 1,
        ]);

        $shared = '192.0.2.50';
        $mobile = '198.51.100.6';
        $short = '/s/' . $this->userB->token . '?flag=general';
        $legacy = '/api/v1/client/subscribe?token=' . $this->userB->token . '&flag=general';
        $this->withServerVariables(['REMOTE_ADDR' => $shared]);
        $this->get('/s/' . $this->userA->token . '?flag=general')->assertOk();
        $this->get('/s/' . $this->userA->token . '?flag=general')->assertOk();
        // Token rejection must not spend the remaining IP attempt.
        $this->get('/s/' . $this->userA->token)->assertStatus(429);
        $this->get('/s/malformed')->assertForbidden();

        $this->get($short)->assertStatus(429)->assertHeader('Retry-After');
        $this->get($legacy)->assertStatus(429);
        $this->withServerVariables(['REMOTE_ADDR' => $mobile]);
        $this->get($legacy)->assertOk();
        $this->get($short)->assertOk();
        $this->get($short)->assertStatus(429);
    }

    public function test_both_limits_enabled_and_hot_disable(): void
    {
        admin_setting([
            'subscribe_limit_by_ip_enable' => true,
            'subscribe_limit_ip_count' => 5,
            'subscribe_limit_ip_expire' => 1,
            'subscribe_limit_by_token_enable' => true,
            'subscribe_limit_token_count' => 2,
            'subscribe_limit_token_expire' => 1,
        ]);

        // User A hits token limit (2) from shared IP 192.0.2.50
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.50'])
            ->get('/s/' . $this->userA->token . '?flag=general')
            ->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.50'])
            ->get('/s/' . $this->userA->token . '?flag=general')
            ->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.50'])
            ->get('/s/' . $this->userA->token . '?flag=general')
            ->assertStatus(429);

        // Because token limit blocked User A's 3rd attempt BEFORE IP counter incremented,
        // User B on the same IP still has 3 IP hits remaining (or 2 if User B's token hits first).
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.50'])
            ->get('/s/' . $this->userB->token . '?flag=general')
            ->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.50'])
            ->get('/s/' . $this->userB->token . '?flag=general')
            ->assertOk();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.50'])
            ->get('/s/' . $this->userB->token . '?flag=general')
            ->assertStatus(429);

        // 5th distinct IP-counted attempt from userC (using invalid token so token limiter is skipped)
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.50'])
            ->get('/s/invalid-token-1')
            ->assertForbidden();
        // 6th IP-counted attempt hits shared IP limit (5)
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.50'])
            ->get('/s/invalid-token-2')
            ->assertStatus(429);

        // Turning both switches OFF immediately restores 200 without restart
        admin_setting([
            'subscribe_limit_by_ip_enable' => false,
            'subscribe_limit_by_token_enable' => false,
        ]);

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.50'])
            ->get('/s/' . $this->userA->token . '?flag=general')
            ->assertOk();
    }
}
