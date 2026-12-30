<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Support\ClientIp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class TrustedFrontProxiesConfigTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        ClientIp::setTrustedFrontProxiesOverride(null);
        putenv('TRUSTED_FRONT_PROXIES');
        parent::tearDown();
    }

    private function createAdmin(): User
    {
        $id = DB::table('v2_user')->insertGetId([
            'email' => 'admin-proxy@example.test',
            'password' => 'test',
            'token' => bin2hex(random_bytes(16)),
            'uuid' => (string) Str::uuid(),
            'is_admin' => true,
            'created_at' => time(),
            'updated_at' => time(),
        ]);

        return User::findOrFail($id);
    }

    private function securePath(): string
    {
        return (string) admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key'))));
    }

    public function test_admin_can_fetch_save_and_merge_env_trusted_front_proxies(): void
    {
        $admin = $this->createAdmin();
        $securePath = $this->securePath();

        $saveResponse = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v2/{$securePath}/config/save", [
                'trusted_front_proxies' => "198.51.100.10\n203.0.113.0/24",
            ]);

        $saveResponse->assertOk();

        $fetchResponse = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v2/{$securePath}/config/fetch?key=site");

        $fetchResponse->assertOk()
            ->assertJsonPath('data.site.trusted_front_proxies', "198.51.100.10\n203.0.113.0/24");

        // Verify .env merges with runtime admin_setting and deduplicates
        putenv('TRUSTED_FRONT_PROXIES=192.0.2.5, 198.51.100.10');
        $merged = ClientIp::getTrustedFrontProxies();
        $this->assertSame(['192.0.2.5', '198.51.100.10', '203.0.113.0/24'], $merged);

        // Verify ClientIp::resolve uses the merged list immediately
        $request = Request::create('/', 'GET', [], [], [], [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.88',
            'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 203.0.113.200, 192.0.2.5, 172.68.10.1',
        ]);
        // 203.0.113.200 matches 203.0.113.0/24 so test with a non-matching real client IP
        $request2 = Request::create('/', 'GET', [], [], [], [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_CF_CONNECTING_IP' => '192.0.2.5',
            'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 198.51.100.200, 192.0.2.5, 172.68.10.1',
        ]);
        $this->assertSame('198.51.100.200', ClientIp::resolve($request2));
        $this->assertSame('1.2.3.4', ClientIp::resolve($request));
    }

    public function test_admin_config_save_rejects_invalid_trusted_front_proxies(): void
    {
        $admin = $this->createAdmin();
        $securePath = $this->securePath();

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v2/{$securePath}/config/save", [
                'trusted_front_proxies' => "198.51.100.10\ninvalid-proxy, 203.0.113.0/99",
            ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['trusted_front_proxies']);
    }
}
