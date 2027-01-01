<?php

namespace Tests\Feature\Admin;

use App\Models\Server;
use App\Models\SubscribeTemplate;
use App\Models\User;
use App\Support\LoonTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LoonSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    private string $key = 'subscribe_template_loon';
    private string $api;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        SubscribeTemplate::flushCache('loon');
        $this->api = '/api/v2/'.hash('crc32b', config('app.key')).'/config';
        $this->user = User::create(['uuid'=>'488cb83e-e7f0-4c56-a939-dcb20f87422a','token'=>str_repeat('b',32),
            'email'=>'loon@example.test','password'=>'unused','group_id'=>1,'u'=>12,'d'=>34,'transfer_enable'=>10000,'expired_at'=>null,'is_admin'=>true]);
    }

    private function node(string $name, string $type, array $settings): void
    {
        Server::create(['name'=>$name,'type'=>$type,'host'=>'node.example','port'=>443,'server_port'=>443,'group_ids'=>[1],
            'show'=>true,'enabled'=>true,'rate'=>1,'protocol_settings'=>$settings]);
    }

    public function test_migration_custom_default_repair_and_validation_before_any_writes(): void
    {
        Sanctum::actingAs($this->user);
        $default = file_get_contents(resource_path('rules/default.loon.conf'));
        $migration = require database_path('migrations/2026_12_06_000001_add_loon_subscription_template.php');
        $template = SubscribeTemplate::whereName('loon');
        $template->delete();
        $migration->up();
        $this->assertNull($template->value('content'));
        $this->postJson("$this->api/save", [$this->key=>$default])->assertOk();
        $migration->up();
        $this->assertSame(1,$template->count());
        $this->assertSame($default,$template->value('content'));
        $this->getJson("$this->api/fetch?key=subscribe_template_meta")->assertOk()->assertJsonPath('data.subscribe_template_meta.loon.source','custom');
        admin_setting(['app_url'=>'https://panel.test']);
        $external = $default."\n[Remote Proxy]\nother = https://other.test/s/".str_repeat('a',32);
        $this->assertNotEmpty(LoonTemplate::compile($external));
        foreach ([
            str_replace('$loon_nodes_url', '$subs_link', $default),
            str_replace('[Proxy]', "[Proxy]\n\$proxies", $default),
            str_replace('NameRegex, Xboard,', 'NameRegex, Missing,', $default),
            str_replace('select,ALL_Filter','select,absent-member',$default),
            str_replace('FINAL,Available','FINAL,missing',$default),
            $default."\n[Host]\na=1.2.3.4",
            $default."\n[DNS]\ndns-server=system",
            $default."\n[Remote Proxy]\ncopy = https://panel.test/s/".str_repeat('a',32),
            str_replace('[General]','# [General]',$default),
        ] as $invalid) {
            $this->postJson("$this->api/save",['app_name'=>'wrong-name',$this->key=>$invalid])->assertUnprocessable()->assertJsonValidationErrors($this->key);
            $this->assertNotSame('wrong-name',admin_setting('app_name'));
            $this->assertSame($default,$template->value('content'));
        }
        SubscribeTemplate::setContent('loon', "[General]\n[Host]\nbad = 127.0.0.1");
        $this->getJson("$this->api/fetch")->assertOk()->assertJsonPath('data.subscribe_template_meta.loon.source','fallback_default')
            ->assertJsonPath('data.subscribe_template.'.$this->key,"[General]\n[Host]\nbad = 127.0.0.1");
        $this->assertStringContainsString('line 3',LoonTemplate::state()['error']);
        $this->assertStringContainsString('FINAL,Available',$this->get('/s/'.$this->user->token,['User-Agent'=>'Loon/1014'])->getContent());
        $custom=$default."\n# custom\n[Host]\n# no active entries\n";
        $this->postJson("$this->api/save",[$this->key=>$custom])->assertOk();
        $this->postJson("$this->api/save",['subscribe_template_surge'=>"[General]\nloglevel = notify\n[Rule]\nFINAL,DIRECT\n"])->assertOk();
        $this->assertSame($custom,LoonTemplate::state()['text']);
        foreach (['   ',null] as $empty) {
            $this->postJson("$this->api/save",[$this->key=>$empty])->assertOk();
            $this->assertNull($template->value('content'));
            $this->assertSame('default',LoonTemplate::state()['source']);
        }
    }

    private function decodeNodeList(string $encoded): string
    {
        $decoded = base64_decode($encoded, true);
        $this->assertIsString($decoded);
        $this->assertSame(base64_encode($decoded), $encoded);
        return $decoded;
    }

    public function test_real_routes_filter_versions_and_emit_only_valid_group_members(): void
    {
        $this->node('legacy-HY','hysteria',['version'=>1]);
        $this->node('hy-two','hysteria',['version'=>2]);
        $this->node('reality-T','trojan',['tls'=>2,'reality_settings'=>['server_name'=>'cover.test','public_key'=>'pk','short_id'=>'ab']]);
        $this->node('ordinary-T','trojan',['tls'=>1]);
        $this->node('not-xhttp','vless',['network'=>'xhttp']);
        $this->node('valid-ws','vless',['network'=>'ws','network_settings'=>['path'=>'/ws']]);
        $this->node('重复💡,$proxies','shadowsocks',['cipher'=>'aes-128-gcm']);
        $this->node('重复💡,$proxies','vmess',['network'=>'tcp']);
        $this->node('DIRECT','anytls',[]);
        $this->node('Available','vless',['network'=>'tcp']);
        foreach ([
            ['Loon/3.1.2',false,false],['Loon/636',false,false],['Loon/3.1.3',true,false],
            ['Loon/3.2.1',true,false],['Loon/637',true,false],['Loon/969',true,false],
            ['Loon/970',true,true],['Loon/3.5.0',true,true],['Loon/3.5.0 (969)',true,false],
            ['Loon/1014 CFNetwork/3896 Darwin/27',true,true],['CFNetwork/3896',true,false]
        ] as [$ua,$hy,$reality]) {
            $r=$this->get('/s/'.$this->user->token.'?loon_nodes=1',['User-Agent'=>$ua])->assertOk();
            $body = $this->decodeNodeList($r->getContent());
            $this->assertSame($hy,str_contains($body,'hy-two=Hysteria2'),$ua);
            $this->assertSame($reality,str_contains($body,'reality-T=trojan'),$ua);
            foreach (['legacy-HY','not-xhttp'] as $name) $this->assertStringNotContainsString($name,$body);
            foreach (['valid-ws=VLESS','transport=ws','DIRECT (2)=anytls','Available (2)=VLESS','重复💡 $proxies (2)'] as $str) $this->assertStringContainsString($str,$body);
            $this->assertStringNotContainsString('VLESS,node.example,443,'.$this->user->uuid.',alterId',$body);
            $this->assertSame('text/plain; charset=utf-8',$r->headers->get('Content-Type'));
            $this->assertTrue($r->headers->hasCacheControlDirective('no-store'));
            $this->assertTrue($r->headers->hasCacheControlDirective('private'));
            $this->assertContains('User-Agent',$r->getVary());
            $this->assertSame('upload=12; download=34; total=10000',$r->headers->get('Subscription-Userinfo'));
            if ($ua === 'CFNetwork/3896') $this->assertStringContainsString('ordinary-T=trojan',$body);
        }
        $this->user->update(['expired_at'=>time()+3600]);
        $r=$this->get('/api/v1/client/subscribe?token='.$this->user->token.'&types=naive',['User-Agent'=>'Loon/1014'])->assertOk();
        $this->assertStringContainsString('Available = select,ALL_Filter', $r->getContent());
        $this->assertSame('', $this->get('/api/v1/client/subscribe?token='.$this->user->token.'&types=naive&loon_nodes=1')->assertOk()->getContent());
        $this->assertStringNotContainsString('node.example,443', $r->getContent());
        $this->assertStringContainsString('expire='.$this->user->expired_at,$r->headers->get('Subscription-Userinfo'));
        $this->user->update(['expired_at'=>time()-1]);
        $this->get('/s/'.$this->user->token,['User-Agent'=>'Loon/1014'])->assertForbidden();
        $this->get('/s/'.$this->user->token.'?loon_nodes=1')->assertForbidden();
    }

    public function test_full_profile_points_to_a_refreshable_per_user_source(): void
    {
        admin_setting(['subscribe_url' => '', 'app_url' => '']);
        $base = 'http://panel.test:8123/api/v1/client/subscribe';
        $url = $base.'?token='.$this->user->token.'&filter=Hong%20Kong&flag=loon';
        $profile = $this->get($url)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/^Xboard = ([^,\r\n]+),enabled=true$/m', $profile, $match));
        $source = $match[1];
        $this->assertStringStartsWith($base.'?', $source);
        parse_str(parse_url($source, PHP_URL_QUERY), $query);
        $this->assertSame($this->user->token, $query['token']);
        $this->assertSame('Hong Kong', $query['filter']);
        $this->assertSame('1', $query['loon_nodes']);
        $this->assertStringContainsString('HK_Filter = NameRegex, Xboard,', $profile);
        $this->assertSame('', $this->get($source)->assertOk()->getContent());

        $this->node('Hong Kong A','shadowsocks',['cipher'=>'aes-128-gcm']);
        $this->node('Tokyo B','shadowsocks',['cipher'=>'aes-128-gcm']);
        $body = $this->decodeNodeList($this->get($source)->assertOk()->getContent());
        $this->assertStringContainsString('Hong Kong A=Shadowsocks', $body);
        $this->assertStringNotContainsString('Tokyo B', $body);
        $this->assertStringNotContainsString('[Remote Proxy]', $body);
        $this->assertStringNotContainsString('[General]', $body);
        $this->assertSame($profile, $this->get($url)->assertOk()->getContent());
        $node = Server::where('name', 'Hong Kong A')->firstOrFail();
        $node->update(['name' => 'Hong Kong B']);
        $refreshed = $this->decodeNodeList($this->get($source)->assertOk()->getContent());
        $this->assertSame(str_replace('Hong Kong A=', 'Hong Kong B=', $body), $refreshed);
        $node->delete();
        $this->assertSame('', $this->get($source)->assertOk()->getContent());
        $this->assertSame($profile, $this->get($url)->assertOk()->getContent());

        $other = User::create(['uuid'=>'dcc2d877-c9b9-4acb-bff9-5e2caa33e857','token'=>str_repeat('c',32),
            'email'=>'second@example.test','password'=>'unused','group_id'=>2,'transfer_enable'=>10000,'expired_at'=>null]);
        $otherUrl = '/s/'.$other->token;
        $otherProfile = $this->get($otherUrl,['User-Agent'=>'Loon/1014'])->assertOk()->getContent();
        $this->assertStringContainsString($otherUrl.'?loon_nodes=1', $otherProfile);
        $this->assertStringNotContainsString($this->user->token, $otherProfile);
        $this->assertSame('', $this->get($otherUrl.'?loon_nodes=1')->assertOk()->getContent());
        $this->get('/s/'.str_repeat('d',32).'?loon_nodes=1')->assertForbidden();
    }

    public function test_reverse_proxy_renders_public_node_url_and_direct_rule(): void
    {
        admin_setting(['subscribe_url' => 'https://subscriptions.example.test:8443/edge']);
        $this->node('Hong Kong A', 'shadowsocks', ['cipher'=>'aes-128-gcm']);
        $this->node('Tokyo B', 'shadowsocks', ['cipher'=>'aes-128-gcm']);
        $origin = 'http://backend.test:8080';
        $token = $this->user->token;
        foreach (["/s/$token?", "/api/v1/client/subscribe?token=$token&"] as $endpoint) {
            $profile = $this->get($origin.$endpoint.'types=shadowsocks&filter=Hong%20Kong&flag=loon')->assertOk()->getContent();
            $this->assertSame(1, preg_match('/^Xboard = ([^,\r\n]+),enabled=true$/m', $profile, $match));
            $this->assertSame("https://subscriptions.example.test:8443/edge/s/$token", explode('?', $match[1])[0]);
            parse_str(parse_url($match[1], PHP_URL_QUERY), $query);
            $this->assertSame('1', $query['loon_nodes']);
            $this->assertSame('Hong Kong', $query['filter']);
            $this->assertSame('shadowsocks', $query['types']);
            $this->assertArrayNotHasKey('token', $query);
            $this->assertStringNotContainsString('DOMAIN,subscriptions.example.test,DIRECT', $profile);
            $this->assertStringNotContainsString('backend.test', $profile);
            // The reverse proxy removes its public /edge prefix and substitutes its upstream Host.
            $response = $this->get($origin.substr(parse_url($match[1], PHP_URL_PATH), strlen('/edge')).'?'.parse_url($match[1], PHP_URL_QUERY));
            $nodes = $this->decodeNodeList($response->assertOk()->getContent());
            $this->assertStringContainsString('Hong Kong A=Shadowsocks', $nodes);
            $this->assertStringNotContainsString('Tokyo B', $nodes);
        }
    }

    public function test_existing_inline_template_keeps_its_nodes(): void
    {
        admin_setting(['subscribe_url' => 'https://published.example.test:8443/edge']);
        SubscribeTemplate::setContent('loon', "[General]\n[Proxy]\n\$proxies\n[Proxy Group]\nAll = select,\$proxy_group\n[Rule]\nFINAL,All\n");
        $this->node('inline-A', 'shadowsocks', ['cipher'=>'aes-128-gcm']);
        $body = $this->get('http://origin.test/s/'.$this->user->token.'?flag=loon')->assertOk()->getContent();
        $this->assertStringContainsString('inline-A=Shadowsocks', $body);
        $this->assertStringNotContainsString("DOMAIN,published.example.test,DIRECT", $body);
        $this->assertStringContainsString("FINAL,All", $body);
        $this->assertStringNotContainsString('origin.test', $body);
        $this->assertStringNotContainsString('[Remote Proxy]', $body);
    }

    public function test_empty_dynamic_groups_still_reference_valid_policies(): void
    {
        $body="[General]\n[Proxy]\n\$proxies\nstatic = Shadowsocks,localhost,8000,aes-128-gcm,pw\n[Proxy Group]\nA = url-test,\$proxy_group,url=https://test.example\nB = fallback,static,\$proxy_group,interval=30\n[Rule]\nFINAL,A";
        $result=LoonTemplate::render(LoonTemplate::compile($body),[],'panel.test');
        $this->assertStringContainsString("A = select,REJECT\nB = fallback,static,interval=30",$result);
    }

    public function test_p1_2_transports_httpupgrade_obfs_encryption_and_field_encoding(): void
    {
        $this->node('vmess-tcp-plain', 'vmess', ['network' => 'tcp']);
        $this->node('vmess-tcp-http', 'vmess', ['network' => 'tcp', 'network_settings' => ['header' => ['type' => 'http', 'request' => ['path' => ['/v'], 'headers' => ['Host' => ['cdn.test']]]]]]);
        $this->node('vmess-xhttp', 'vmess', ['network' => 'xhttp']);
        $this->node('vmess-kcp', 'vmess', ['network' => 'kcp']);
        $this->node('trojan-xhttp', 'trojan', ['network' => 'xhttp', 'tls' => 1]);
        $this->node('trojan-kcp', 'trojan', ['network' => 'kcp', 'tls' => 1]);
        $this->node('vless-quic', 'vless', ['network' => 'quic', 'tls' => 1]);
        $this->node('hu-host-only', 'vmess', ['network' => 'httpupgrade', 'network_settings' => ['path' => '/hu', 'host' => 'hu-only.test']]);
        $this->node('hu-legacy-host', 'vmess', ['network' => 'httpupgrade', 'network_settings' => ['path' => '/hu2', 'headers' => ['Host' => 'legacy-hu.test']]]);
        $this->node('hu-both-hosts', 'vmess', ['network' => 'httpupgrade', 'network_settings' => ['path' => '/hu3', 'host' => 'winner.test', 'headers' => ['Host' => 'loser.test']]]);
        $this->node('hu-extra-hdr', 'vmess', ['network' => 'httpupgrade', 'network_settings' => ['host' => 'ok.test', 'headers' => ['Host' => 'ok.test', 'X-Custom' => '1']]]);

        $this->node('hy2-plain', 'hysteria', ['version' => 2, 'tls' => ['server_name' => 'hy.test']]);
        $this->node('hy2-salamander', 'hysteria', ['version' => 2, 'obfs' => ['open' => true, 'type' => 'salamander', 'password' => 'obfs-secret']]);
        $this->node('hy2-empty-obfs', 'hysteria', ['version' => 2, 'obfs' => ['open' => true, 'type' => 'salamander', 'password' => '']]);
        $this->node('hy2-gecko', 'hysteria', ['version' => 2, 'obfs' => ['open' => true, 'type' => 'gecko', 'password' => 'gecko-pw']]);
        $this->node('hy2-unknown-obfs', 'hysteria', ['version' => 2, 'obfs' => ['open' => true, 'type' => 'other', 'password' => 'pw']]);

        $this->node('vless-enc-off', 'vless', ['network' => 'tcp', 'encryption' => ['enabled' => false, 'encryption' => 'mlkem', 'decryption' => 'priv']]);
        $this->node('vless-enc-none', 'vless', ['network' => 'tcp', 'encryption' => ['enabled' => true, 'encryption' => 'none', 'decryption' => 'priv']]);
        $this->node('vless-enc-on', 'vless', ['network' => 'tcp', 'encryption' => ['enabled' => true, 'encryption' => 'mlkem768.key', 'decryption' => 'secret-decryption-key']]);
        $this->node('vless-enc-missing', 'vless', ['network' => 'tcp', 'encryption' => ['enabled' => true, 'encryption' => '']]);

        $this->node('ss-comma-pw', 'shadowsocks', ['cipher' => 'aes-128-gcm']);
        Server::where('name', 'ss-comma-pw')->update(['port' => 8388]);
        $commaNode = Server::create(['name' => 'comma-ws', 'type' => 'vless', 'host' => 'node.example', 'port' => 443, 'server_port' => 443,
            'group_ids' => [1], 'show' => true, 'enabled' => true, 'rate' => 1,
            'protocol_settings' => ['network' => 'ws', 'tls' => 1, 'tls_settings' => ['server_name' => 'sni.test'],
                'network_settings' => ['path' => '/ws?a=1,2&b=中文', 'headers' => ['Host' => 'ws.test']]]]);
        $badQuote = Server::create(['name' => 'quote-node', 'type' => 'trojan', 'host' => 'node.example', 'port' => 443, 'server_port' => 443,
            'group_ids' => [1], 'show' => true, 'enabled' => true, 'rate' => 1,
            'protocol_settings' => ['tls' => 1, 'tls_settings' => ['server_name' => 'bad"quote.test']]]);
        $afterQuote = Server::create(['name' => 'quote-node', 'type' => 'trojan', 'host' => 'node.example', 'port' => 443, 'server_port' => 443,
            'group_ids' => [1], 'show' => true, 'enabled' => true, 'rate' => 1,
            'protocol_settings' => ['tls' => 1, 'tls_settings' => ['server_name' => 'good.test']]]);

        $res = $this->get('/s/'.$this->user->token.'?loon_nodes=1', ['User-Agent' => 'Loon/1014'])->assertOk();
        $body = $this->decodeNodeList($res->getContent());

        foreach (['vmess-tcp-plain=vmess', 'vmess-tcp-http=vmess', 'transport=http', 'hu-host-only=vmess', 'host=hu-only.test',
            'hu-legacy-host=vmess', 'host=legacy-hu.test', 'hu-both-hosts=vmess', 'host=winner.test',
            'hy2-plain=Hysteria2', 'hy2-salamander=Hysteria2', 'salamander-password=obfs-secret',
            'hy2-gecko=Hysteria2', 'gecko-password=gecko-pw',
            'vless-enc-off=VLESS', 'vless-enc-none=VLESS',
            'comma-ws=VLESS', 'path="/ws?a=1,2&b=中文"', 'quote-node=trojan'] as $expected) {
            $this->assertStringContainsString($expected, $body);
        }
        $this->assertStringNotContainsString('quote-node (2)', $body);
        foreach (['vmess-xhttp', 'vmess-kcp', 'trojan-xhttp', 'trojan-kcp', 'vless-quic', 'hu-extra-hdr',
            'hy2-empty-obfs', 'hy2-unknown-obfs', 'vless-enc-on', 'vless-enc-missing',
            'secret-decryption-key', 'loser.test', 'bad"quote'] as $excluded) {
            $this->assertStringNotContainsString($excluded, $body);
        }
        $this->assertNotNull($commaNode->id);
        $this->assertNotNull($badQuote->id);
        $this->assertNotNull($afterQuote->id);

        // Comma password & inline $proxies mode
        $commaPwLine = \App\Protocols\Loon::buildShadowsocks('pass,word=1', ['name' => 'ss-pw', 'host' => 'node.example', 'port' => 443, 'protocol_settings' => ['cipher' => 'aes-128-gcm']]);
        $this->assertStringContainsString('"pass,word=1"', $commaPwLine);
        $this->assertSame('', \App\Protocols\Loon::buildTrojan("pw\nline", ['name' => 'nl', 'host' => 'node.example', 'port' => 443, 'protocol_settings' => ['tls' => 1]]));
    }

    public function test_p2_3_loon_template_filters_comments_proxy_group_and_cache_version(): void
    {
        Sanctum::actingAs($this->user);
        $validTemplate = <<<'CONF'
[General]
ipv6 = true

[Proxy]
; inline comment
# hash comment

[Remote Filter]
; forward reference before [Remote Proxy]
AllFilter = NodeSelect, Xboard
KwFilter = NameKeyword, Xboard, FilterKey = "HK,节点=1"
MultiFilter = NameRegex, Xboard, Backup, FilterKey = "(?i)(JP|日本)"
LocalUnused = NodeSelect

[Remote Proxy]
Xboard = $loon_nodes_url,enabled=true
Backup = https://other.example.test/sub,enabled=true

[Proxy Group]
PROXY = select, AllFilter, KwFilter, MultiFilter

[Rule]
; comment in rule
FINAL,PROXY
CONF;

        $this->postJson("$this->api/save", [$this->key => $validTemplate])->assertOk();
        $this->node('PROXY', 'shadowsocks', ['cipher' => 'aes-128-gcm']);
        $this->node('HK-1', 'shadowsocks', ['cipher' => 'aes-128-gcm']);

        $profile = $this->get('/s/'.$this->user->token.'?flag=loon', ['User-Agent' => 'Loon/1014'])->assertOk()->getContent();
        $this->assertStringContainsString('PROXY = select, AllFilter, KwFilter, MultiFilter', $profile);
        $this->assertStringContainsString('AllFilter = NodeSelect, Xboard', $profile);
        $nodes = $this->decodeNodeList($this->get('/s/'.$this->user->token.'?loon_nodes=1', ['User-Agent' => 'Loon/1014'])->assertOk()->getContent());
        $this->assertStringContainsString('PROXY (2)=Shadowsocks', $nodes);

        // Misspelled source Xborad alongside valid Xboard must return 422 with field & exact line number
        $badSource = str_replace('MultiFilter = NameRegex, Xboard, Backup', 'MultiFilter = NameRegex, Xborad, Backup', $validTemplate);
        $res = $this->postJson("$this->api/save", [$this->key => $badSource])->assertUnprocessable()->assertJsonValidationErrors($this->key);
        $msg = $res->json("errors.{$this->key}.0");
        $this->assertStringContainsString('line 12', $msg);
        $this->assertSame($validTemplate, SubscribeTemplate::whereName('loon')->value('content'));

        // Stale v2 Redis cache must not bypass v3 compiler
        \Illuminate\Support\Facades\Cache::store('redis')->put('subscribe_template:loon:remote-nodes:v2', ['stale' => true], 3600);
        \Illuminate\Support\Facades\Cache::store('redis')->forget(LoonTemplate::CACHE_KEY);
        $this->assertSame('custom', LoonTemplate::state()['source']);

        // Third-party only source fails
        $thirdPartyOnly = str_replace('PROXY = select, AllFilter, KwFilter, MultiFilter', 'PROXY = select, Backup', $validTemplate);
        $this->postJson("$this->api/save", [$this->key => $thirdPartyOnly])->assertUnprocessable()->assertJsonValidationErrors($this->key);

        // Inline mode with NameKeyword/NodeSelect
        $inlineTemplate = "[General]\nipv6 = true\n[Proxy]\n\$proxies\n[Remote Filter]\nSel = NodeSelect\nKw = NameKeyword, FilterKey = \"HK\"\n[Proxy Group]\nPROXY = select, Sel, Kw\n[Rule]\nFINAL,PROXY\n";
        $this->postJson("$this->api/save", [$this->key => $inlineTemplate])->assertOk();
        $inlineOut = $this->get('/s/'.$this->user->token.'?flag=loon', ['User-Agent' => 'Loon/1014'])->assertOk()->getContent();
        $this->assertStringContainsString('PROXY (2)=Shadowsocks', $inlineOut);

        // Unknown-version Trojan Reality remains filtered on both inline full-profile and loon_nodes=1
        $this->node('reality-T', 'trojan', ['tls' => 2, 'reality_settings' => ['server_name' => 'cover.test', 'public_key' => 'pk', 'short_id' => 'ab']]);
        $inlineNoVer = $this->get('/s/'.$this->user->token.'?flag=loon')->assertOk()->getContent();
        $this->assertStringNotContainsString('reality-T=trojan', $inlineNoVer);
    }

    public function test_hy2_port_hopping_and_nodelist_alias(): void
    {
        $hy2Hop = [
            'name' => 'hy2-hop',
            'type' => 'hysteria',
            'host' => 'hop.example.test',
            'port' => 20000,
            'ports' => '20000-30000',
            'password' => 'secret-pw',
            'protocol_settings' => [
                'version' => 2,
                'hop_interval' => 45,
                'tls' => ['server_name' => 'hop.example.test'],
            ],
        ];
        $line = \App\Protocols\Loon::buildHysteria('secret-pw', $hy2Hop, $this->user);
        $this->assertStringContainsString('server-ports=20000:30000', $line);
        $this->assertStringContainsString('hop-interval=45', $line);

        foreach (['', '   '] as $emptyPorts) {
            $emptyLine = \App\Protocols\Loon::buildHysteria('secret-pw', array_merge($hy2Hop, ['ports' => $emptyPorts]), $this->user);
            $this->assertStringNotContainsString('server-ports=', $emptyLine);
            $this->assertStringNotContainsString('hop-interval=', $emptyLine);
        }

        Server::create([
            'name' => 'hy2-route-hop',
            'type' => 'hysteria',
            'host' => 'hop-route.example.test',
            'port' => '20000-30000',
            'server_port' => 20000,
            'group_ids' => [1],
            'show' => true,
            'enabled' => true,
            'rate' => 1,
            'protocol_settings' => [
                'version' => 2,
                'hop_interval' => 45,
                'hy2_settings' => ['port_range' => '20000-30000'],
                'tls' => ['server_name' => 'hop-route.example.test'],
            ],
        ]);
        $this->node('ss-alias', 'shadowsocks', ['cipher' => 'aes-128-gcm']);

        $loonNodes = $this->get('/s/'.$this->user->token.'?loon_nodes=1', ['User-Agent' => 'Loon/1014'])->assertOk()->getContent();
        $nodelist = $this->get('/s/'.$this->user->token.'?nodelist=1', ['User-Agent' => 'Loon/1014'])->assertOk()->getContent();
        $this->assertSame($loonNodes, $nodelist);
        $decoded = $this->decodeNodeList($nodelist);
        $this->assertStringContainsString('ss-alias=Shadowsocks', $decoded);
        $this->assertStringContainsString('server-ports=20000:30000', $decoded);
        $this->assertStringContainsString('hop-interval=45', $decoded);

        $apiLoonNodes = $this->get('/api/v1/client/subscribe?token='.$this->user->token.'&loon_nodes=1', ['User-Agent' => 'Loon/1014'])->assertOk()->getContent();
        $apiNodelist = $this->get('/api/v1/client/subscribe?token='.$this->user->token.'&nodelist=1', ['User-Agent' => 'Loon/1014'])->assertOk()->getContent();
        $this->assertSame($apiLoonNodes, $apiNodelist);
    }

    public function test_node_name_sanitization_keeps_inline_brackets_and_hash_while_blocking_injection(): void
    {
        $this->node('TW01 | Relay #Beast [1.1x]', 'shadowsocks', ['cipher' => 'aes-128-gcm']);
        $this->node('[Proxy]Fake', 'shadowsocks', ['cipher' => 'aes-128-gcm']);
        $this->node('#CommentNode', 'shadowsocks', ['cipher' => 'aes-128-gcm']);
        $this->node('  ; # [Leading', 'shadowsocks', ['cipher' => 'aes-128-gcm']);
        $this->node("Bad,Name=1\"test;line\r\nend", 'shadowsocks', ['cipher' => 'aes-128-gcm']);
        $this->node('### ; [[[', 'shadowsocks', ['cipher' => 'aes-128-gcm']);

        $remoteBody = $this->decodeNodeList(
            $this->get('/s/'.$this->user->token.'?loon_nodes=1', ['User-Agent' => 'Loon/1014'])->assertOk()->getContent()
        );

        SubscribeTemplate::setContent('loon', "[General]\n[Proxy]\n\$proxies\n[Proxy Group]\nAll = select,\$proxy_group\n[Rule]\nFINAL,All\n");
        $inlineBody = $this->get('/s/'.$this->user->token.'?flag=loon', ['User-Agent' => 'Loon/1014'])->assertOk()->getContent();

        foreach ([$remoteBody, $inlineBody] as $body) {
            $this->assertStringContainsString('TW01 | Relay #Beast [1.1x]=Shadowsocks', $body);
            $this->assertStringContainsString('Proxy]Fake=Shadowsocks', $body);
            $this->assertStringContainsString('CommentNode=Shadowsocks', $body);
            $this->assertStringContainsString('Leading=Shadowsocks', $body);
            $this->assertStringContainsString('Bad Name 1 test line  end=Shadowsocks', $body);
            $this->assertStringContainsString('Node=Shadowsocks', $body);
            $this->assertDoesNotMatchRegularExpression('/^\[Proxy\]Fake=/m', $body);
            $this->assertDoesNotMatchRegularExpression('/^#CommentNode=/m', $body);
        }
        $this->assertStringContainsString(
            'All = select,TW01 | Relay #Beast [1.1x],Proxy]Fake,CommentNode,Leading,Bad Name 1 test line  end,Node',
            $inlineBody
        );
    }
}

