<?php

namespace App\Support;

use Illuminate\Http\Request;

class ClientIp
{
    public const CLOUDFLARE_IPV4_CIDRS = [
        '173.245.48.0/20',
        '103.21.244.0/22',
        '103.22.200.0/22',
        '103.31.4.0/22',
        '141.101.64.0/18',
        '108.162.192.0/18',
        '190.93.240.0/20',
        '188.114.96.0/20',
        '197.234.240.0/22',
        '198.41.128.0/17',
        '162.158.0.0/15',
        '104.16.0.0/13',
        '104.24.0.0/14',
        '172.64.0.0/13',
        '131.0.72.0/22',
    ];

    public const CLOUDFLARE_IPV6_CIDRS = [
        '2400:cb00::/32',
        '2606:4700::/32',
        '2803:f800::/32',
        '2405:b500::/32',
        '2405:8100::/32',
        '2a06:98c0::/29',
        '2c0f:f248::/32',
    ];

    public const PRIVATE_AND_LOOPBACK_CIDRS = [
        '10.0.0.0/8',
        '172.16.0.0/12',
        '192.168.0.0/16',
        '169.254.0.0/16',
        '127.0.0.0/8',
        '::1/128',
        'fc00::/7',
        'fe80::/10',
    ];

    private static ?string $cityDbPathOverride = null;
    private static ?string $asnDbPathOverride = null;
    private static ?object $cityReader = null;
    private static ?object $asnReader = null;
    private static ?string $cityReaderKey = null;
    private static ?string $asnReaderKey = null;
    private static bool $readersInjected = false;
    /** @var array<int, string>|null */
    private static ?array $trustedFrontProxiesOverride = null;

    /**
     * Override trusted front proxy list (primarily for unit tests).
     *
     * @param array<int, string>|null $proxies
     */
    public static function setTrustedFrontProxiesOverride(?array $proxies): void
    {
        if ($proxies === null) {
            self::$trustedFrontProxiesOverride = null;
            return;
        }

        self::$trustedFrontProxiesOverride = self::parseProxyList($proxies);
    }

    /**
     * Parse newline, comma, or whitespace separated IP/CIDR entries with deduplication.
     *
     * @return array<int, string>
     */
    public static function parseProxyList(mixed $raw): array
    {
        $items = [];
        if (is_array($raw)) {
            foreach ($raw as $entry) {
                if (is_string($entry) || is_numeric($entry)) {
                    $items[] = (string) $entry;
                }
            }
        } elseif (is_string($raw)) {
            $items = preg_split('/[\s,]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        } else {
            return [];
        }

        $result = [];
        foreach ($items as $item) {
            $trimmed = trim($item);
            if ($trimmed === '') {
                continue;
            }
            if (!in_array($trimmed, $result, true)) {
                $result[] = $trimmed;
            }
        }

        return $result;
    }

    /**
     * Validate a single IPv4/IPv6 address or CIDR range.
     */
    public static function isValidIpOrCidr(string $entry): bool
    {
        $entry = trim($entry);
        if ($entry === '') {
            return false;
        }

        if (!str_contains($entry, '/')) {
            return filter_var($entry, FILTER_VALIDATE_IP) !== false;
        }

        $parts = explode('/', $entry);
        if (count($parts) !== 2) {
            return false;
        }

        [$ip, $prefix] = $parts;
        if ($prefix === '' || !ctype_digit($prefix)) {
            return false;
        }

        $prefixInt = (int) $prefix;
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $prefixInt >= 0 && $prefixInt <= 32;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return $prefixInt >= 0 && $prefixInt <= 128;
        }

        return false;
    }

    /**
     * Return any invalid IP/CIDR entries found in the configured proxy list.
     *
     * @return array<int, string>
     */
    public static function findInvalidProxyEntries(mixed $raw): array
    {
        $invalid = [];
        foreach (self::parseProxyList($raw) as $entry) {
            if (!self::isValidIpOrCidr($entry)) {
                $invalid[] = $entry;
            }
        }

        return $invalid;
    }

