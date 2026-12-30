<?php

namespace Tests\Unit\Support;

use App\Support\ClientIp;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;

class ClientIpTest extends TestCase
{
    protected function tearDown(): void
    {
        ClientIp::resetGeoIpReaders();
        ClientIp::setTrustedFrontProxiesOverride(null);
        putenv('TRUSTED_FRONT_PROXIES');
        parent::tearDown();
    }

    public function test_resolve_prioritizes_proxy_headers(): void
    {
        ClientIp::setTrustedFrontProxiesOverride([]);

        $request = Request::create('/', 'GET', [], [], [], [
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.10',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.2, 198.51.100.3',
            'HTTP_X_REAL_IP' => '192.0.2.5',
        ]);
        $this->assertSame('203.0.113.10', ClientIp::resolve($request));

        // Walk X-Forwarded-For from right to left to prevent client prefix spoofing
        $request2 = Request::create('/', 'GET', [], [], [], [
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => 'invalid, 198.51.100.7, 198.51.100.8',
            'HTTP_X_REAL_IP' => '192.0.2.5',
        ]);
        $this->assertSame('198.51.100.8', ClientIp::resolve($request2));

        $request3 = Request::create('/', 'GET', [], [], [], [
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_REAL_IP' => '192.0.2.9',
        ]);
        $this->assertSame('192.0.2.9', ClientIp::resolve($request3));

        $request4 = Request::create('/', 'GET', [], [], [], [
            'REMOTE_ADDR' => '192.0.2.15',
        ]);
        $this->assertSame('192.0.2.15', ClientIp::resolve($request4));
    }

    public function test_resolve_handles_untrusted_peer_and_front_proxy_via_cloudflare(): void
    {
        ClientIp::setTrustedFrontProxiesOverride(['198.51.100.83', '2001:db8:cafe::/48']);

        // Untrusted remote IP must ignore all spoofed forwarding headers
        $untrusted = Request::create('/', 'GET', [], [], [], [
            'REMOTE_ADDR' => '203.0.113.50',
            'HTTP_CF_CONNECTING_IP' => '1.1.1.1',
            'HTTP_X_FORWARDED_FOR' => '8.8.8.8',
            'HTTP_X_REAL_IP' => '9.9.9.9',
        ]);
        $this->assertSame('203.0.113.50', ClientIp::resolve($untrusted));

        // Direct Cloudflare visitor (CF-Connecting-IP not in trusted_front_proxies)
        $directCf = Request::create('/', 'GET', [], [], [], [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_CF_CONNECTING_IP' => '203.0.113.77',
            'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 203.0.113.77, 172.68.10.5',
        ]);
        $this->assertSame('203.0.113.77', ClientIp::resolve($directCf));

        // Front proxy -> Cloudflare -> origin with spoofed X-Forwarded-For prefix
        $viaFrontProxy = Request::create('/', 'GET', [], [], [], [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_CF_CONNECTING_IP' => '198.51.100.83',
            'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 203.0.113.99, 198.51.100.83, 172.68.10.5, 2606:4700::1234',
            'HTTP_X_REAL_IP' => '172.18.0.1',
        ]);
        $this->assertSame('203.0.113.99', ClientIp::resolve($viaFrontProxy));

        // Front proxy matching IPv6 CIDR -> Cloudflare -> origin
        $viaFrontProxyV6 = Request::create('/', 'GET', [], [], [], [
            'REMOTE_ADDR' => '172.18.0.1',
            'HTTP_CF_CONNECTING_IP' => '2001:db8:cafe::10',
            'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 192.0.2.88, 2001:db8:cafe::10, 2400:cb00::5',
        ]);
        $this->assertSame('192.0.2.88', ClientIp::resolve($viaFrontProxyV6));

        // Without CF-Connecting-IP, skip trusted proxies from right to left
        $noCf = Request::create('/', 'GET', [], [], [], [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 203.0.113.66, 198.51.100.83, 10.0.0.2',
        ]);
        $this->assertSame('203.0.113.66', ClientIp::resolve($noCf));

        // When X-Forwarded-For only contains trusted proxies, fall back to valid X-Real-IP
        $onlyTrustedXff = Request::create('/', 'GET', [], [], [], [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '10.0.0.2, 198.51.100.83, 172.68.10.5',
            'HTTP_X_REAL_IP' => '203.0.113.45',
        ]);
        $this->assertSame('203.0.113.45', ClientIp::resolve($onlyTrustedXff));
    }

