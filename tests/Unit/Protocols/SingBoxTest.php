<?php

namespace Tests\Unit\Protocols;

use App\Http\Controllers\V1\Client\ClientController;
use App\Models\Server;
use App\Models\SubscribeTemplate;
use App\Models\User;
use App\Protocols\SingBox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class SingBoxTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        SubscribeTemplate::flushCache('singbox');
        config(['v2board.app_name' => 'Rapps']);
        admin_setting(['app_name' => 'Rapps', 'subscribe_path' => 's']);
    }

    protected function tearDown(): void
    {
        SubscribeTemplate::flushCache('singbox');
        parent::tearDown();
    }

    private function makeUser(array $overrides = []): array
    {
        $id = DB::table('v2_user')->insertGetId(array_merge([
            'email' => 'singbox-' . bin2hex(random_bytes(4)) . '@example.com',
            'password' => 'test',
            'token' => bin2hex(random_bytes(16)),
            'uuid' => (string) Str::uuid(),
            'u' => 1024,
            'd' => 2048,
            'transfer_enable' => 10737418240,
            'expired_at' => 1893456000,
            'created_at' => time(),
            'updated_at' => time(),
        ], $overrides));

        return User::findOrFail($id)->toArray();
    }

    private function makeSampleServers(): array
    {
        return [
            [
                'id' => 1,
                'name' => 'TW-Hy2-01',
                'type' => Server::TYPE_HYSTERIA,
                'host' => 'tw.example.com',
                'port' => 443,
                'ports' => '20000-30000',
                'password' => 'pw-tw',
                'protocol_settings' => [
                    'version' => 2,
                    'bandwidth' => ['up' => 50, 'down' => 100],
                    'hop_interval' => 30,
                    'tls' => ['server_name' => 'tw.example.com', 'allow_insecure' => false],
                ],
            ],
            [
                'id' => 2,
                'name' => 'JP-Gecko-Hy2',
                'type' => Server::TYPE_HYSTERIA,
                'host' => 'jp.example.com',
                'port' => 443,
                'password' => 'pw-jp',
                'protocol_settings' => [
                    'version' => 2,
                    'obfs' => ['open' => true, 'type' => 'gecko', 'password' => 'gecko-pw'],
                    'tls' => ['server_name' => 'jp.example.com', 'allow_insecure' => false],
                ],
            ],
            [
                'id' => 3,
                'name' => 'SG-Naive-01',
                'type' => Server::TYPE_NAIVE,
                'host' => 'sg.example.com',
                'port' => 443,
                'password' => 'pw-sg',
                'protocol_settings' => [
                    'tls' => 1,
                    'tls_settings' => ['server_name' => 'sg.example.com'],
                ],
            ],
            [
                'id' => 4,
                'name' => 'US-AnyTLS-01',
                'type' => Server::TYPE_ANYTLS,
                'host' => 'us.example.com',
                'port' => 443,
                'password' => 'pw-us',
                'protocol_settings' => [
                    'tls' => ['server_name' => 'us.example.com', 'allow_insecure' => false],
                ],
            ],
            [
                'id' => 5,
                'name' => 'DE-SS-01',
                'type' => Server::TYPE_SHADOWSOCKS,
                'host' => 'de.example.com',
                'port' => 8388,
                'password' => 'pw-de',
                'protocol_settings' => [
                    'cipher' => 'aes-128-gcm',
                ],
            ],
        ];
    }

    private function decodeResponse($response): array
    {
        $decoded = json_decode($response->getContent(), true);
        $this->assertIsArray($decoded);
        return $decoded;
    }

    public function test_build_outbounds_supports_all_expansion_empty_cleanup_fallback_dedup_and_gecko_filter(): void
    {
        $template = json_encode([
            'outbounds' => [
                ['tag' => '🔰 境外流量', 'type' => 'selector', 'outbounds' => ['{all}', '♻️ Auto', '🇨🇳 境內流量']],
                ['tag' => '♻️ Auto', 'type' => 'urltest', 'outbounds' => ['{all}'], 'include' => 'TW|JP'],
                ['tag' => '🇨🇳 境內流量', 'type' => 'selector', 'outbounds' => ['direct', '🔰 境外流量'], 'exclude' => '.*'],
                ['tag' => '空篩選含群組', 'type' => 'selector', 'outbounds' => ['{all}', '♻️ Auto'], 'include' => 'NONEXISTENT'],
                ['tag' => '純佔位符空群組', 'type' => 'urltest', 'outbounds' => ['{all}'], 'exclude' => '.*'],
                ['tag' => '既有機制群組', 'type' => 'selector', 'outbounds' => ['♻️ Auto', '🇨🇳 境內流量'], 'include' => 'TW|DE'],
                ['tag' => 'Fallback不重複', 'type' => 'selector', 'outbounds' => ['🔰 境外流量', '♻️ Auto'], 'include' => 'NONEXISTENT', 'fallback' => '🔰 境外流量'],
                ['tag' => '佔位符Fallback去重', 'type' => 'selector', 'outbounds' => ['{all}', '♻️ Auto'], 'include' => 'NONEXISTENT', 'fallback' => '♻️ Auto'],
                ['tag' => '省略出站鍵', 'type' => 'urltest', 'include' => 'DE'],
                ['tag' => 'direct', 'type' => 'direct'],
            ],
            'route' => [
                'final' => '🔰 境外流量',
            ],
        ]);
        SubscribeTemplate::setContent('singbox', $template);

        $user = $this->makeUser();
        $servers = $this->makeSampleServers();

        $config = $this->decodeResponse((new SingBox($user, $servers, 'sing-box', '1.14.8', 'sing-box/1.14.8'))->handle());
        $byTag = collect($config['outbounds'])->keyBy('tag');

        // Hy2 Gecko node remains filtered out (Plan 4.5)
        $this->assertFalse($byTag->has('JP-Gecko-Hy2'));

        // "{all}" expands filtered nodes in-place before trailing group tags with no "{all}" left
        $this->assertSame(
            ['TW-Hy2-01', 'SG-Naive-01', 'US-AnyTLS-01', 'DE-SS-01', '♻️ Auto', '🇨🇳 境內流量'],
            $byTag['🔰 境外流量']['outbounds']
        );
        $this->assertNotContains('{all}', $byTag['🔰 境外流量']['outbounds']);
        $this->assertSame(['TW-Hy2-01'], $byTag['♻️ Auto']['outbounds']);
        $this->assertNotContains('{all}', $byTag['♻️ Auto']['outbounds']);

        // Empty match removes "{all}"; fully empty group falls back to direct outbound
        $this->assertSame(['♻️ Auto'], $byTag['空篩選含群組']['outbounds']);
        $this->assertNotContains('{all}', $byTag['空篩選含群組']['outbounds']);
        $this->assertSame(['direct'], $byTag['純佔位符空群組']['outbounds']);
        $this->assertNotContains('{all}', $byTag['純佔位符空群組']['outbounds']);

        // Without "{all}", append + dedup; omitted outbounds key is handled safely
        $this->assertSame(['♻️ Auto', '🇨🇳 境內流量', 'TW-Hy2-01', 'DE-SS-01'], $byTag['既有機制群組']['outbounds']);
        $this->assertSame(['🔰 境外流量', '♻️ Auto'], $byTag['Fallback不重複']['outbounds']);
        $this->assertSame(['♻️ Auto'], $byTag['佔位符Fallback去重']['outbounds']);
        $this->assertSame(['DE-SS-01'], $byTag['省略出站鍵']['outbounds']);
    }

    public function test_client_controller_routes_official_clients_to_singbox_and_detects_versions(): void
    {
        $user = $this->makeUser();
        $servers = $this->makeSampleServers();

        foreach ([
            ['SFA/1.14.2', true],
            ['SFI/1.14.0', true],
            ['SFM/1.14.1', true],
            ['SFT/1.14.3', true],
            ['SFW/1.14.0', true],
            ['SFL/1.14.4', true],
            ['SFA/1.13.5', false],
            ['SFI/1.12.9', false],
            ['SFA/1.11.5', false],
            ['SFI/1.11.5', false],
            ['SFT/1.11.8', false],
            ['SFW/1.13.0', false],
            ['SFL/1.12.0', false],
        ] as [$ua, $expectNaive]) {
            $request = Request::create('/s/' . $user['token'], 'GET', [], [], [], [
                'HTTP_USER_AGENT' => $ua,
            ]);
            $config = $this->decodeResponse(app(ClientController::class)->doSubscribe($request, $user, $servers));
            $byTag = collect($config['outbounds'] ?? [])->keyBy('tag');
            $tags = array_column($config['outbounds'] ?? [], 'tag');

            $this->assertContains('DE-SS-01', $tags, $ua);
            $this->assertNotContains('JP-Gecko-Hy2', $tags, $ua);
            $this->assertSame($expectNaive, in_array('SG-Naive-01', $tags, true), $ua);

            if (in_array($ua, ['SFA/1.14.2', 'SFI/1.14.0', 'SFM/1.14.1'], true)) {
                $this->assertSame(['20000:30000'], $byTag['TW-Hy2-01']['server_ports'] ?? null, $ua);
                $this->assertSame('30s', $byTag['TW-Hy2-01']['hop_interval'] ?? null, $ua);
            }

            if (in_array($ua, ['SFA/1.11.5', 'SFI/1.11.5', 'SFT/1.11.8'], true)) {
                $this->assertNotContains('US-AnyTLS-01', $tags, $ua);
            } else {
                $this->assertContains('US-AnyTLS-01', $tags, $ua);
            }

            if ($expectNaive) {
                $this->assertArrayHasKey('http_clients', $config, $ua);
            } else {
                $this->assertArrayNotHasKey('http_clients', $config, $ua);
            }
        }
    }

    public function test_adapt_config_bidirectionally_between_1_10_and_1_14(): void
    {
        $user = $this->makeUser();
        $servers = $this->makeSampleServers();

        // 1.14 upgrade: legacy DNS address, independent_cache, download_detour -> http_clients, deprecated inbound fields
        $legacyTemplate = json_encode([
            'inbounds' => [
                ['type' => 'tun', 'tag' => 'tun-in', 'address' => ['172.19.0.1/30', 'fdfe::1/126'], 'sniff' => true, 'sniff_override_destination' => true, 'endpoint_independent_nat' => true],
            ],
            'outbounds' => [
                ['tag' => 'Proxy', 'type' => 'selector', 'outbounds' => ['{all}']],
                ['tag' => 'direct', 'type' => 'direct'],
                ['tag' => 'block', 'type' => 'block'],
            ],
            'dns' => [
                'independent_cache' => true,
                'servers' => [
                    ['tag' => 'local', 'address' => 'local'],
                    ['tag' => 'doh', 'address' => 'https://1.1.1.1/dns-query', 'detour' => 'direct'],
                    ['tag' => 'block-dns', 'address' => 'rcode://refused'],
                ],
                'rules' => [
                    ['outbound' => ['any'], 'server' => 'local'],
                    ['domain_suffix' => ['ads.example'], 'server' => 'block-dns'],
                ],
            ],
            'route' => [
                'rules' => [
                    ['outbound' => 'block'],
                ],
                'rule_set' => [
                    ['tag' => 'geosite-cn', 'type' => 'remote', 'url' => 'https://example.test/cn.srs', 'download_detour' => 'direct'],
                    ['tag' => 'geosite-proxy', 'type' => 'remote', 'url' => 'https://example.test/proxy.srs', 'download_detour' => 'Proxy'],
                ],
            ],
        ]);
        SubscribeTemplate::setContent('singbox', $legacyTemplate);

        $cfg114 = $this->decodeResponse((new SingBox($user, $servers, 'sfa', '1.14.0', 'SFA/1.14.0'))->handle());
        $this->assertArrayNotHasKey('sniff', $cfg114['inbounds'][0]);
        $this->assertArrayNotHasKey('sniff_override_destination', $cfg114['inbounds'][0]);
        $this->assertArrayNotHasKey('endpoint_independent_nat', $cfg114['inbounds'][0]);
        $this->assertSame('sniff', $cfg114['route']['rules'][0]['action']);
        $this->assertSame('reject', $cfg114['route']['rules'][1]['action']);
        $this->assertArrayNotHasKey('independent_cache', $cfg114['dns']);
        $this->assertSame('local', $cfg114['route']['default_domain_resolver']);
        $this->assertSame('reject', $cfg114['dns']['rules'][0]['action']);
        $this->assertArrayHasKey('http_clients', $cfg114);
        $this->assertArrayHasKey('default_http_client', $cfg114['route']);
        $this->assertArrayNotHasKey('download_detour', $cfg114['route']['rule_set'][0]);
        $this->assertArrayNotHasKey('download_detour', $cfg114['route']['rule_set'][1]);

        $dns114ByTag = collect($cfg114['dns']['servers'])->keyBy('tag');
        $this->assertSame('local', $dns114ByTag['local']['type']);
        $this->assertSame('https', $dns114ByTag['doh']['type']);
        $this->assertArrayNotHasKey('detour', $dns114ByTag['doh']);
        $this->assertFalse($dns114ByTag->has('block-dns'));

        // Downgrade from 1.14 template to 1.13, 1.11, and 1.09
        $modernTemplate = json_encode([
            '$schema' => 'https://sing-box.sagernet.org/schema.json',
            'inbounds' => [
                ['type' => 'tun', 'tag' => 'tun-in', 'address' => ['172.19.0.1/30', 'fdfe::1/126']],
                ['type' => 'mixed', 'tag' => 'mixed-in', 'listen' => '127.0.0.1', 'listen_port' => 23333],
            ],
            'outbounds' => [
                ['tag' => 'Proxy', 'type' => 'selector', 'outbounds' => ['{all}']],
                ['tag' => 'direct', 'type' => 'direct'],
            ],
            'http_clients' => [
                ['tag' => 'default-http', 'detour' => 'Proxy'],
            ],
            'dns' => [
                'servers' => [
                    ['tag' => 'h3-dns', 'type' => 'h3', 'server' => 'dns.google', 'server_port' => 443, 'path' => '/dns-query', 'domain_resolver' => 'local-dns'],
                    ['tag' => 'local-dns', 'type' => 'local'],
                    ['tag' => 'dhcp-dns', 'type' => 'dhcp', 'interface' => 'en0'],
                ],
                'rules' => [
                    ['action' => 'reject', 'domain_suffix' => ['ads.example']],
                    ['action' => 'route', 'server' => 'h3-dns'],
                ],
            ],
            'route' => [
                'default_http_client' => 'default-http',
                'default_domain_resolver' => ['server' => 'local-dns'],
                'rules' => [
                    ['action' => 'sniff'],
                    ['action' => 'hijack-dns', 'protocol' => 'dns'],
                    ['action' => 'reject', 'protocol' => 'quic'],
                ],
                'rule_set' => [
                    ['tag' => 'geosite-cn', 'type' => 'remote', 'url' => 'https://example.test/cn.srs', 'http_client' => 'default-http'],
                ],
            ],
            'experimental' => [
                'cache_file' => ['enabled' => true, 'store_dns' => true],
            ],
        ]);
        SubscribeTemplate::setContent('singbox', $modernTemplate);

        // 1.13: downgrades 1.14 fields, preserves route/dns modern format
        $cfg113 = $this->decodeResponse((new SingBox($user, $servers, 'sfm', '1.13.2', 'SFM/1.13.2'))->handle());
        $this->assertArrayNotHasKey('$schema', $cfg113);
        $this->assertArrayNotHasKey('http_clients', $cfg113);
        $this->assertArrayNotHasKey('default_http_client', $cfg113['route']);
        $this->assertArrayNotHasKey('store_dns', $cfg113['experimental']['cache_file']);
        $this->assertSame('Proxy', $cfg113['route']['rule_set'][0]['download_detour']);
        $this->assertSame('sniff', $cfg113['route']['rules'][0]['action']);

        // 1.11: downgrades DNS servers & rules to legacy format
        $cfg111 = $this->decodeResponse((new SingBox($user, $servers, 'sfa', '1.11.5', 'SFA/1.11.5'))->handle());
        $dns111ByTag = collect($cfg111['dns']['servers'])->keyBy('tag');
        $this->assertSame('h3://dns.google:443/dns-query', $dns111ByTag['h3-dns']['address']);
        $this->assertSame('local-dns', $dns111ByTag['h3-dns']['address_resolver']);
        $this->assertSame('direct', $dns111ByTag['h3-dns']['detour']);
        $this->assertSame('local', $dns111ByTag['local-dns']['address']);
        $this->assertSame('dhcp://en0', $dns111ByTag['dhcp-dns']['address']);
        $this->assertSame('direct', $dns111ByTag['dhcp-dns']['detour']);
        $this->assertTrue($dns111ByTag->has('block'));
        $this->assertSame('rcode://refused', $dns111ByTag['block']['address']);
        $this->assertArrayNotHasKey('default_domain_resolver', $cfg111['route']);
        $this->assertSame(['outbound' => ['any'], 'server' => 'local-dns'], $cfg111['dns']['rules'][0]);
        $this->assertSame('block', $cfg111['dns']['rules'][1]['server']);
        $this->assertNotContains('US-AnyTLS-01', array_column($cfg111['outbounds'], 'tag'));

        // 1.09: also downgrades actions to block/dns-out, restores inbound fields, splits tun address
        $cfg109 = $this->decodeResponse((new SingBox($user, $servers, 'sfi', '1.9.5', 'SFI/1.9.5'))->handle());
        $this->assertSame('172.19.0.1/30', $cfg109['inbounds'][0]['inet4_address']);
        $this->assertSame('fdfe::1/126', $cfg109['inbounds'][0]['inet6_address']);
        $this->assertArrayNotHasKey('address', $cfg109['inbounds'][0]);
        $this->assertTrue($cfg109['inbounds'][0]['endpoint_independent_nat']);
        $this->assertTrue($cfg109['inbounds'][0]['sniff']);
        $this->assertTrue($cfg109['inbounds'][1]['sniff_override_destination']);
        $outbounds109ByTag = collect($cfg109['outbounds'])->keyBy('tag');
        $this->assertFalse($outbounds109ByTag->has('US-AnyTLS-01'));
        $this->assertArrayNotHasKey('server_ports', $outbounds109ByTag['TW-Hy2-01']);
        $this->assertSame(20000, $outbounds109ByTag['TW-Hy2-01']['server_port']);
        $outboundTypes109 = array_column($cfg109['outbounds'], 'type');
        $this->assertContains('block', $outboundTypes109);
        $this->assertContains('dns', $outboundTypes109);
        $this->assertNotContains('sniff', array_column($cfg109['route']['rules'], 'action'));
    }

    public function test_hiddify_without_core_version_keeps_default_114_http_clients(): void
    {
        $user = $this->makeUser();
        $servers = $this->makeSampleServers();
        $ua = 'HiddifyNext/5.5.5 (android) like ClashMeta v2ray sing-box';

        $config = $this->decodeResponse((new SingBox($user, $servers, 'hiddifynext', '5.5.5', $ua))->handle());

        $this->assertArrayHasKey('http_clients', $config);
        $this->assertArrayHasKey('default_http_client', $config['route'] ?? []);
    }
}