    /**
     * Merge configured trusted front proxies from .env (TRUSTED_FRONT_PROXIES)
     * and runtime setting (trusted_front_proxies), keeping only valid IP/CIDR entries.
     *
     * @return array<int, string>
     */
    public static function getTrustedFrontProxies(): array
    {
        if (self::$trustedFrontProxiesOverride !== null) {
            return array_values(array_filter(
                self::$trustedFrontProxiesOverride,
                static fn (string $entry): bool => self::isValidIpOrCidr($entry)
            ));
        }

        $envRaw = '';
        if (function_exists('env')) {
            try {
                $value = env('TRUSTED_FRONT_PROXIES', '');
                if (is_string($value)) {
                    $envRaw = $value;
                }
            } catch (\Throwable) {
                $envRaw = '';
            }
        }
        if ($envRaw === '') {
            $getenvValue = getenv('TRUSTED_FRONT_PROXIES');
            if (is_string($getenvValue)) {
                $envRaw = $getenvValue;
            }
        }

        $settingRaw = '';
        if (function_exists('admin_setting')) {
            try {
                $value = admin_setting('trusted_front_proxies', '');
                if (is_string($value)) {
                    $settingRaw = $value;
                }
            } catch (\Throwable) {
                $settingRaw = '';
            }
        }

        $merged = self::parseProxyList(array_merge(
            self::parseProxyList($envRaw),
            self::parseProxyList($settingRaw)
        ));

        return array_values(array_filter(
            $merged,
            static fn (string $entry): bool => self::isValidIpOrCidr($entry)
        ));
    }

