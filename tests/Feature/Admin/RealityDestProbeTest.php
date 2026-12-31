<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Support\RealityDestProber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RealityDestProbeTest extends TestCase
{
    use RefreshDatabase;

    private string $api;
    private User $admin;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->api = '/api/v2/' . hash('crc32b', config('app.key')) . '/server/manage/probeRealityDest';
        $this->admin = User::create([
            'uuid' => '44444444-4444-4444-8444-444444444444',
            'token' => str_repeat('c', 32),
            'email' => 'admin-reality-probe@example.test',
            'password' => 'unused',
            'group_id' => 1,
            'u' => 0,
            'd' => 0,
            'transfer_enable' => 10000,
            'expired_at' => null,
            'is_admin' => true,
        ]);
        $this->user = User::create([
            'uuid' => '55555555-5555-4555-8555-555555555555',
            'token' => str_repeat('d', 32),
            'email' => 'user-reality-probe@example.test',
            'password' => 'unused',
            'group_id' => 1,
            'u' => 0,
            'd' => 0,
            'transfer_enable' => 10000,
            'expired_at' => null,
            'is_admin' => false,
        ]);
    }

    public function test_probe_endpoint_requires_admin_auth(): void
    {
        $this->postJson($this->api, ['dest' => 'dl.google.com:443'])->assertForbidden();

        Sanctum::actingAs($this->user);
        $this->postJson($this->api, ['dest' => 'dl.google.com:443'])->assertForbidden();
    }

    public function test_probe_endpoint_validates_empty_and_malformed_targets(): void
    {
        Sanctum::actingAs($this->admin);

        $this->postJson($this->api, [])->assertUnprocessable();
        $this->postJson($this->api, ['dest' => 'https://dl.google.com/path'])->assertUnprocessable();
        $this->postJson($this->api, ['dest' => 'dl.google.com:99999'])->assertUnprocessable();
        $this->postJson($this->api, ['dest' => 'dl.google.com', 'server_port' => 0])->assertUnprocessable();
    }

    public function test_ssrf_blocks_local_private_special_ips_and_private_dns_without_running_probe(): void
    {
        $called = false;
        $prober = new RealityDestProber(
            dnsResolver: static function (string $host): array {
                return match ($host) {
                    'rebind.example.test' => ['93.184.216.34', '127.0.0.1'],
                    'fakeip.example.test' => ['198.18.1.65'],
                    default => [],
                };
            },
            commandRunner: static function () use (&$called): array {
                $called = true;
                return ['ok' => true];
            },
        );

        $directTargets = [
            '127.0.0.1:8443',
            'localhost:443',
            'sub.local:443',
            'service.internal:443',
            '10.0.0.1:443',
            '100.64.0.1:443',
            '169.254.169.254:443',
            '192.168.1.1:443',
            '[::1]:443',
            '[::ffff:127.0.0.1]:443',
            '[fe80::1]:443',
            '[fc00::1]:443',
        ];

        foreach ($directTargets as $target) {
            $res = $prober->probe($target, 'www.apple.com');
            $this->assertSame('unusable', $res['status'], $target);
            $this->assertSame(['private_address'], $res['issues'], $target);
            $this->assertArrayNotHasKey('latency', $res);
            $this->assertArrayNotHasKey('latency_ms', $res);
        }

        foreach (['rebind.example.test:443', 'fakeip.example.test:443'] as $target) {
            $res = $prober->probe($target, 'www.apple.com');
            $this->assertSame('unusable', $res['status'], $target);
            $this->assertSame(['resolved_private_address'], $res['issues'], $target);
            $this->assertArrayNotHasKey('latency', $res);
            $this->assertArrayNotHasKey('latency_ms', $res);
        }

        $this->assertFalse($called, 'commandRunner must never execute for blocked SSRF targets');
    }

    public function test_parses_usable_openssl_35_tls13_h2_x25519mlkem768_response_and_falls_back_ports(): void
    {
        $leafPem = $this->generateSelfSignedPem('*.google.com', 'Google Trust Services', 30);
        $interPem = $this->generateSelfSignedPem('Google Trust Services CA', 'Google Trust Services', 365);

        $sampleOutput = <<<OUT
Connecting to 142.250.1.1
---
Certificate chain
 0 s:CN = *.google.com
   i:O = Google Trust Services
{$leafPem}
 1 s:CN = Google Trust Services CA
   i:O = Google Trust Services
{$interPem}
---
Peer Temp Key: X25519MLKEM768, 1216 bits
---
New, TLSv1.3, Cipher is TLS_AES_256_GCM_SHA384
Protocol: TLSv1.3
ALPN protocol: h2
Verify return code: 0 (ok)
---
OUT;

        $prober = new RealityDestProber(
            dnsResolver: static fn () => ['142.250.1.1'],
            commandRunner: static function (string $ip, int $port, ?string $sni) use ($sampleOutput): array {
                return (new RealityDestProber())->parseOpenSslOutput($sampleOutput);
            },
        );

        $this->app->instance(RealityDestProber::class, $prober);
        Sanctum::actingAs($this->admin);

        // Dest with explicit port
        $res = $this->postJson($this->api, [
            'dest' => 'dl.google.com:443',
            'server_name' => 'dl.google.com',
            'server_port' => 8443,
        ])->assertOk();

        $data = $res->json('data');
        $this->assertSame('usable', $data['status'], json_encode($data, JSON_UNESCAPED_UNICODE));
        $this->assertSame('dl.google.com:443', $data['target']);
        $this->assertSame('dl.google.com', $data['sni']);
        $this->assertSame('1.3', $data['tls_version']);
        $this->assertSame('h2', $data['alpn']);
        $this->assertSame('X25519MLKEM768', $data['key_exchange']);
        $this->assertSame('*.google.com', $data['cert_subject']);
        $this->assertSame('Google Trust Services', $data['cert_issuer']);
        $this->assertNotEmpty($data['cert_valid_to']);
        $this->assertGreaterThan(500, $data['cert_chain_bytes']);
        $this->assertTrue($data['cert_verified']);
        $this->assertTrue($data['sni_matched']);
        $this->assertSame([], $data['issues']);
        $this->assertArrayNotHasKey('latency', $data);
        $this->assertArrayNotHasKey('latency_ms', $data);

        // Dest without port falls back to server_port
        $fallbackPort = $prober->probe('dl.google.com', 'dl.google.com', 8443);
        $this->assertSame('dl.google.com:8443', $fallbackPort['target']);

        // Blank dest falls back to server_name:443
        $fallbackHost = $prober->probe('', 'dl.google.com', null);
        $this->assertSame('dl.google.com:443', $fallbackHost['target']);
    }

    public function test_certificate_verification_distinguishes_missing_results_from_failed_checks(): void
    {
        $leaf = $this->generateSelfSignedPem('dest.example.test', 'Test CA', 30);
        $output = "{$leaf}\nProtocol: TLSv1.3\nALPN protocol: h2\n";
        $parser = new RealityDestProber();

        foreach ([
            ['Verify return code: 0 (ok)', true, []],
            ['Verify return code: 18 (self-signed certificate)', false, ['cert_untrusted']],
            ['', null, ['cert_not_verified']],
        ] as [$line, $verified, $issues]) {
            $parsed = $parser->parseOpenSslOutput($output . $line);
            $this->assertSame($verified, $parsed['cert_verified']);
            $prober = new RealityDestProber(
                dnsResolver: static fn () => ['93.184.216.34'],
                commandRunner: static fn () => $parsed,
            );
            $result = $prober->probe('dest.example.test');
            $this->assertSame($verified, $result['cert_verified']);
            $this->assertSame($issues, $result['issues']);
            $this->assertSame($verified === true ? 'usable' : 'warning', $result['status']);
        }
    }

    public function test_stream_without_chain_verification_warns_without_claiming_distrust(): void
    {
        $leaf = $this->generateSelfSignedPem('dest.example.test', 'Test CA', 30);
        $prober = new RealityDestProber(
            dnsResolver: static fn () => ['93.184.216.34'],
            commandRunner: static fn () => [
                'ok' => true,
                'tls_version' => '1.3',
                'alpn' => 'h2',
                'cert_verified' => null,
                'certs' => [$leaf],
            ],
        );

        $this->app->instance(RealityDestProber::class, $prober);
        Sanctum::actingAs($this->admin);
        $this->postJson($this->api, ['dest' => 'dest.example.test'])
            ->assertOk()
            ->assertJsonStructure(['data' => ['cert_verified']])
            ->assertJsonPath('data.cert_verified', null)
            ->assertJsonPath('data.status', 'warning')
            ->assertJsonPath('data.issues', ['cert_not_verified']);
    }

    public function test_classifies_tls12_non_x25519_alpn_wildcard_mismatch_and_expired_cert(): void
    {
        $validLeaf = $this->generateSelfSignedPem('*.google.com', 'Test CA', 30);
        $shortLivedLeaf = $this->generateSelfSignedPem('*.google.com', 'Test CA', 1);

        $makeProber = static fn (array $result) => new RealityDestProber(
            dnsResolver: static fn () => ['93.184.216.34'],
            commandRunner: static fn () => $result,
        );

        // TLS 1.2 -> unusable
        $r1 = $makeProber([
            'ok' => true,
            'tls_version' => '1.2',
            'alpn' => 'h2',
            'key_exchange' => 'X25519',
            'cert_verified' => true,
            'certs' => [$validLeaf],
        ])->probe('dl.google.com:443', 'dl.google.com');
        $this->assertSame('unusable', $r1['status']);
        $this->assertContains('tls_not_1_3', $r1['issues']);

        // P-256 key exchange -> unusable
        $r2 = $makeProber([
            'ok' => true,
            'tls_version' => '1.3',
            'alpn' => 'h2',
            'key_exchange' => 'P-256',
            'cert_verified' => true,
            'certs' => [$validLeaf],
        ])->probe('dl.google.com:443', 'dl.google.com');
        $this->assertSame('unusable', $r2['status']);
        $this->assertContains('key_exchange_not_x25519', $r2['issues']);

        // ALPN http/1.1 -> warning
        $r3 = $makeProber([
            'ok' => true,
            'tls_version' => '1.3',
            'alpn' => 'http/1.1',
            'key_exchange' => 'X25519',
            'cert_verified' => true,
            'certs' => [$validLeaf],
        ])->probe('dl.google.com:443', 'dl.google.com');
        $this->assertSame('warning', $r3['status']);
        $this->assertContains('alpn_not_h2', $r3['issues']);

        // Multi-level subdomain mismatch against *.google.com -> warning
        $r4 = $makeProber([
            'ok' => true,
            'tls_version' => '1.3',
            'alpn' => 'h2',
            'key_exchange' => 'X25519',
            'cert_verified' => true,
            'certs' => [$validLeaf],
        ])->probe('a.b.google.com:443', 'a.b.google.com');
        $this->assertSame('warning', $r4['status']);
        $this->assertFalse($r4['sni_matched']);
        $this->assertContains('sni_mismatch', $r4['issues']);

        // Expired cert -> unusable
        $this->travel(2)->days();
        $r5 = $makeProber([
            'ok' => true,
            'tls_version' => '1.3',
            'alpn' => 'h2',
            'key_exchange' => 'X25519',
            'cert_verified' => true,
            'certs' => [$shortLivedLeaf],
        ])->probe('dl.google.com:443', 'dl.google.com');
        $this->assertSame('unusable', $r5['status']);
        $this->assertContains('cert_expired', $r5['issues']);
        $this->travelBack();
    }

    public function test_treats_openssl_35_failed_handshake_with_placeholder_protocol_as_handshake_failed(): void
    {
        $failedOpenSsl35 = <<<OUT
Connecting to 95.101.193.107
CONNECTED(00000003)
284BE072D8780000:error:0A000126:SSL routines::unexpected eof while reading:ssl/record/rec_layer_s3.c:698:
---
no peer certificate available
---
No client certificate CA names sent
Negotiated TLS1.3 group: <NULL>
---
SSL handshake has read 0 bytes and written 1590 bytes
Verification: OK
---
New, (NONE), Cipher is (NONE)
Protocol: TLSv1.3
This TLS version forbids renegotiation.
No ALPN negotiated
Early data was not sent
Verify return code: 0 (ok)
---
OUT;

        $prober = new RealityDestProber(
            dnsResolver: static fn () => ['95.101.193.107'],
            commandRunner: static fn () => (new RealityDestProber())->parseOpenSslOutput($failedOpenSsl35),
        );

        $this->assertSame(
            ['ok' => false, 'error' => 'handshake_failed'],
            $prober->parseOpenSslOutput($failedOpenSsl35)
        );

        $probeRes = $prober->probe('learn.microsoft.com:443', 'nonexistent-sni-test-xyz.invalid');
        $this->assertSame('unusable', $probeRes['status']);
        $this->assertSame(['handshake_failed'], $probeRes['issues']);
        $this->assertNull($probeRes['tls_version']);
        $this->assertNull($probeRes['alpn']);
        $this->assertNull($probeRes['key_exchange']);
        $this->assertNull($probeRes['cert_subject']);
        $this->assertNull($probeRes['cert_verified']);
        $this->assertNull($probeRes['sni_matched']);

        // Legacy `Cipher : 0000` with `Protocol : TLSv1.3` and no certs -> handshake_failed
        $legacyFailed = "CONNECTED(00000003)\n---\nProtocol  : TLSv1.3\nCipher    : 0000\nVerify return code: 0 (ok)\n";
        $this->assertSame(
            ['ok' => false, 'error' => 'handshake_failed'],
            $prober->parseOpenSslOutput($legacyFailed)
        );

        // Connection failure takes precedence even if trailing boilerplate is present
        $connRefused = "connect:errno=111\nConnection refused\nProtocol: TLSv1.3\nNew, (NONE), Cipher is (NONE)\n";
        $this->assertSame(
            ['ok' => false, 'error' => 'connect_failed'],
            $prober->parseOpenSslOutput($connRefused)
        );

        // Valid handshake whose group reports `<NULL>` parses key_exchange as null
        $leafPem = $this->generateSelfSignedPem('example.com', 'Test CA', 30);
        $validNullGroup = <<<OUT
Certificate chain
 0 s:CN = example.com
   i:O = Test CA
{$leafPem}
---
Negotiated TLS1.3 group: <NULL>
---
New, TLSv1.3, Cipher is TLS_AES_256_GCM_SHA384
Protocol: TLSv1.3
ALPN protocol: h2
Verify return code: 0 (ok)
---
OUT;
        $parsedValid = $prober->parseOpenSslOutput($validNullGroup);
        $this->assertTrue($parsedValid['ok']);
        $this->assertSame('1.3', $parsedValid['tls_version']);
        $this->assertSame('h2', $parsedValid['alpn']);
        $this->assertNull($parsedValid['key_exchange']);
    }

    private function generateSelfSignedPem(string $cn, string $issuerOrg, int $daysValid): string
    {
        $privKey = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        $dn = [
            'organizationName' => $issuerOrg,
            'commonName' => $cn,
        ];
        $extFile = tempnam(sys_get_temp_dir(), 'xboard_ext_');
        file_put_contents(
            $extFile,
            "[req]\ndistinguished_name=dn\n[dn]\n[v3_req]\nsubjectAltName=DNS:{$cn}\n"
        );
        $config = [
            'digest_alg' => 'sha256',
            'config' => $extFile,
            'x509_extensions' => 'v3_req',
        ];

        $csr = openssl_csr_new($dn, $privKey, $config);
        $cert = openssl_csr_sign($csr, null, $privKey, $daysValid, $config);
        @unlink($extFile);

        $pem = '';
        openssl_x509_export($cert, $pem);
        return trim($pem);
    }
}
