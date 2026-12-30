<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Models\UserLoginLog;
use App\Support\ClientIp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class UserLoginLogsTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $email, bool $isAdmin = false): User
    {
        $id = DB::table('v2_user')->insertGetId([
            'email' => $email,
            'password' => 'test',
            'token' => bin2hex(random_bytes(16)),
            'uuid' => (string) Str::uuid(),
            'is_admin' => $isAdmin,
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        return User::findOrFail($id);
    }

    public function test_admin_can_fetch_paginated_and_filtered_login_logs(): void
    {
        $admin = $this->createUser('admin-logs@example.test', true);
        $target = $this->createUser('target-logs@example.test');

        $now = time();
        UserLoginLog::query()->create([
            'user_id' => $target->id,
            'ip' => '203.0.113.10',
            'ip_subnet' => '203.0.113.0/24',
            'ip_location' => '河南电信',
            'user_agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Safari/604.1',
            'device_summary' => 'iOS / Safari',
            'login_type' => UserLoginLog::TYPE_PASSWORD,
            'created_at' => $now - 60,
        ]);
        UserLoginLog::query()->create([
            'user_id' => $target->id,
            'ip' => '198.51.100.22',
            'ip_subnet' => '198.51.100.0/24',
            'ip_location' => '广东联通',
            'user_agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) Chrome/131.0.0.0 Safari/537.36',
            'device_summary' => 'macOS / Chrome',
            'login_type' => UserLoginLog::TYPE_QUICK_LOGIN,
            'created_at' => $now,
        ]);

        $securePath = admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key'))));
        $response = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v2/{$securePath}/user/loginLogs?user_id={$target->id}&page=1&pageSize=10");

        $response->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.ip', '198.51.100.22')
            ->assertJsonPath('data.0.ip_location', '广东联通')
            ->assertJsonPath('data.1.ip', '203.0.113.10');

        $payload = $response->json('data.0');
        $this->assertArrayNotHasKey('password', $payload);
        $this->assertArrayNotHasKey('token', $payload);

        $filtered = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v2/{$securePath}/user/loginLogs?user_id={$target->id}&ip=203.0.113");

        $filtered->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.ip', '203.0.113.10');

        $filteredSubnet = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v2/{$securePath}/user/loginLogs?user_id={$target->id}&ip=203.0.113.0/24");

        $filteredSubnet->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.ip', '203.0.113.10');
    }

    public function test_admin_can_filter_login_logs_by_ipv4_and_ipv6_subnet(): void
    {
        $admin = $this->createUser('admin-subnet@example.test', true);
        $target = $this->createUser('target-subnet@example.test');
        $now = time();

        UserLoginLog::query()->create([
            'user_id' => $target->id,
            'ip' => '115.60.12.34',
            'ip_subnet' => '115.60.12.0/24',
            'ip_location' => '河南电信',
            'user_agent' => 'ua-v4',
            'device_summary' => 'iOS / Safari',
            'login_type' => UserLoginLog::TYPE_PASSWORD,
            'created_at' => $now - 60,
        ]);
        UserLoginLog::query()->create([
            'user_id' => $target->id,
            'ip' => '2001:db8:abcd:1234::56',
            'ip_subnet' => '2001:db8:abcd:1234::/64',
            'ip_location' => null,
            'user_agent' => 'ua-v6',
            'device_summary' => 'Windows / Edge',
            'login_type' => UserLoginLog::TYPE_PASSWORD,
            'created_at' => $now,
        ]);

        $securePath = admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key'))));

        $ipv4Subnet = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v2/{$securePath}/user/loginLogs?user_id={$target->id}&ip=" . urlencode('115.60.12.0/24'));
        $ipv4Subnet->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.ip', '115.60.12.34');

        $ipv6Subnet = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v2/{$securePath}/user/loginLogs?user_id={$target->id}&ip=" . urlencode('2001:db8:abcd:1234::/64'));
        $ipv6Subnet->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.ip', '2001:db8:abcd:1234::56');
    }

    public function test_prune_user_access_logs_removes_only_expired_rows(): void
    {
        $user = $this->createUser('prune-logs@example.test');
        $now = time();

        UserLoginLog::query()->create([
            'user_id' => $user->id,
            'ip' => '203.0.113.1',
            'ip_subnet' => '203.0.113.0/24',
            'ip_location' => '河南电信',
            'user_agent' => 'old-ua',
            'device_summary' => 'macOS / Chrome',
            'login_type' => UserLoginLog::TYPE_PASSWORD,
            'created_at' => $now - (35 * 86400),
        ]);
        UserLoginLog::query()->create([
            'user_id' => $user->id,
            'ip' => '203.0.113.2',
            'ip_subnet' => '203.0.113.0/24',
            'ip_location' => '广东联通',
            'user_agent' => 'recent-ua',
            'device_summary' => 'iOS / Safari',
            'login_type' => UserLoginLog::TYPE_REGISTER,
            'created_at' => $now - (5 * 86400),
        ]);

        $exitCode = Artisan::call('logs:prune-user-access', ['--days' => 30]);
        $this->assertSame(0, $exitCode);
        $this->assertSame(1, UserLoginLog::query()->count());
        $this->assertSame('203.0.113.2', UserLoginLog::query()->first()->ip);
    }

    public function test_admin_login_logs_localize_ip_location_via_lang_and_fallback_when_mmdb_missing(): void
    {
        $admin = $this->createUser('admin-i18n@example.test', true);
        $target = $this->createUser('target-i18n@example.test');
        $now = time();

        UserLoginLog::query()->create([
            'user_id' => $target->id,
            'ip' => '203.0.113.10',
            'ip_subnet' => '203.0.113.0/24',
            'ip_location' => '河南联通',
            'user_agent' => 'ua-v4',
            'device_summary' => 'macOS / Chrome',
            'login_type' => UserLoginLog::TYPE_PASSWORD,
            'created_at' => $now - 10,
        ]);
        UserLoginLog::query()->create([
            'user_id' => $target->id,
            'ip' => '2001:4860:4860::8888',
            'ip_subnet' => '2001:4860:4860::/64',
            'ip_location' => null,
            'user_agent' => 'ua-v6',
            'device_summary' => 'iOS / Safari',
            'login_type' => UserLoginLog::TYPE_PASSWORD,
            'created_at' => $now,
        ]);

        $cityReader = new class {
            public function city(string $ip): object
            {
                return (object) [
                    'country' => (object) ['names' => ['en' => 'United States', 'ru' => 'США', 'zh-CN' => '美国']],
                    'subdivisions' => [],
                    'city' => (object) ['names' => []],
                ];
            }
        };
        $asnReader = new class {
            public function asn(string $ip): object
            {
                return (object) ['autonomousSystemOrganization' => 'Cogent'];
            }
        };

        $securePath = admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key'))));

        try {
            ClientIp::setGeoIpReaders($cityReader, $asnReader);

            $enRes = $this->actingAs($admin, 'sanctum')
                ->getJson("/api/v2/{$securePath}/user/loginLogs?user_id={$target->id}&lang=en-US");
            $enRes->assertOk()
                ->assertJsonPath('data.0.ip_location', 'United States (Cogent)')
                ->assertJsonPath('data.1.ip_location', 'United States (Cogent)');

            $zhTwRes = $this->actingAs($admin, 'sanctum')
                ->getJson("/api/v2/{$securePath}/user/loginLogs?user_id={$target->id}&lang=zh-TW");
            $zhTwRes->assertOk()
                ->assertJsonPath('data.0.ip_location', '美国【Cogent】')
                ->assertJsonPath('data.1.ip_location', '河南联通');

            $ruRes = $this->actingAs($admin, 'sanctum')
                ->withHeaders(['Accept-Language' => 'ru-RU,ru;q=0.9'])
                ->getJson("/api/v2/{$securePath}/user/loginLogs?user_id={$target->id}");
            $ruRes->assertOk()
                ->assertJsonPath('data.0.ip_location', 'США (Cogent)')
                ->assertJsonPath('data.1.ip_location', 'США (Cogent)');

            // When GeoLite2 readers are unavailable, fall back safely without error
            ClientIp::setGeoIpReaders(null, null);
            $fallbackRes = $this->actingAs($admin, 'sanctum')
                ->getJson("/api/v2/{$securePath}/user/loginLogs?user_id={$target->id}&lang=en-US");
            $fallbackRes->assertOk()
                ->assertJsonPath('data.0.ip_location', null)
                ->assertJsonPath('data.1.ip_location', '河南联通');
        } finally {
            ClientIp::resetGeoIpReaders();
        }
    }
}