    /**
     * Check whether an IPv4/IPv6 address matches any IP or CIDR in the given list.
     *
     * @param array<int, string> $cidrs
     */
    public static function ipMatchesAny(string $ip, array $cidrs): bool
    {
        $ip = trim($ip);
        if ($ip === '' || $cidrs === []) {
            return false;
        }

        $ipBin = @inet_pton($ip);
        if ($ipBin === false) {
            return false;
        }

        $ipLen = strlen($ipBin);

        foreach ($cidrs as $cidr) {
            $cidr = trim($cidr);
            if ($cidr === '') {
                continue;
            }

            if (!str_contains($cidr, '/')) {
                $targetBin = @inet_pton($cidr);
                if ($targetBin !== false && $targetBin === $ipBin) {
                    return true;
                }
                continue;
            }

            $parts = explode('/', $cidr);
            if (count($parts) !== 2 || $parts[1] === '' || !ctype_digit($parts[1])) {
                continue;
            }

            $netBin = @inet_pton($parts[0]);
            if ($netBin === false || strlen($netBin) !== $ipLen) {
                continue;
            }

            $prefix = (int) $parts[1];
            $maxBits = $ipLen * 8;
            if ($prefix < 0 || $prefix > $maxBits) {
                continue;
            }

            if ($prefix === 0) {
                return true;
            }

            $fullBytes = intdiv($prefix, 8);
            $remainingBits = $prefix % 8;

            if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($netBin, 0, $fullBytes)) {
                continue;
            }

            if ($remainingBits === 0) {
                return true;
            }

            $mask = (0xFF << (8 - $remainingBits)) & 0xFF;
            if ((ord($ipBin[$fullBytes]) & $mask) === (ord($netBin[$fullBytes]) & $mask)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve client IP address from reverse proxy headers with anti-spoofing checks.
     * - Forwarding headers are only trusted when the socket peer is a trusted proxy
     *   (RFC1918/loopback, Cloudflare IPv4/IPv6, or configured trusted_front_proxies).
     * - When CF-Connecting-IP is valid and NOT in trusted_front_proxies, return it directly.
     * - When CF-Connecting-IP matches trusted_front_proxies (front proxy -> Cloudflare -> origin),
     *   walk X-Forwarded-For from right to left skipping all trusted proxies to prevent spoofing.
     * - Without CF-Connecting-IP, walk X-Forwarded-For from right to left skipping trusted proxies,
     *   falling back to valid X-Real-IP or $request->ip().
     */
    public static function resolve(?Request $request): string
    {
        if (!$request) {
            return '';
        }

        $remoteAddr = trim((string) ($request->server->get('REMOTE_ADDR') ?? ''));
        if ($remoteAddr === '' || filter_var($remoteAddr, FILTER_VALIDATE_IP) === false) {
            $fallback = trim((string) ($request->ip() ?? ''));
            return ($fallback !== '' && filter_var($fallback, FILTER_VALIDATE_IP) !== false) ? $fallback : '';
        }

        $trustedFrontProxies = self::getTrustedFrontProxies();
        $trustedProxies = array_values(array_unique(array_merge(
            self::PRIVATE_AND_LOOPBACK_CIDRS,
            self::CLOUDFLARE_IPV4_CIDRS,
            self::CLOUDFLARE_IPV6_CIDRS,
            $trustedFrontProxies
        )));

        if (!self::ipMatchesAny($remoteAddr, $trustedProxies)) {
            return $remoteAddr;
        }

        $cfIp = trim((string) $request->header('CF-Connecting-IP', ''));
        $cfValid = $cfIp !== '' && filter_var($cfIp, FILTER_VALIDATE_IP) !== false;

        if ($cfValid) {
            if ($trustedFrontProxies === [] || !self::ipMatchesAny($cfIp, $trustedFrontProxies)) {
                return $cfIp;
            }

            $xffIp = self::resolveFromForwardedFor($request, $trustedProxies);
            if ($xffIp !== '') {
                return $xffIp;
            }

            $realIp = trim((string) $request->header('X-Real-IP', ''));
            if ($realIp !== '' && filter_var($realIp, FILTER_VALIDATE_IP) !== false && !self::ipMatchesAny($realIp, $trustedProxies)) {
                return $realIp;
            }

            return $cfIp;
        }

        $xffIp = self::resolveFromForwardedFor($request, $trustedProxies);
        if ($xffIp !== '') {
            return $xffIp;
        }

        $realIp = trim((string) $request->header('X-Real-IP', ''));
        if ($realIp !== '' && filter_var($realIp, FILTER_VALIDATE_IP) !== false) {
            return $realIp;
        }

        $fallback = trim((string) ($request->ip() ?? ''));
        return ($fallback !== '' && filter_var($fallback, FILTER_VALIDATE_IP) !== false) ? $fallback : $remoteAddr;
    }

    /**
     * Walk X-Forwarded-For from right to left and return the rightmost valid IP
     * that is not part of the trusted proxy list.
     *
     * @param array<int, string> $trustedProxies
     */
    private static function resolveFromForwardedFor(Request $request, array $trustedProxies): string
    {
        $headers = $request->headers->all('x-forwarded-for');
        if ($headers === []) {
            return '';
        }

        $combined = implode(',', array_map(static fn ($value): string => (string) $value, $headers));
        if (trim($combined) === '') {
            return '';
        }

        $candidates = array_reverse(explode(',', $combined));
        foreach ($candidates as $candidate) {
            $ip = trim($candidate);
            if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
                continue;
            }
            if (self::ipMatchesAny($ip, $trustedProxies)) {
                continue;
            }
            return $ip;
        }

        return '';
    }

    /**
     * Convert IPv4 address to /24 subnet or IPv6 address to /64 subnet.
     */
    public static function subnet(?string $ip): string
    {
        $ip = trim((string) $ip);
        if ($ip === '') {
            return '';
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $packed = @inet_pton($ip);
            if ($packed === false || strlen($packed) !== 4) {
                return '';
            }
            $network = @inet_ntop(substr($packed, 0, 3) . "\0");
            return $network !== false ? "{$network}/24" : '';
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $packed = @inet_pton($ip);
            if ($packed === false || strlen($packed) !== 16) {
                return '';
            }
            $network = @inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8));
            return $network !== false ? "{$network}/64" : '';
        }