    public function test_proxy_list_parsing_validation_and_cidr_matching(): void
    {
        $parsed = ClientIp::parseProxyList("203.0.113.10, 203.0.113.0/24\n203.0.113.10   2001:db8::/32");
        $this->assertSame(['203.0.113.10', '203.0.113.0/24', '2001:db8::/32'], $parsed);

        $this->assertTrue(ClientIp::isValidIpOrCidr('203.0.113.10'));
        $this->assertTrue(ClientIp::isValidIpOrCidr('203.0.113.0/24'));
        $this->assertTrue(ClientIp::isValidIpOrCidr('2001:db8::1'));
        $this->assertTrue(ClientIp::isValidIpOrCidr('2001:db8::/32'));
        $this->assertFalse(ClientIp::isValidIpOrCidr('999.999.999.999'));
        $this->assertFalse(ClientIp::isValidIpOrCidr('203.0.113.0/33'));
        $this->assertFalse(ClientIp::isValidIpOrCidr('2001:db8::/129'));
        $this->assertFalse(ClientIp::isValidIpOrCidr('not-an-ip'));

        $this->assertSame(
            ['bad-entry', '203.0.113.0/40'],
            ClientIp::findInvalidProxyEntries("203.0.113.10\nbad-entry, 203.0.113.0/40")
        );

        $this->assertTrue(ClientIp::ipMatchesAny('203.0.113.55', ['203.0.113.0/24']));
        $this->assertFalse(ClientIp::ipMatchesAny('203.0.114.55', ['203.0.113.0/24']));
        $this->assertTrue(ClientIp::ipMatchesAny('2400:cb00:2048:1::1', ClientIp::CLOUDFLARE_IPV6_CIDRS));
        $this->assertFalse(ClientIp::ipMatchesAny('2001:db8::1', ClientIp::CLOUDFLARE_IPV6_CIDRS));
    }

    public function test_subnet_formats_ipv4_and_ipv6(): void
    {
        $this->assertSame('203.0.113.0/24', ClientIp::subnet('203.0.113.42'));
        $this->assertSame('2001:db8:abcd:1234::/64', ClientIp::subnet('2001:db8:abcd:1234:5678::9'));
        $this->assertSame('', ClientIp::subnet('not-an-ip'));
        $this->assertSame('', ClientIp::subnet(null));
    }

    public function test_resolve_location_handles_ipv6_private_and_normalization(): void
    {
        $this->assertNull(ClientIp::resolveLocation('127.0.0.1'));
        $this->assertNull(ClientIp::resolveLocation('192.168.1.1'));
        $this->assertNull(ClientIp::resolveLocation('10.0.0.5'));
        $this->assertNull(ClientIp::resolveLocation('2001:db8::1'));
        $this->assertNull(ClientIp::resolveLocation(''));

        $this->assertSame('河南电信', ClientIp::normalizeLocation('中国 0 河南 郑州市 电信'));
        $this->assertSame('广东联通', ClientIp::normalizeLocation('中国 广东 联通'));
        $this->assertSame('美国 Cloudflare', ClientIp::normalizeLocation('美国 0 0 Cloudflare'));
        $this->assertSame('台湾台北【台湾固网】', ClientIp::normalizeLocation('中国台湾省台北【台湾固网】'));
        $this->assertSame('台湾【中华电信】', ClientIp::normalizeLocation('中国台湾省 【中华电信】'));
        $this->assertSame('台湾', ClientIp::normalizeLocation('中国台湾省'));
        $this->assertSame('台湾', ClientIp::normalizeLocation('中国台湾'));
        $this->assertSame('台湾', ClientIp::normalizeLocation('台湾省'));
        $this->assertSame('台湾中华电信', ClientIp::normalizeLocation('中国 0 台湾省 台北市 中华电信'));
        $this->assertNull(ClientIp::normalizeLocation('0 0 0 内网IP'));
    }

    public function test_summarize_user_agent(): void
    {
        $this->assertSame(
            'macOS / Chrome',
            ClientIp::summarizeUserAgent('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36')
        );
        $this->assertSame(
            'iOS / Safari',
            ClientIp::summarizeUserAgent('Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 Version/18.1 Mobile/15E148 Safari/604.1')
        );
        $this->assertSame(
            'Windows / Edge',
            ClientIp::summarizeUserAgent('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0.0.0 Safari/537.36 Edg/131.0.0.0')
        );
        $this->assertNull(ClientIp::summarizeUserAgent(''));
    }

