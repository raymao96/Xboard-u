<?php

namespace Tests\Feature;

use App\Http\Controllers\V1\Client\ClientController;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class ClientSubscribeRateSuffixTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::create([
            'uuid' => '488cb83e-e7f0-4c56-a939-dcb20f87422a',
            'token' => str_repeat('r', 32),
            'email' => 'rate-test@example.test',
            'password' => 'unused',
            'group_id' => 1,
            'u' => 1024,
            'd' => 2048,
            'transfer_enable' => 1073741824,
            'expired_at' => time() + 86400 * 30,
        ]);
    }

    /**
     * @param array<int, array<string, mixed>> $servers
     * @return array<int, string>
     */
    private function extractSubscribedNames(array $servers, array $query = []): array
    {
        $request = Request::create('/api/v1/client/subscribe', 'GET', $query);
        $controller = new ClientController();
        $response = $controller->doSubscribe($request, $this->user, $servers);
        $decoded = base64_decode((string) $response->getContent(), true);
        $this->assertIsString($decoded);

        $names = [];
        foreach (preg_split('/\r?\n/', trim($decoded)) ?: [] as $line) {
            if ($line === '') {
                continue;
            }
            $fragment = parse_url($line, PHP_URL_FRAGMENT);
            $names[] = rawurldecode((string) $fragment);
        }

        return $names;
    }

    private function makeShadowsocksServer(string $name, mixed $rate): array
    {
        return [
            'name' => $name,
            'type' => 'shadowsocks',
            'host' => 'ss.example.test',
            'port' => 8388,
            'password' => 'test-password',
            'rate' => $rate,
            'tags' => [],
            'protocol_settings' => ['cipher' => 'aes-128-gcm'],
        ];
    }

    private function makeHysteria2Server(string $name, mixed $rate): array
    {
        return [
            'name' => $name,
            'type' => 'hysteria',
            'host' => 'hy2.example.test',
            'port' => 443,
            'password' => 'test-password',
            'rate' => $rate,
            'tags' => [],
            'protocol_settings' => ['version' => 2],
        ];
    }

    public function test_rate_suffix_is_not_added_when_disabled(): void
    {
        admin_setting([
            'show_rate_to_server_enable' => 0,
            'show_info_to_server_enable' => 0,
            'show_protocol_to_server_enable' => 0,
        ]);

        $names = $this->extractSubscribedNames([
            $this->makeShadowsocksServer('日本 01', 1.5),
            $this->makeShadowsocksServer('新加坡 01', 0.5),
        ]);

        $this->assertSame(['日本 01', '新加坡 01'], $names);
    }

    public function test_rate_suffix_formatting_for_non_one_rates(): void
    {
        admin_setting([
            'show_rate_to_server_enable' => 1,
            'show_info_to_server_enable' => 0,
            'show_protocol_to_server_enable' => 0,
        ]);

        $names = $this->extractSubscribedNames([
            $this->makeShadowsocksServer('標準節點 A', 1),
            $this->makeShadowsocksServer('標準節點 B', 1.0),
            $this->makeShadowsocksServer('免費節點', 0),
            $this->makeShadowsocksServer('半價節點', 0.50),
            $this->makeShadowsocksServer('倍速節點', 1.50),
            $this->makeShadowsocksServer('雙倍節點', 2.0),
            $this->makeShadowsocksServer('精細倍率', 1.25),
        ]);

        $this->assertSame([
            '標準節點 A',
            '標準節點 B',
            '免費節點 [0x]',
            '半價節點 [0.5x]',
            '倍速節點 [1.5x]',
            '雙倍節點 [2x]',
            '精細倍率 [1.25x]',
        ], $names);
    }

    public function test_virtual_info_nodes_do_not_receive_rate_suffix(): void
    {
        admin_setting([
            'show_rate_to_server_enable' => 1,
            'show_info_to_server_enable' => 1,
            'show_protocol_to_server_enable' => 0,
        ]);

        $names = $this->extractSubscribedNames([
            $this->makeShadowsocksServer('日本 01', 1.5),
            $this->makeShadowsocksServer('美國 01', 2.0),
        ], ['filter' => '日本']);

        $this->assertCount(4, $names);
        $this->assertStringStartsWith('流量：', $names[0]);
        $this->assertStringNotContainsString('[1.5x]', $names[0]);
        $this->assertStringStartsWith('到期：', $names[1]);
        $this->assertStringNotContainsString('[1.5x]', $names[1]);
        $this->assertSame('已過濾 1 條線路', $names[2]);
        $this->assertSame('日本 01 [1.5x]', $names[3]);
    }

    public function test_protocol_prefix_and_rate_suffix_coexist(): void
    {
        admin_setting([
            'show_rate_to_server_enable' => 1,
            'show_info_to_server_enable' => 0,
            'show_protocol_to_server_enable' => 1,
        ]);

        $names = $this->extractSubscribedNames([
            $this->makeHysteria2Server('日本 01', 1.5),
            $this->makeHysteria2Server('香港 01', 1.0),
        ]);

        $this->assertSame([
            '[Hy2]日本 01 [1.5x]',
            '[Hy2]香港 01',
        ], $names);
    }

    public function test_trailing_whitespace_and_duplicate_suffix_are_handled(): void
    {
        admin_setting([
            'show_rate_to_server_enable' => 1,
            'show_info_to_server_enable' => 0,
            'show_protocol_to_server_enable' => 0,
        ]);

        $names = $this->extractSubscribedNames([
            $this->makeShadowsocksServer('日本 01   ', 1.5),
            $this->makeShadowsocksServer('新加坡 01 [0.5x]', 0.5),
            $this->makeShadowsocksServer('香港 01 [2x]  ', 2.0),
        ]);

        $this->assertSame([
            '日本 01 [1.5x]',
            '新加坡 01 [0.5x]',
            '香港 01 [2x]',
        ], $names);
    }
}