        return '';
    }

    /**
     * Offline IPv4 region & ISP lookup via built-in zoujingli/ip2region.
     * Returns normalized Simplified Chinese text (e.g. "河南电信", "台湾中华电信"),
     * or null for IPv6, private/reserved IPs, or lookup failures.
     */
    public static function resolveLocation(?string $ip): ?string
    {
        $ip = trim((string) $ip);
        if ($ip === '') {
            return null;
        }

        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return null;
        }

        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return null;
        }

        if (!class_exists(\Ip2Region::class)) {
            return null;
        }

        try {
            $raw = (new \Ip2Region())->simple($ip);
            return self::normalizeLocation($raw);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Resolve preferred display locale from query param `lang`, falling back to `Accept-Language`.
     */
    public static function resolveLocaleFromRequest(?Request $request, string $default = 'zh-CN'): string
    {
        if (!$request) {
            return $default;
        }

        $queryLang = trim((string) $request->query('lang', ''));
        if ($queryLang !== '') {
            return $queryLang;
        }

        $acceptLanguage = trim((string) $request->header('Accept-Language', ''));
        if ($acceptLanguage !== '') {
            $firstPart = trim(explode(',', $acceptLanguage)[0] ?? '');
            $tag = trim(explode(';', $firstPart)[0] ?? '');
            if ($tag !== '') {
                return $tag;
            }
        }

        return $default;
    }

    /**
     * Resolve IP location string according to target UI locale.
     * - zh* + public IPv4: ip2region (or fallbackLocation), falling back to GeoLite2 if unavailable.
     * - Non-Chinese locales or public IPv6: GeoLite2-City + GeoLite2-ASN, safely falling back to fallbackLocation.
     */
    public static function resolveLocationForLocale(
        ?string $ip,
        string $locale = 'zh-CN',
        ?string $fallbackLocation = null
    ): ?string {
        $ip = trim((string) $ip);
        $fallback = self::cleanNullableString($fallbackLocation);
        if ($ip === '') {
            return $fallback;
        }

        $normalizedLocale = self::normalizeLocale($locale);
        $isChinese = str_starts_with($normalizedLocale, 'zh');

        $isPublicV4 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        $isPublicV6 = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;

        if (!$isPublicV4 && !$isPublicV6) {
            return $fallback;
        }

        if ($isChinese && $isPublicV4) {
            if ($fallback !== null) {
                return self::normalizeTaiwanLabel($fallback);
            }
            $ip2region = self::resolveLocation($ip);
            if ($ip2region !== null) {
                return $ip2region;
            }
            $geo = self::lookupGeoLite2($ip, $normalizedLocale);
            return $geo !== null ? self::normalizeTaiwanLabel($geo) : null;
        }

        $geo = self::lookupGeoLite2($ip, $normalizedLocale);
        $resolved = $geo ?? $fallback;
        if ($resolved === null) {
            return null;
        }
        return $isChinese ? self::normalizeTaiwanLabel($resolved) : $resolved;
    }

    /**
     * Resolve a configured GeoIP database path relative to the application base path.
     */
    public static function resolveDbPath(string $path): string
    {
        $path = trim($path);
        if ($path === '') {
            return '';
        }

        $isAbsolute = str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\\/]/', $path) === 1;
        if ($isAbsolute) {
            return $path;
        }

        if (function_exists('base_path')) {
            try {
                return base_path($path);
            } catch (\Throwable) {
                // Fall back to filesystem root relative to this class in standalone unit tests.
            }
        }

        return dirname(__DIR__, 2) . '/' . ltrim($path, '/');
    }

    /**
     * Override GeoLite2 database paths (primarily for tests).
     */
    public static function setGeoIpDbPaths(?string $cityPath, ?string $asnPath): void
    {
        self::resetGeoIpReaders();
        self::$cityDbPathOverride = $cityPath;
        self::$asnDbPathOverride = $asnPath;
    }

    /**
     * Inject mock GeoLite2 reader objects directly (primarily for unit tests).
     */
    public static function setGeoIpReaders(?object $cityReader, ?object $asnReader = null): void
    {
        self::resetGeoIpReaders();
        self::$cityReader = $cityReader;
        self::$asnReader = $asnReader;
        self::$readersInjected = true;
    }

    /**
     * Close and clear cached GeoLite2 reader singletons.
     */
    public static function resetGeoIpReaders(): void
    {
        foreach ([self::$cityReader, self::$asnReader] as $reader) {
            if ($reader !== null && method_exists($reader, 'close')) {
                try {
                    $reader->close();
                } catch (\Throwable) {
                    // Ignore close errors during reset.
                }
            }
        }

        self::$cityReader = null;
        self::$asnReader = null;
        self::$cityReaderKey = null;
        self::$asnReaderKey = null;
        self::$cityDbPathOverride = null;
        self::$asnDbPathOverride = null;
        self::$readersInjected = false;
    }

    /**
     * Look up region and ISP from lazy-loaded GeoLite2-City and GeoLite2-ASN readers.
     */
    private static function lookupGeoLite2(string $ip, string $normalizedLocale): ?string
    {
        $isChinese = str_starts_with($normalizedLocale, 'zh');
        $nameKeys = match (true) {
            str_starts_with($normalizedLocale, 'ru') => ['ru', 'en'],
            $isChinese => ['zh-CN', 'en'],
            default => ['en'],
        };

        $region = self::lookupGeoCityRegion($ip, $nameKeys, $isChinese);
        $isp = self::lookupGeoAsnOrg($ip);

        if ($region !== '' && $isp !== '') {
            $combined = $isChinese ? "{$region}【{$isp}】" : "{$region} ({$isp})";
        } elseif ($region !== '') {
            $combined = $region;
        } elseif ($isp !== '') {
            $combined = $isp;
        } else {
            return null;
        }

        return mb_substr(trim($combined), 0, 120, 'UTF-8') ?: null;
    }

    /**
     * @param array<int, string> $nameKeys
     */
    private static function lookupGeoCityRegion(string $ip, array $nameKeys, bool $isChinese): string
    {
        $reader = self::getGeoIpReader('city');
        if ($reader === null || !method_exists($reader, 'city')) {
            return '';
        }

        try {
            $record = $reader->city($ip);
            $country = self::pickGeoName($record->country->names ?? null, $nameKeys);
            $subdivision = '';
            if (isset($record->subdivisions) && is_array($record->subdivisions) && isset($record->subdivisions[0])) {
                $subdivision = self::pickGeoName($record->subdivisions[0]->names ?? null, $nameKeys);
            }
            $city = self::pickGeoName($record->city->names ?? null, $nameKeys);

            if ($country !== '' && $subdivision !== '' && strcasecmp($country, $subdivision) !== 0) {
                $bothCjk = $isChinese
                    && preg_match('/\p{Han}/u', $country) === 1
                    && preg_match('/\p{Han}/u', $subdivision) === 1;
                return $bothCjk ? "{$country}{$subdivision}" : "{$country}, {$subdivision}";
            }

            if ($country !== '') {
                return $country;
            }
            if ($subdivision !== '') {
                return $subdivision;
            }
            return $city;
        } catch (\Throwable) {
            return '';
        }
    }

    private static function lookupGeoAsnOrg(string $ip): string
    {
        $reader = self::getGeoIpReader('asn');
        if ($reader === null || !method_exists($reader, 'asn')) {
            return '';
        }

        try {
            $record = $reader->asn($ip);
            return trim((string) ($record->autonomousSystemOrganization ?? ''));
        } catch (\Throwable) {
            return '';
        }
    }

    private static function getGeoIpReader(string $type): ?object
    {
        if (self::$readersInjected) {
            return $type === 'city' ? self::$cityReader : self::$asnReader;
        }

        if (!class_exists(\GeoIp2\Database\Reader::class)) {
            return null;
        }

        $configuredPath = $type === 'city'
            ? (self::$cityDbPathOverride ?? self::getConfiguredDbPath('geoip.city_db_path', 'storage/app/geoip/GeoLite2-City.mmdb'))
            : (self::$asnDbPathOverride ?? self::getConfiguredDbPath('geoip.asn_db_path', 'storage/app/geoip/GeoLite2-ASN.mmdb'));

        $path = self::resolveDbPath($configuredPath);
        if ($path === '' || !is_file($path) || !is_readable($path)) {
            return null;
        }

        clearstatcache(true, $path);
        $mtime = @filemtime($path) ?: 0;
        $cacheKey = "{$path}:{$mtime}";

        $cachedReader = $type === 'city' ? self::$cityReader : self::$asnReader;
        $cachedKey = $type === 'city' ? self::$cityReaderKey : self::$asnReaderKey;
        if ($cachedReader !== null && $cachedKey === $cacheKey) {
            return $cachedReader;
        }

        if ($cachedReader !== null && method_exists($cachedReader, 'close')) {
            try {
                $cachedReader->close();
            } catch (\Throwable) {
                // Ignore close errors when rotating readers.
            }
        }

        try {
            $reader = new \GeoIp2\Database\Reader($path);
            if ($type === 'city') {
                self::$cityReader = $reader;
                self::$cityReaderKey = $cacheKey;
            } else {
                self::$asnReader = $reader;
                self::$asnReaderKey = $cacheKey;
            }
            return $reader;
        } catch (\Throwable) {
            if ($type === 'city') {
                self::$cityReader = null;
                self::$cityReaderKey = null;
            } else {
                self::$asnReader = null;
                self::$asnReaderKey = null;
            }
            return null;
        }
    }

    private static function getConfiguredDbPath(string $configKey, string $default): string
    {
        if (function_exists('config')) {
            try {
                $value = config($configKey);
                if (is_string($value) && trim($value) !== '') {
                    return $value;
                }
            } catch (\Throwable) {
                // Ignore missing Laravel container in standalone unit tests.
            }
        }

        return $default;
    }

    /**
     * @param array<string, mixed>|null $names
     * @param array<int, string> $keys
     */
    private static function pickGeoName(?array $names, array $keys): string
    {
        if (!is_array($names)) {
            return '';
        }

        foreach ($keys as $key) {
            $value = isset($names[$key]) ? trim((string) $names[$key]) : '';
            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    private static function normalizeLocale(string $locale): string
    {
        $normalized = strtolower(str_replace('_', '-', trim($locale)));
        return $normalized !== '' ? $normalized : 'zh-cn';
    }

    private static function cleanNullableString(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $trimmed = trim($value);
        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * Normalize raw Ip2Region output by stripping redundant "0", "内网IP", and duplicate segments.
     */
    public static function normalizeLocation(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }

        $cleaned = preg_replace('/\b0\b/u', '', $raw) ?? $raw;
        $cleaned = str_replace(['内网IP', '內網IP', '|', '·'], ' ', $cleaned);
        $parts = preg_split('/\s+/u', trim($cleaned), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $normalized = [];
        foreach ($parts as $part) {
            if ($part === '0' || strcasecmp($part, 'null') === 0) {
                continue;
            }
            if (!in_array($part, $normalized, true)) {
                $normalized[] = $part;
            }
        }

        if ($normalized === []) {
            return null;
        }

        // Remove redundant leading "中国" when followed by a specific province/region and ISP.
        if (count($normalized) >= 2 && $normalized[0] === '中国') {
            array_shift($normalized);
        }

        // When province and city are present (e.g. 河南 郑州市 电信), keep compact form "河南电信".
        if (count($normalized) >= 3) {
            $first = $normalized[0];
            $last = $normalized[count($normalized) - 1];
            $needsSpace = preg_match('/^[A-Za-z]/', $last) === 1;
            $result = $needsSpace ? "{$first} {$last}" : "{$first}{$last}";
        } elseif (count($normalized) === 2) {
            $first = $normalized[0];
            $second = $normalized[1];
            // Add a space when joining CJK country/region with Latin ISP name (e.g. "美国 Cloudflare").
            $needsSpace = preg_match('/^[A-Za-z]/', $second) === 1;
            $result = $needsSpace ? "{$first} {$second}" : "{$first}{$second}";
        } else {
            $result = $normalized[0];
        }

        $result = self::normalizeTaiwanLabel($result);

        return mb_substr(trim($result), 0, 120, 'UTF-8') ?: null;
    }

    /**
     * Normalize Chinese Taiwan/Hong Kong/Macau region labels (e.g. "中国台湾省", "中国香港", "中国澳门",
     * and Traditional/SAR variants) by stripping the redundant "中国/中國" prefix for Chinese display/storage.
     */
    public static function normalizeTaiwanLabel(string $location): string
    {
        $normalized = preg_replace('/(?:[中][国國]\s*[台臺][湾灣]省?|[台臺][湾灣]省)/u', '台湾', $location);
        $normalized = preg_replace('/(?:[中][国國]\s*香港(?:特[别別]行政[区區])?|香港特[别別]行政[区區])/u', '香港', $normalized ?? $location);
        $normalized = preg_replace('/(?:[中][国國]\s*澳[门門](?:特[别別]行政[区區])?|澳[门門]特[别別]行政[区區])/u', '澳门', $normalized ?? $location);
        $collapsed = preg_replace('/\s{2,}/u', ' ', trim($normalized ?? $location));
        return $collapsed ?? trim($location);
    }

    /**
     * Build a compact human-readable OS / browser summary from User-Agent.
     */
    public static function summarizeUserAgent(?string $userAgent): ?string
    {
        $ua = trim((string) $userAgent);
        if ($ua === '') {
            return null;
        }

        $os = match (true) {
            stripos($ua, 'iPhone') !== false || stripos($ua, 'iPad') !== false || stripos($ua, 'iOS') !== false => 'iOS',
            stripos($ua, 'Android') !== false => 'Android',
            stripos($ua, 'Windows') !== false => 'Windows',
            stripos($ua, 'Macintosh') !== false || stripos($ua, 'Mac OS X') !== false => 'macOS',
            stripos($ua, 'Linux') !== false => 'Linux',
            default => 'Unknown OS',
        };

        $browser = match (true) {
            stripos($ua, 'Edg/') !== false || stripos($ua, 'EdgiOS/') !== false || stripos($ua, 'EdgA/') !== false => 'Edge',
            stripos($ua, 'OPR/') !== false || stripos($ua, 'Opera') !== false => 'Opera',
            stripos($ua, 'MicroMessenger') !== false => 'WeChat',
            stripos($ua, 'Telegram') !== false => 'Telegram',
            stripos($ua, 'CriOS/') !== false || (stripos($ua, 'Chrome/') !== false && stripos($ua, 'Chromium') === false) => 'Chrome',
            stripos($ua, 'Firefox/') !== false || stripos($ua, 'FxiOS/') !== false => 'Firefox',
            stripos($ua, 'Safari/') !== false && stripos($ua, 'Chrome/') === false && stripos($ua, 'CriOS/') === false => 'Safari',
            stripos($ua, 'curl/') !== false => 'curl',
            default => 'Browser',
        };

        if ($os === 'Unknown OS' && $browser === 'Browser') {
            return mb_substr($ua, 0, 64, 'UTF-8');
        }

        return mb_substr("{$os} / {$browser}", 0, 64, 'UTF-8');
    }
}