    public function test_resolve_locale_from_request(): void
    {
        $withQuery = Request::create('/?lang=en-US', 'GET', [], [], [], [
            'HTTP_ACCEPT_LANGUAGE' => 'ru-RU,ru;q=0.9',
        ]);
        $this->assertSame('en-US', ClientIp::resolveLocaleFromRequest($withQuery));

        $withHeader = Request::create('/', 'GET', [], [], [], [
            'HTTP_ACCEPT_LANGUAGE' => 'ru-RU,ru;q=0.9,en;q=0.8',
        ]);
        $this->assertSame('ru-RU', ClientIp::resolveLocaleFromRequest($withHeader));

        $withoutLang = Request::create('/', 'GET', [], [], [], [
            'HTTP_ACCEPT_LANGUAGE' => '',
        ]);
        $this->assertSame('zh-CN', ClientIp::resolveLocaleFromRequest($withoutLang));
        $this->assertSame('zh-CN', ClientIp::resolveLocaleFromRequest(null));
    }

    public function test_resolve_location_for_locale_routes_ipv4_ipv6_and_fallbacks(): void
    {
        $cityReader = new class {
            public function city(string $ip): object
            {
                return (object) [
                    'country' => (object) ['names' => ['en' => 'China', 'ru' => 'Китай', 'zh-CN' => '中国']],
                    'subdivisions' => [(object) ['names' => ['en' => 'Henan', 'ru' => 'Хэнань', 'zh-CN' => '河南']]],
                    'city' => (object) ['names' => ['en' => 'Zhengzhou', 'ru' => 'Чжэнчжоу', 'zh-CN' => '郑州']],
                ];
            }
        };
        $asnReader = new class {
            public function asn(string $ip): object
            {
                return (object) ['autonomousSystemOrganization' => 'China Unicom'];
            }
        };
        ClientIp::setGeoIpReaders($cityReader, $asnReader);

        // zh* public IPv4 keeps ip2region fallback string and normalizes Taiwan labels
        $this->assertSame('河南联通', ClientIp::resolveLocationForLocale('203.0.113.10', 'zh-CN', '河南联通'));
        $this->assertSame('河南联通', ClientIp::resolveLocationForLocale('203.0.113.10', 'zh-TW', '河南联通'));
        $this->assertSame('台湾 【中华电信】', ClientIp::resolveLocationForLocale('203.0.113.10', 'zh-CN', '中国台湾省 【中华电信】'));
        $this->assertSame('台湾台北【台湾固网】', ClientIp::resolveLocationForLocale('203.0.113.10', 'zh-TW', '中国台湾省台北【台湾固网】'));
        $this->assertSame('台湾', ClientIp::resolveLocationForLocale('203.0.113.10', 'zh-CN', '中国台湾'));
        $this->assertSame('台湾', ClientIp::resolveLocationForLocale('203.0.113.10', 'zh-TW', '台湾省'));

        // Non-Chinese public IPv4 uses GeoLite2 with half-width parentheses
        $this->assertSame('China, Henan (China Unicom)', ClientIp::resolveLocationForLocale('203.0.113.10', 'en-US', '河南联通'));
        $this->assertSame('Китай, Хэнань (China Unicom)', ClientIp::resolveLocationForLocale('203.0.113.10', 'ru-RU', '河南联通'));

        // IPv6 uses GeoLite2 for all locales
        $this->assertSame('China, Henan (China Unicom)', ClientIp::resolveLocationForLocale('2001:4860:4860::8888', 'en-US'));
        $this->assertSame('Китай, Хэнань (China Unicom)', ClientIp::resolveLocationForLocale('2001:4860:4860::8888', 'ru-RU'));
        $this->assertSame('中国河南【China Unicom】', ClientIp::resolveLocationForLocale('2001:4860:4860::8888', 'zh-CN'));
        $this->assertSame('中国河南【China Unicom】', ClientIp::resolveLocationForLocale('2001:4860:4860::8888', 'zh-TW'));

        // Missing GeoLite2 readers degrade gracefully to fallbackLocation or null
        ClientIp::setGeoIpReaders(null, null);
        $this->assertSame('河南联通', ClientIp::resolveLocationForLocale('203.0.113.10', 'en-US', '河南联通'));
        $this->assertNull(ClientIp::resolveLocationForLocale('2001:4860:4860::8888', 'en-US'));
    }
}
