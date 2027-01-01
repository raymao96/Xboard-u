<?php

namespace Tests\Feature\Admin;

use App\Models\Server;
use App\Models\SubscribeTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SurfboardSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        SubscribeTemplate::flushCache('surfboard');
        $this->user = User::create([
            'uuid' => '488cb83e-e7f0-4c56-a939-dcb20f87422a',
            'token' => str_repeat('f', 32),
            'email' => 'surfboard@example.test',
            'password' => 'unused',
            'group_id' => 1,
            'u' => 1024,
            'd' => 2048,
            'transfer_enable' => 10240,
            'expired_at' => null,
        ]);
    }

    protected function tearDown(): void
    {
        SubscribeTemplate::setContent('surfboard', null);
        parent::tearDown();
    }

    private function node(string $name, string $type, array $settings = [], string $host = 'node.example.test'): void
    {
        Server::create([
            'name' => $name,
            'type' => $type,
            'host' => $host,
            'port' => 443,
            'server_port' => 443,
            'group_ids' => [1],
            'show' => true,
            'enabled' => true,
            'rate' => 1,
            'protocol_settings' => $settings,
        ]);
    }

    private function proxySection(string $config): string
    {
        preg_match('/\[Proxy\]([\s\S]*?)(?=\n\[|$)/', $config, $m);
        return $m[1] ?? '';
    }

    private function groupSection(string $config): string
    {
        preg_match('/\[Proxy Group\]([\s\S]*?)(?=\n\[|$)/', $config, $m);
        return $m[1] ?? '';
    }

    public function test_vmess_trojan_ws_positive_cases_and_unsupported_filtering(): void
    {
        $this->node('ss-ok', 'shadowsocks', ['cipher' => 'aes-128-gcm']);
        $this->node('anytls-ok', 'anytls', ['tls' => ['server_name' => 'any.example.test']]);
        $this->node('vmess-tcp', 'vmess', ['network' => 'tcp', 'tls' => 0]);
        $this->node('vmess-ws', 'vmess', [
            'network' => 'ws',
            'tls' => 1,
            'tls_settings' => ['server_name' => 'vm.example.test'],
            'network_settings' => ['path' => '/vmws', 'headers' => ['Host' => 'vmhost.example.test']],
        ]);
        $this->node('trojan-tcp', 'trojan', ['network' => 'tcp', 'tls' => 1, 'tls_settings' => ['server_name' => 'tj.example.test']]);
        $this->node('trojan-ws', 'trojan', [
            'network' => 'ws',
            'tls' => 1,
            'tls_settings' => ['server_name' => 'tjws.example.test'],
            'network_settings' => ['path' => '/tjws', 'headers' => ['Host' => 'tjhost.example.test', 'X-App' => '1']],
        ]);

        // Negative cases
        $this->node('trojan-reality', 'trojan', ['network' => 'tcp', 'tls' => 2, 'reality_settings' => ['server_name' => 'r.test', 'public_key' => 'pk']]);
        $this->node('trojan-grpc', 'trojan', ['network' => 'grpc', 'tls' => 1]);
        $this->node('trojan-xhttp', 'trojan', ['network' => 'xhttp', 'tls' => 1]);
        $this->node('vmess-grpc', 'vmess', ['network' => 'grpc']);
        $this->node('vmess-h2', 'vmess', ['network' => 'h2']);
        $this->node('vmess-httpupgrade', 'vmess', ['network' => 'httpupgrade']);
        $this->node('vmess-xhttp', 'vmess', ['network' => 'xhttp']);
        $this->node('vless-node', 'vless', ['network' => 'tcp', 'tls' => 1]);
        $this->node('hy2-node', 'hysteria', ['version' => 2]);

        $res = $this->get('/s/' . $this->user->token . '?flag=surfboard')->assertOk();
        $body = $res->getContent();
        $proxies = $this->proxySection($body);
        $groups = $this->groupSection($body);

        foreach ([
            'ss-ok=ss,',
            'anytls-ok=anytls,',
            'vmess-tcp=vmess,',
            'vmess-ws=vmess,',
            'ws=true,ws-path=/vmws,ws-headers=Host:vmhost.example.test',
            'trojan-tcp=trojan,',
            'trojan-ws=trojan,',
            'sni=tjws.example.test',
            'ws=true,ws-path=/tjws,ws-headers=X-App:1|Host:tjhost.example.test',
        ] as $expected) {
            $this->assertStringContainsString($expected, $proxies);
        }

        foreach ([
            'trojan-reality',
            'trojan-grpc',
            'trojan-xhttp',
            'vmess-grpc',
            'vmess-h2',
            'vmess-httpupgrade',
            'vmess-xhttp',
            'vless-node',
            'hy2-node',
        ] as $excluded) {
            $this->assertStringNotContainsString($excluded, $proxies);
            $this->assertStringNotContainsString($excluded, $groups);
        }

        $this->assertSame('text/plain; charset=utf-8', $res->headers->get('Content-Type'));
        $this->assertSame('upload=1024; download=2048; total=10240', $res->headers->get('Subscription-Userinfo'));
        $this->assertStringContainsString("attachment;filename*=UTF-8''", (string) $res->headers->get('Content-Disposition'));
        $this->assertNull($res->headers->get('profile-update-interval'));
        $this->assertStringContainsString('interval=43200', $body);
    }

    public function test_disambiguation_reserved_collision_and_failed_nodes_do_not_claim_names(): void
    {
        $this->node('direct', 'shadowsocks', ['cipher' => 'aes-128-gcm']);
        $this->node('Proxy', 'shadowsocks', ['cipher' => 'aes-128-gcm']);
        $this->node('香港', 'trojan', ['network' => 'grpc', 'tls' => 1]); // unsupported -> skipped without claiming "香港"
        $this->node('香港', 'shadowsocks', ['cipher' => 'aes-128-gcm']);
        $this->node('香港', 'shadowsocks', ['cipher' => 'aes-128-gcm']);

        $first = $this->get('/s/' . $this->user->token . '?flag=surfboard')->assertOk()->getContent();
        $second = $this->get('/s/' . $this->user->token . '?flag=surfboard')->assertOk()->getContent();
        $this->assertSame($first, $second);

        $proxies = $this->proxySection($first);
        $groups = $this->groupSection($first);
        $this->assertStringContainsString('direct (2)=ss,', $proxies);
        $this->assertStringContainsString('Proxy (2)=ss,', $proxies);
        $this->assertStringContainsString('香港=ss,', $proxies);
        $this->assertStringContainsString('香港 (2)=ss,', $proxies);
        $this->assertStringNotContainsString('香港 (3)', $proxies);
        $this->assertStringContainsString('direct (2), Proxy (2), 香港, 香港 (2)', $groups);
    }

    public function test_zero_nodes_and_static_or_policy_path_groups(): void
    {
        // Only unsupported nodes -> 0 exported nodes
        $this->node('vless-only', 'vless', ['network' => 'tcp', 'tls' => 1]);

        // 1. Default template
        $defaultOut = $this->get('/s/' . $this->user->token . '?flag=surfboard')->assertOk()->getContent();
        $this->assertStringNotContainsString(', ,', $defaultOut);
        $this->assertStringNotContainsString('$proxy_group', $defaultOut);
        $this->assertStringContainsString('Proxy = select, auto, fallback, DIRECT', $defaultOut);
        $this->assertSame(1, substr_count(explode("\n", $this->groupSection($defaultOut))[1] ?? '', 'DIRECT'));
        $this->assertStringContainsString('auto = select,REJECT', $defaultOut);
        $this->assertStringContainsString('fallback = select,REJECT', $defaultOut);

        // 2. Custom template with pure dynamic, static member, policy-path, and existing DIRECT
        $custom = <<<'CONF'
#!MANAGED-CONFIG $subs_link interval=21600 strict=true
[Proxy]
staticNode = ss, 1.2.3.4, 8388, encrypt-method=aes-128-gcm, password=pw
$proxies
[Proxy Group]
PureDynamic = url-test, $proxy_group, url=http://www.gstatic.com/generate_204, interval=180
WithStatic = select, staticNode, $proxy_group
WithDirect = select, DIRECT, $proxy_group
WithPolicyPath = url-test, $proxy_group, policy-path=https://other.test/nodes.txt, interval=300
[Rule]
FINAL,PureDynamic
CONF;
        SubscribeTemplate::setContent('surfboard', $custom);
        $customOut = $this->get('/s/' . $this->user->token . '?flag=surfboard')->assertOk()->getContent();
        $this->assertStringContainsString('interval=21600', $customOut);
        $this->assertStringContainsString('PureDynamic = select,REJECT', $customOut);
        $this->assertStringContainsString('WithStatic = select, staticNode', $customOut);
        $this->assertStringContainsString('WithDirect = select, DIRECT', $customOut);
        $this->assertSame(1, substr_count($customOut, 'WithDirect = select, DIRECT'));
        $this->assertStringContainsString('WithPolicyPath = url-test, policy-path=https://other.test/nodes.txt, interval=300', $customOut);
        $this->assertStringNotContainsString(', ,', $customOut);

        // Restore a valid node -> url-test / fallback work again
        $this->node('HK-OK', 'shadowsocks', ['cipher' => 'aes-128-gcm']);
        $restored = $this->get('/s/' . $this->user->token . '?flag=surfboard')->assertOk()->getContent();
        $this->assertStringContainsString('PureDynamic = url-test, HK-OK, url=http://www.gstatic.com/generate_204, interval=180', $restored);
        $this->assertStringContainsString('WithPolicyPath = url-test, HK-OK, policy-path=https://other.test/nodes.txt, interval=300', $restored);
    }

    public function test_single_pass_placeholder_expansion_prevents_double_substitution(): void
    {
        admin_setting(['app_name' => 'Site-$proxies']);
        $this->node('HK-$subscribe_info', 'shadowsocks', ['cipher' => 'aes-128-gcm']);
        $out = $this->get('/api/v1/client/subscribe?token=' . $this->user->token . '&flag=surfboard')->assertOk()->getContent();

        $this->assertStringContainsString('HK-$subscribe_info=ss,', $out);
        $this->assertStringContainsString('title=Site-$proxies订阅信息', $out);
        $this->assertStringContainsString('/api/v1/client/subscribe?token=' . $this->user->token . '&flag=surfboard', $out);
    }

    public function test_slash_comments_are_preserved_verbatim_and_ignored_for_groups_and_reserved_names(): void
    {
        $custom = implode("\n", [
            '// Personal rules',
            '# Hash comment',
            '; Semicolon comment',
            '#!MANAGED-CONFIG $subs_link interval=43200 strict=true',
            '[General]',
            '  // Indented general comment',
            'loglevel = notify',
            '[Proxy]',
            '// Fake = ss, 1.1.1.1, 443',
            '$proxies',
            '[Proxy Group]',
            '  // CommentedGroup = url-test, $proxy_group, interval=180',
            'Proxy = select, DIRECT, $proxy_group',
            '[Rule]',
            '// Rule header comment',
            '  // Indented rule comment',
            'RULE-SET,https://cdn.jsdelivr.net/gh/Loyalsoldier/surge-rules@release/cncidr.txt,DIRECT,update-interval=86400',
            'FINAL,Proxy',
        ]);
        SubscribeTemplate::setContent('surfboard', $custom);
        $this->node('Fake', 'shadowsocks', ['cipher' => 'aes-128-gcm']);

        $out = $this->get('/s/' . $this->user->token . '?flag=surfboard')->assertOk()->getContent();
        $this->assertStringContainsString('// Personal rules', $out);
        $this->assertStringContainsString('# Hash comment', $out);
        $this->assertStringContainsString('; Semicolon comment', $out);
        $this->assertStringContainsString('  // Indented general comment', $out);
        $this->assertStringContainsString('// Fake = ss, 1.1.1.1, 443', $out);
        $this->assertStringContainsString('  // CommentedGroup = url-test, $proxy_group, interval=180', $out);
        $this->assertStringContainsString('// Rule header comment', $out);
        $this->assertStringContainsString('  // Indented rule comment', $out);
        $this->assertStringContainsString('RULE-SET,https://cdn.jsdelivr.net/gh/Loyalsoldier/surge-rules@release/cncidr.txt,DIRECT,update-interval=86400', $out);
        $this->assertStringContainsString('#!MANAGED-CONFIG http://localhost/s/' . $this->user->token . '?flag=surfboard interval=43200 strict=true', $out);

        // Commented "// Fake = ..." must NOT reserve the name "Fake"
        $this->assertStringContainsString('Fake=ss,', $this->proxySection($out));
        $this->assertStringNotContainsString('Fake (2)', $this->proxySection($out));
        $this->assertStringContainsString('Proxy = select, DIRECT, Fake', $this->groupSection($out));
    }

    public function test_all_comment_styles_prevent_placeholder_expansion_with_multiple_nodes(): void
    {
        $this->node('Node-1', 'shadowsocks', ['cipher' => 'aes-128-gcm']);
        $this->node('Node-2', 'shadowsocks', ['cipher' => 'aes-128-gcm']);
        $this->node('Node-3', 'shadowsocks', ['cipher' => 'aes-128-gcm']);

        $expectedSubsUrl = 'http://localhost/s/' . $this->user->token . '?flag=surfboard';
        $prefixes = ['# ', '; ', '// ', '  # ', '  ; ', '  // '];

        foreach ($prefixes as $prefix) {
            // 1. Commented $proxies only (0 exported panel nodes and 0 dynamic group members)
            $commentOnly = implode("\n", [
                '#!MANAGED-CONFIG $subs_link interval=43200 strict=true',
                $prefix . 'Commented link $subs_link',
                '#!NOT-MANAGED $subs_link',
                '[General]',
                'loglevel = notify',
                '[Proxy]',
                'staticNode = ss, 1.2.3.4, 8388, encrypt-method=aes-128-gcm, password=pw',
                $prefix . '$proxies',
                '[Proxy Group]',
                $prefix . 'CommentedGroup = select, DIRECT, $proxy_group',
                'Proxy = select, auto, fallback, DIRECT, $proxy_group',
                'auto = url-test, $proxy_group, url=http://www.gstatic.com/generate_204, interval=180',
                'fallback = fallback, $proxy_group, url=http://www.gstatic.com/generate_204, interval=180',
                'WithStatic = select, staticNode, $proxy_group',
                'WithPolicyPath = url-test, $proxy_group, policy-path=https://other.test/nodes.txt, interval=300',
                '[Rule]',
                'RULE-SET,https://cdn.jsdelivr.net/gh/Loyalsoldier/surge-rules@release/cncidr.txt,DIRECT,update-interval=86400',
                'FINAL,Proxy',
            ]);
            SubscribeTemplate::setContent('surfboard', $commentOnly);

            $outOnly = $this->get('/s/' . $this->user->token . '?flag=surfboard')->assertOk()->getContent();
            $this->assertStringContainsString("#!MANAGED-CONFIG {$expectedSubsUrl} interval=43200 strict=true", $outOnly);
            $this->assertStringContainsString($prefix . 'Commented link $subs_link', $outOnly);
            $this->assertStringContainsString('#!NOT-MANAGED $subs_link', $outOnly);
            $this->assertStringContainsString($prefix . '$proxies', $outOnly);
            $this->assertStringContainsString($prefix . 'CommentedGroup = select, DIRECT, $proxy_group', $outOnly);
            $this->assertStringContainsString('RULE-SET,https://cdn.jsdelivr.net/gh/Loyalsoldier/surge-rules@release/cncidr.txt,DIRECT,update-interval=86400', $outOnly);

            $proxySecOnly = $this->proxySection($outOnly);
            $groupSecOnly = $this->groupSection($outOnly);
            $this->assertStringContainsString('staticNode = ss, 1.2.3.4, 8388', $proxySecOnly);
            foreach (['Node-1', 'Node-2', 'Node-3'] as $nodeName) {
                $this->assertStringNotContainsString($nodeName . '=ss,', $proxySecOnly);
                $this->assertStringNotContainsString($nodeName, $groupSecOnly);
            }
            $this->assertStringContainsString('Proxy = select, auto, fallback, DIRECT', $groupSecOnly);
            $this->assertStringContainsString('WithStatic = select, staticNode', $groupSecOnly);
            $this->assertStringContainsString('WithPolicyPath = url-test, policy-path=https://other.test/nodes.txt, interval=300', $groupSecOnly);
            $this->assertStringContainsString('auto = select,REJECT', $groupSecOnly);
            $this->assertStringContainsString('fallback = select,REJECT', $groupSecOnly);
            $this->assertStringNotContainsString(', ,', $groupSecOnly);

            // 2. Commented $proxies + active $proxies (each node defined once and listed in active groups)
            $commentAndActive = implode("\n", [
                '#!MANAGED-CONFIG $subs_link interval=43200 strict=true',
                $prefix . 'Commented link $subs_link',
                '[General]',
                'loglevel = notify',
                '[Proxy]',
                'staticNode = ss, 1.2.3.4, 8388, encrypt-method=aes-128-gcm, password=pw',
                $prefix . '$proxies',
                '$proxies',
                '[Proxy Group]',
                $prefix . 'CommentedGroup = select, DIRECT, $proxy_group',
                'Proxy = select, auto, fallback, DIRECT, $proxy_group',
                'auto = url-test, $proxy_group, url=http://www.gstatic.com/generate_204, interval=180',
                'fallback = fallback, $proxy_group, url=http://www.gstatic.com/generate_204, interval=180',
                'WithStatic = select, staticNode, $proxy_group',
                'WithPolicyPath = url-test, $proxy_group, policy-path=https://other.test/nodes.txt, interval=300',
                '[Rule]',
                'RULE-SET,https://cdn.jsdelivr.net/gh/Loyalsoldier/surge-rules@release/cncidr.txt,DIRECT,update-interval=86400',
                'FINAL,Proxy',
            ]);
            SubscribeTemplate::setContent('surfboard', $commentAndActive);

            $outBoth = $this->get('/s/' . $this->user->token . '?flag=surfboard')->assertOk()->getContent();
            $this->assertStringContainsString("#!MANAGED-CONFIG {$expectedSubsUrl} interval=43200 strict=true", $outBoth);
            $this->assertStringContainsString($prefix . 'Commented link $subs_link', $outBoth);
            $this->assertStringContainsString($prefix . '$proxies', $outBoth);
            $this->assertStringContainsString($prefix . 'CommentedGroup = select, DIRECT, $proxy_group', $outBoth);
            $this->assertStringContainsString('RULE-SET,https://cdn.jsdelivr.net/gh/Loyalsoldier/surge-rules@release/cncidr.txt,DIRECT,update-interval=86400', $outBoth);

            $proxySecBoth = $this->proxySection($outBoth);
            $groupSecBoth = $this->groupSection($outBoth);
            foreach (['Node-1=ss,', 'Node-2=ss,', 'Node-3=ss,'] as $nodeLine) {
                $this->assertSame(1, substr_count($proxySecBoth, $nodeLine));
            }
            $this->assertStringContainsString('Proxy = select, auto, fallback, DIRECT, Node-1, Node-2, Node-3', $groupSecBoth);
            $this->assertStringContainsString('auto = url-test, Node-1, Node-2, Node-3, url=http://www.gstatic.com/generate_204, interval=180', $groupSecBoth);
            $this->assertStringContainsString('fallback = fallback, Node-1, Node-2, Node-3, url=http://www.gstatic.com/generate_204, interval=180', $groupSecBoth);
            $this->assertStringContainsString('WithStatic = select, staticNode, Node-1, Node-2, Node-3', $groupSecBoth);
            $this->assertStringContainsString('WithPolicyPath = url-test, Node-1, Node-2, Node-3, policy-path=https://other.test/nodes.txt, interval=300', $groupSecBoth);
        }
    }

    public function test_managed_config_expands_subs_link_and_subs_domain_while_comments_stay_literal(): void
    {
        $this->node('Node-1', 'shadowsocks', ['cipher' => 'aes-128-gcm']);
        admin_setting(['subscribe_url' => 'http://sb-review.test:17173']);

        $admin = User::create([
            'uuid' => '588cb83e-e7f0-4c56-a939-dcb20f87422b',
            'token' => str_repeat('c', 32),
            'email' => 'admin-sb@example.test',
            'password' => 'unused',
            'group_id' => 1,
            'u' => 0,
            'd' => 0,
            'transfer_enable' => 10000,
            'expired_at' => null,
            'is_admin' => true,
        ]);
        Sanctum::actingAs($admin);
        $adminApi = '/api/v2/' . hash('crc32b', config('app.key')) . '/config';

        $bodyTemplate = implode("\n", [
            '# Commented $subs_domain and $subs_link',
            '; Semicolon $subs_domain and $subs_link',
            '// Slash $subs_domain and $subs_link',
            '  // Indented $subs_domain and $subs_link',
            '#!NOT-MANAGED $subs_domain $subs_link',
            '[General]',
            'loglevel = notify',
            '[Proxy]',
            '$proxies',
            '[Proxy Group]',
            'Proxy = select, DIRECT, $proxy_group',
            '[Rule]',
            'DOMAIN,$subs_domain,DIRECT',
            'FINAL,Proxy',
        ]);

        // 1. Full $subs_link managed config
        $tplLink = "#!MANAGED-CONFIG \$subs_link interval=43200 strict=true\n" . $bodyTemplate;
        $this->postJson("{$adminApi}/save", ['subscribe_template_surfboard' => $tplLink])->assertOk();
        $outLink = $this->get('/s/' . $this->user->token . '?flag=surfboard')->assertOk()->getContent();
        $this->assertStringStartsWith(
            "#!MANAGED-CONFIG http://sb-review.test:17173/s/{$this->user->token}?flag=surfboard interval=43200 strict=true\n",
            $outLink,
        );
        $this->assertSame($outLink, $this->get("/s/{$this->user->token}?flag=surfboard")->assertOk()->getContent());

        // 2. Hand-written $subs_domain URL in #!MANAGED-CONFIG (both custom path & fetchable sub path, plus non-expanded $proxies)
        $tplDomainCustomPath = "#!MANAGED-CONFIG http://\$subs_domain:17173/qa-managed.conf interval=43200 \$proxies \$proxy_group\n" . $bodyTemplate;
        Sanctum::actingAs($admin);
        $this->postJson("{$adminApi}/save", ['subscribe_template_surfboard' => $tplDomainCustomPath])->assertOk();
        $outDomainPath = $this->get('/s/' . $this->user->token . '?flag=surfboard')->assertOk()->getContent();
        $this->assertStringStartsWith(
            "#!MANAGED-CONFIG http://sb-review.test:17173/qa-managed.conf interval=43200 \$proxies \$proxy_group\n",
            $outDomainPath,
        );

        $tplDomainFetchable = "#!MANAGED-CONFIG http://\$subs_domain:17173/s/{$this->user->token}?flag=surfboard&custom=1 interval=43200\n" . $bodyTemplate;
        Sanctum::actingAs($admin);
        $this->postJson("{$adminApi}/save", ['subscribe_template_surfboard' => $tplDomainFetchable])->assertOk();
        $outDomainFetchable = $this->get('/s/' . $this->user->token . '?flag=surfboard')->assertOk()->getContent();
        $this->assertStringStartsWith(
            "#!MANAGED-CONFIG http://sb-review.test:17173/s/{$this->user->token}?flag=surfboard&custom=1 interval=43200\n",
            $outDomainFetchable,
        );
        $this->assertSame(
            $outDomainFetchable,
            $this->get("/s/{$this->user->token}?flag=surfboard&custom=1")->assertOk()->getContent(),
        );

        // Verify comments remained literal while active DOMAIN,$subs_domain,DIRECT expanded
        foreach ([$outLink, $outDomainPath, $outDomainFetchable] as $rendered) {
            $this->assertStringContainsString('# Commented $subs_domain and $subs_link', $rendered);
            $this->assertStringContainsString('; Semicolon $subs_domain and $subs_link', $rendered);
            $this->assertStringContainsString('// Slash $subs_domain and $subs_link', $rendered);
            $this->assertStringContainsString('  // Indented $subs_domain and $subs_link', $rendered);
            $this->assertStringContainsString('#!NOT-MANAGED $subs_domain $subs_link', $rendered);
            $this->assertStringContainsString('DOMAIN,sb-review.test,DIRECT', $rendered);
        }

        // 3. Fixed static URL
        $tplStatic = "#!MANAGED-CONFIG https://static.example.test:8443/profile.conf?v=2 interval=21600 strict=false\n" . $bodyTemplate;
        Sanctum::actingAs($admin);
        $this->postJson("{$adminApi}/save", ['subscribe_template_surfboard' => $tplStatic])->assertOk();
        $outStatic = $this->get('/s/' . $this->user->token . '?flag=surfboard')->assertOk()->getContent();
        $this->assertStringStartsWith(
            "#!MANAGED-CONFIG https://static.example.test:8443/profile.conf?v=2 interval=21600 strict=false\n",
            $outStatic,
        );
    }

    public function test_node_name_sanitization_keeps_inline_brackets_and_hash_while_blocking_injection(): void
    {
        $this->node('TW01 | Relay #Beast [1.1x]', 'shadowsocks', ['cipher' => 'aes-128-gcm']);
        $this->node('[Proxy]Fake', 'shadowsocks', ['cipher' => 'aes-128-gcm']);
        $this->node('#CommentNode', 'shadowsocks', ['cipher' => 'aes-128-gcm']);
        $this->node('  ; # [Leading', 'shadowsocks', ['cipher' => 'aes-128-gcm']);
        $this->node("Bad,Name=1\"test;line\r\nend", 'shadowsocks', ['cipher' => 'aes-128-gcm']);
        $this->node('### ; [[[', 'shadowsocks', ['cipher' => 'aes-128-gcm']);

        $body = $this->get('/s/' . $this->user->token . '?flag=surfboard')->assertOk()->getContent();
        $proxies = $this->proxySection($body);
        $groups = $this->groupSection($body);

        $this->assertStringContainsString('TW01 | Relay #Beast [1.1x]=ss,', $proxies);
        $this->assertStringContainsString('Proxy]Fake=ss,', $proxies);
        $this->assertStringContainsString('CommentNode=ss,', $proxies);
        $this->assertStringContainsString('Leading=ss,', $proxies);
        $this->assertStringContainsString('Bad Name 1 test line  end=ss,', $proxies);
        $this->assertStringContainsString('Node=ss,', $proxies);
        $this->assertDoesNotMatchRegularExpression('/^\[Proxy\]Fake=/m', $proxies);
        $this->assertDoesNotMatchRegularExpression('/^#CommentNode=/m', $proxies);
        $this->assertStringContainsString(
            'TW01 | Relay #Beast [1.1x], Proxy]Fake, CommentNode, Leading, Bad Name 1 test line  end, Node',
            $groups
        );
    }
}
