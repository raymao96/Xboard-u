<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class RealityDestProber
{
    private const TIMEOUT_SECONDS = 5;

    /** @var (callable(string): list<string>)|null */
    private $dnsResolver;

    /** @var (callable(string, int, ?string): array{ok:bool,error?:string,tls_version?:?string,alpn?:?string,key_exchange?:?string,cert_verified?:?bool,certs?:list<string>})|null */
    private $commandRunner;

    public function __construct(?callable $dnsResolver = null, ?callable $commandRunner = null)
    {
        $this->dnsResolver = $dnsResolver;
        $this->commandRunner = $commandRunner;
    }

    /**
     * Probe a Reality dest target from the panel server (no latency reported).
     *
     * @return array{
     *     status: 'usable'|'warning'|'unusable',
     *     target: string,
     *     sni: ?string,
     *     tls_version: ?string,
     *     alpn: ?string,
     *     key_exchange: ?string,
     *     cert_subject: ?string,
     *     cert_issuer: ?string,
     *     cert_valid_to: ?string,
     *     cert_chain_bytes: ?int,
     *     cert_verified: ?bool,
     *     sni_matched: ?bool,
     *     issues: list<string>
     * }
     */
    public function probe(?string $dest, ?string $serverName = null, int|string|null $serverPort = null): array
    {
        $dest = trim((string) ($dest ?? ''));
        $serverName = trim((string) ($serverName ?? ''));
        $portHint = $this->parsePortHint($serverPort);

        if ($dest === '' && $serverName === '') {
            throw new InvalidArgumentException(__('请先填写 Dest 或 SNI'));
        }

        $sni = $this->parseSni($serverName);
        $rawTarget = $dest !== '' ? $dest : ($sni ?? '');
        [$host, $port] = $this->parseTarget($rawTarget, $portHint);

        if ($sni === null && filter_var($host, FILTER_VALIDATE_IP) === false) {
            $sni = $host;
        }

        $targetLabel = (str_contains($host, ':') ? "[{$host}]" : $host) . ":{$port}";
        $base = [
            'status' => 'unusable',
            'target' => $targetLabel,
            'sni' => $sni,
            'tls_version' => null,
            'alpn' => null,
            'key_exchange' => null,
            'cert_subject' => null,
            'cert_issuer' => null,
            'cert_valid_to' => null,
            'cert_chain_bytes' => null,
            'cert_verified' => null,
            'sni_matched' => null,
            'issues' => [],
        ];

        $isIpLiteral = filter_var($host, FILTER_VALIDATE_IP) !== false;
        if (!$isIpLiteral && $this->isForbiddenHostname($host)) {
            $base['issues'] = ['private_address'];
            return $base;
        }

        if ($isIpLiteral) {
            if (!self::isPublicUnicastIp($host)) {
                $base['issues'] = ['private_address'];
                return $base;
            }
            $connectIp = $host;
        } else {
            $ips = $this->resolveHost($host);
            if ($ips === []) {
                $base['issues'] = ['dns_failed'];
                return $base;
            }
            foreach ($ips as $ip) {
                if (!self::isPublicUnicastIp($ip)) {
                    $base['issues'] = ['resolved_private_address'];
                    return $base;
                }
            }
            $connectIp = $this->pickConnectIp($ips);
        }

        $probeData = $this->executeTlsProbe($connectIp, $port, $sni);
        if (!$probeData['ok']) {
            $errorCode = $probeData['error'] ?? 'handshake_failed';
            $base['issues'] = [$errorCode];
            return $base;
        }

        $tlsVersion = $probeData['tls_version'] ?? null;
        $alpn = $probeData['alpn'] ?? null;
        $keyExchange = $probeData['key_exchange'] ?? null;
        $certVerified = $probeData['cert_verified'] ?? null;
        $certs = array_values(array_filter($probeData['certs'] ?? [], 'is_string'));

        $certMeta = $this->analyzeCertificates($certs, $sni);

        $hardIssues = [];
        $warnIssues = [];

        if ($tlsVersion !== '1.3') {
            $hardIssues[] = 'tls_not_1_3';
        }
        if ($keyExchange !== null && stripos($keyExchange, 'X25519') === false) {
            $hardIssues[] = 'key_exchange_not_x25519';
        }
        if ($certMeta['expired']) {
            $hardIssues[] = 'cert_expired';
        }
        if ($certMeta['not_yet_valid']) {
            $hardIssues[] = 'cert_not_yet_valid';
        }

        if ($alpn !== 'h2') {
            $warnIssues[] = 'alpn_not_h2';
        }
        if ($sni === null) {
            $warnIssues[] = 'sni_missing';
        } elseif ($certMeta['sni_matched'] === false) {
            $warnIssues[] = 'sni_mismatch';
        }
        if ($certVerified === false) {
            $warnIssues[] = 'cert_untrusted';
        } elseif ($certVerified === null) {
            $warnIssues[] = 'cert_not_verified';
        }

        $status = $hardIssues !== []
            ? 'unusable'
            : ($warnIssues !== [] ? 'warning' : 'usable');

        return [
            'status' => $status,
            'target' => $targetLabel,
            'sni' => $sni,
            'tls_version' => $tlsVersion,
            'alpn' => $alpn,
            'key_exchange' => $keyExchange,
            'cert_subject' => $certMeta['subject'],
            'cert_issuer' => $certMeta['issuer'],
            'cert_valid_to' => $certMeta['valid_to'],
            'cert_chain_bytes' => $certMeta['chain_bytes'],
            'cert_verified' => $certVerified,
            'sni_matched' => $certMeta['sni_matched'],
            'issues' => array_values(array_unique(array_merge($hardIssues, $warnIssues))),
        ];
    }

    public static function isPublicUnicastIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return false;
            }
            $long = ip2long($ip);
            if ($long === false) {
                return false;
            }
            $u = $long & 0xFFFFFFFF;
            // Extra reserved/special-purpose IPv4 ranges not excluded by PHP flags
            $blocked = [
                [0x00000000, 0x00FFFFFF], // 0.0.0.0/8
                [0x64400000, 0x647FFFFF], // 100.64.0.0/10 (CGNAT)
                [0x7F000000, 0x7FFFFFFF], // 127.0.0.0/8 (loopback)
                [0xA9FE0000, 0xA9FEFFFF], // 169.254.0.0/16 (link-local)
                [0xC0000000, 0xC00000FF], // 192.0.0.0/24
                [0xC0000200, 0xC00002FF], // 192.0.2.0/24 (TEST-NET-1)
                [0xC6120000, 0xC613FFFF], // 198.18.0.0/15 (benchmark)
                [0xC6336400, 0xC63364FF], // 198.51.100.0/24 (TEST-NET-2)
                [0xCB007100, 0xCB0071FF], // 203.0.113.0/24 (TEST-NET-3)
                [0xE0000000, 0xFFFFFFFF], // 224.0.0.0/4 multicast + reserved
            ];
            foreach ($blocked as [$start, $end]) {
                if ($u >= $start && $u <= $end) {
                    return false;
                }
            }
            return true;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $packed = @inet_pton($ip);
            if ($packed === false || strlen($packed) !== 16) {
                return false;
            }
            // Check IPv4-mapped IPv6 (::ffff:a.b.c.d)
            if (substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
                $v4 = inet_ntop(substr($packed, 12, 4));
                return $v4 !== false && self::isPublicUnicastIp($v4);
            }
            // Check deprecated IPv4-compatible IPv6 (::a.b.c.d)
            if (substr($packed, 0, 12) === str_repeat("\0", 12)) {
                return false;
            }
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return false;
            }
            $b0 = ord($packed[0]);
            $b1 = ord($packed[1]);
            // fc00::/7 (ULA)
            if (($b0 & 0xFE) === 0xFC) {
                return false;
            }
            // fe80::/10 (link-local)
            if ($b0 === 0xFE && ($b1 & 0xC0) === 0x80) {
                return false;
            }
            // ff00::/8 (multicast)
            if ($b0 === 0xFF) {
                return false;
            }
            // 2001:db8::/32 (documentation)
            if ($b0 === 0x20 && $b1 === 0x01 && ord($packed[2]) === 0x0D && ord($packed[3]) === 0xB8) {
                return false;
            }
            return true;
        }

        return false;
    }

    /**
     * Parse raw `openssl s_client -showcerts` output into structured probe metadata.
     *
     * @return array{ok:bool,error?:string,tls_version?:?string,alpn?:?string,key_exchange?:?string,cert_verified?:?bool,certs?:list<string>}
     */
    public function parseOpenSslOutput(string $output): array
    {
        preg_match_all('/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s', $output, $certMatches);
        $certs = $certMatches[0] ?? [];

        if ($certs === [] && preg_match('/Connection refused|No route to host|Network is unreachable|BIO_connect|connect:errno/i', $output) === 1) {
            return ['ok' => false, 'error' => 'connect_failed'];
        }

        // OpenSSL 3.5 can print boilerplate `Protocol: TLSv1.3` and `Verify return code: 0 (ok)`
        // even when the handshake failed before receiving a server certificate or negotiating a cipher.
        $noNegotiatedCipher = preg_match('/\bNew,\s*\(NONE\),\s*Cipher\s+is\s+\(NONE\)/i', $output) === 1
            || preg_match('/^\s*Cipher\s*:\s*(?:0000|\(NONE\))\s*$/mi', $output) === 1;
        $noPeerCert = $certs === [] && preg_match('/^\s*no peer certificate available\s*$/mi', $output) === 1;
        if ($noNegotiatedCipher || $noPeerCert) {
            return ['ok' => false, 'error' => 'handshake_failed'];
        }

        $tlsVersion = null;
        if (preg_match('/^\s*Protocol\s*:\s*TLSv([0-9.]+)/mi', $output, $m)) {
            $tlsVersion = $m[1];
        } elseif (preg_match('/\bNew,\s*TLSv([0-9.]+)\s*,/i', $output, $m)) {
            $tlsVersion = $m[1];
        }

        $alpn = null;
        if (preg_match('/^\s*ALPN protocol:\s*(.+?)\s*$/mi', $output, $m)) {
            $candidate = trim($m[1]);
            if ($candidate !== '' && strcasecmp($candidate, '(NONE)') !== 0 && stripos($candidate, 'no alpn') === false) {
                $alpn = $candidate;
            }
        }

        $keyExchange = null;
        $kexCandidate = null;
        if (preg_match('/^\s*(?:Peer|Server) Temp Key:\s*([^,\r\n]+)/mi', $output, $m)) {
            $kexCandidate = trim($m[1]);
        } elseif (preg_match('/^\s*Negotiated TLS1\.3 group:\s*([^,\r\n]+)/mi', $output, $m)) {
            $kexCandidate = trim($m[1]);
        }
        if ($kexCandidate !== null && $kexCandidate !== '' && !in_array(strtoupper($kexCandidate), ['<NULL>', '(NONE)', 'NONE'], true)) {
            $keyExchange = $kexCandidate;
        }

        $certVerified = null;
        if (preg_match('/^\s*Verify return code:\s*(\d+)/mi', $output, $m)) {
            $certVerified = ((int) $m[1]) === 0;
        }

        if ($tlsVersion === null && $certs === []) {
            return ['ok' => false, 'error' => 'handshake_failed'];
        }

        return [
            'ok' => true,
            'tls_version' => $tlsVersion,
            'alpn' => $alpn,
            'key_exchange' => $keyExchange,
            'cert_verified' => $certVerified,
            'certs' => $certs,
        ];
    }

    private function parsePortHint(int|string|null $serverPort): ?int
    {
        if ($serverPort === null) {
            return null;
        }
        $str = trim((string) $serverPort);
        if ($str === '') {
            return null;
        }
        if (!ctype_digit($str)) {
            return null;
        }
        $port = (int) $str;
        return ($port >= 1 && $port <= 65535) ? $port : null;
    }

    private function parseSni(string $serverName): ?string
    {
        if ($serverName === '') {
            return null;
        }
        $first = trim(explode(',', $serverName, 2)[0]);
        if ($first === '') {
            return null;
        }
        $first = rtrim(strtolower($first), '.');
        if (!$this->isValidHostname($first)) {
            throw new InvalidArgumentException(__('SNI 域名格式不正确'));
        }
        return $first;
    }

    /** @return array{0:string,1:int} */
    private function parseTarget(string $raw, ?int $portHint): array
    {
        if ($raw === '' || preg_match('/[\s\x00-\x1f\x7f]/', $raw) || str_contains($raw, '://') || strpbrk($raw, '/?#@') !== false) {
            throw new InvalidArgumentException(__('Dest 地址格式不正确'));
        }

        $defaultPort = $portHint ?? 443;
        $host = '';
        $port = $defaultPort;

        if (str_starts_with($raw, '[')) {
            if (!preg_match('/^\[([^\]]+)\](?::([0-9]+))?$/', $raw, $m)) {
                throw new InvalidArgumentException(__('Dest IPv6 地址格式不正确'));
            }
            $host = $m[1];
            if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                throw new InvalidArgumentException(__('Dest IPv6 地址格式不正确'));
            }
            if (isset($m[2]) && $m[2] !== '') {
                $port = $this->validatePort($m[2]);
            }
        } elseif (filter_var($raw, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            $host = $raw;
        } elseif (substr_count($raw, ':') === 1) {
            [$h, $p] = explode(':', $raw, 2);
            if ($h === '' || $p === '') {
                throw new InvalidArgumentException(__('Dest 地址格式不正确'));
            }
            $host = $h;
            $port = $this->validatePort($p);
        } elseif (substr_count($raw, ':') > 1) {
            throw new InvalidArgumentException(__('Dest 地址格式不正确'));
        } else {
            $host = $raw;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            $host = rtrim(strtolower($host), '.');
            if (!$this->isValidHostname($host)) {
                throw new InvalidArgumentException(__('Dest 主机名或 IP 格式不正确'));
            }
        }

        return [$host, $port];
    }

    private function validatePort(string $value): int
    {
        if (!ctype_digit($value)) {
            throw new InvalidArgumentException(__('Dest 端口必须为 1-65535 的整数'));
        }
        $port = (int) $value;
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException(__('Dest 端口必须为 1-65535 的整数'));
        }
        return $port;
    }

    private function isValidHostname(string $host): bool
    {
        if ($host === '' || strlen($host) > 253) {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return false;
        }
        foreach (explode('.', $host) as $label) {
            if ($label === '' || strlen($label) > 63 || !preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/i', $label)) {
                return false;
            }
        }
        return true;
    }

    private function isForbiddenHostname(string $host): bool
    {
        $h = rtrim(strtolower($host), '.');
        if ($h === 'localhost') {
            return true;
        }
        foreach (['.localhost', '.local', '.internal', '.home.arpa'] as $suffix) {
            if (str_ends_with($h, $suffix)) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> */
    private function resolveHost(string $host): array
    {
        if ($this->dnsResolver !== null) {
            $ips = ($this->dnsResolver)($host);
            return array_values(array_unique(array_filter($ips, static fn ($ip) => is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false)));
        }

        $ips = [];
        $recordsA = @dns_get_record($host, DNS_A) ?: [];
        foreach ($recordsA as $record) {
            if (!empty($record['ip'])) {
                $ips[] = $record['ip'];
            }
        }
        $recordsAAAA = @dns_get_record($host, DNS_AAAA) ?: [];
        foreach ($recordsAAAA as $record) {
            if (!empty($record['ipv6'])) {
                $ips[] = $record['ipv6'];
            }
        }
        if ($ips === []) {
            $fallback = @gethostbynamel($host) ?: [];
            foreach ($fallback as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                    $ips[] = $ip;
                }
            }
        }

        return array_values(array_unique($ips));
    }

    /** @param list<string> $ips */
    private function pickConnectIp(array $ips): string
    {
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                return $ip;
            }
        }
        return $ips[0];
    }

    /**
     * @return array{ok:bool,error?:string,tls_version?:?string,alpn?:?string,key_exchange?:?string,cert_verified?:?bool,certs?:list<string>}
     */
    private function executeTlsProbe(string $connectIp, int $port, ?string $sni): array
    {
        if ($this->commandRunner !== null) {
            return ($this->commandRunner)($connectIp, $port, $sni);
        }

        $opensslBin = function_exists('proc_open') ? $this->findOpenSslBinary() : null;
        if ($opensslBin !== null) {
            return $this->probeWithOpenSslCli($opensslBin, $connectIp, $port, $sni);
        }

        return $this->probeWithPhpStream($connectIp, $port, $sni);
    }

    private function findOpenSslBinary(): ?string
    {
        foreach (['/usr/bin/openssl', '/usr/local/bin/openssl', '/bin/openssl'] as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }
        return null;
    }

    /**
     * @return array{ok:bool,error?:string,tls_version?:?string,alpn?:?string,key_exchange?:?string,cert_verified?:?bool,certs?:list<string>}
     */
    private function probeWithOpenSslCli(string $binary, string $connectIp, int $port, ?string $sni): array
    {
        $connectAddr = (str_contains($connectIp, ':') ? "[{$connectIp}]" : $connectIp) . ":{$port}";
        $args = [$binary, 's_client', '-connect', $connectAddr];
        if ($sni !== null) {
            $args[] = '-servername';
            $args[] = $sni;
        }
        $args[] = '-alpn';
        $args[] = 'h2,http/1.1';
        $args[] = '-showcerts';

        try {
            $process = new Process($args);
            $process->setInput('');
            $process->setTimeout(self::TIMEOUT_SECONDS);
            $exitCode = $process->run();
        } catch (ProcessTimedOutException) {
            return ['ok' => false, 'error' => 'timeout'];
        } catch (\Throwable) {
            // A failed launch may use the stream transport. Never retry a TLS failure.
            if (!isset($process) || !$process->isStarted()) {
                return $this->probeWithPhpStream($connectIp, $port, $sni);
            }
            return ['ok' => false, 'error' => 'handshake_failed'];
        }

        if (in_array($exitCode, [126, 127], true)) {
            return $this->probeWithPhpStream($connectIp, $port, $sni);
        }

        return $this->parseOpenSslOutput($process->getOutput() . "\n" . $process->getErrorOutput());
    }

    /**
     * Fallback when openssl CLI is unavailable (no Peer Temp Key available via PHP streams).
     *
     * @return array{ok:bool,error?:string,tls_version?:?string,alpn?:?string,key_exchange?:?string,cert_verified?:?bool,certs?:list<string>}
     */
    private function probeWithPhpStream(string $connectIp, int $port, ?string $sni): array
    {
        $addr = (str_contains($connectIp, ':') ? "[{$connectIp}]" : $connectIp) . ":{$port}";
        $sslOpts = [
            'verify_peer' => false,
            'verify_peer_name' => false,
            'allow_self_signed' => true,
            'capture_peer_cert' => true,
            'capture_peer_cert_chain' => true,
            'SNI_enabled' => $sni !== null,
            'alpn_protocols' => 'h2,http/1.1',
        ];
        if ($sni !== null) {
            $sslOpts['peer_name'] = $sni;
        }

        $context = stream_context_create(['ssl' => $sslOpts]);
        $errno = 0;
        $errstr = '';
        $stream = @stream_socket_client(
            "tcp://{$addr}",
            $errno,
            $errstr,
            self::TIMEOUT_SECONDS,
            STREAM_CLIENT_CONNECT,
            $context
        );
        if (!is_resource($stream)) {
            $isTimeout = ($errno === 110 || stripos($errstr, 'timed out') !== false);
            return ['ok' => false, 'error' => $isTimeout ? 'timeout' : 'connect_failed'];
        }

        stream_set_timeout($stream, self::TIMEOUT_SECONDS);
        $cryptoOk = @stream_socket_enable_crypto($stream, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        $meta = stream_get_meta_data($stream);
        $params = stream_context_get_params($stream);
        fclose($stream);

        if (!$cryptoOk) {
            return ['ok' => false, 'error' => !empty($meta['timed_out']) ? 'timeout' : 'handshake_failed'];
        }

        $crypto = $meta['crypto'] ?? [];
        $protocol = (string) ($crypto['protocol'] ?? '');
        $tlsVersion = preg_match('/TLSv([0-9.]+)/i', $protocol, $m) ? $m[1] : null;
        $alpn = isset($crypto['alpn_protocol']) && $crypto['alpn_protocol'] !== '' ? (string) $crypto['alpn_protocol'] : null;

        $certs = [];
        $sslParams = $params['options']['ssl'] ?? [];
        $chain = $sslParams['peer_certificate_chain'] ?? [];
        if (empty($chain) && isset($sslParams['peer_certificate'])) {
            $chain = [$sslParams['peer_certificate']];
        }
        foreach ($chain as $certResource) {
            $pem = '';
            if (@openssl_x509_export($certResource, $pem) && $pem !== '') {
                $certs[] = $pem;
            }
        }

        return [
            'ok' => true,
            'tls_version' => $tlsVersion,
            'alpn' => $alpn,
            'key_exchange' => null,
            'cert_verified' => null,
            'certs' => $certs,
        ];
    }

    /**
     * @param list<string> $pemCerts
     * @return array{subject:?string,issuer:?string,valid_to:?string,chain_bytes:?int,sni_matched:?bool,expired:bool,not_yet_valid:bool}
     */
    private function analyzeCertificates(array $pemCerts, ?string $sni): array
    {
        if ($pemCerts === []) {
            return [
                'subject' => null,
                'issuer' => null,
                'valid_to' => null,
                'chain_bytes' => null,
                'sni_matched' => $sni !== null ? false : null,
                'expired' => false,
                'not_yet_valid' => false,
            ];
        }

        $seenDer = [];
        $chainBytes = 0;
        foreach ($pemCerts as $pem) {
            $der = $this->pemToDer($pem);
            if ($der === null) {
                continue;
            }
            $hash = hash('sha256', $der);
            if (isset($seenDer[$hash])) {
                continue;
            }
            $seenDer[$hash] = true;
            $chainBytes += strlen($der);
        }

        $parsed = @openssl_x509_parse($pemCerts[0], true);
        if (!is_array($parsed)) {
            return [
                'subject' => null,
                'issuer' => null,
                'valid_to' => null,
                'chain_bytes' => $chainBytes > 0 ? $chainBytes : null,
                'sni_matched' => null,
                'expired' => false,
                'not_yet_valid' => false,
            ];
        }

        $dnsNames = $this->extractDnsSans($parsed['extensions']['subjectAltName'] ?? '');
        $subjectCn = $this->extractRdName($parsed['subject']['CN'] ?? null);
        $subject = $subjectCn ?? ($dnsNames[0] ?? null);

        $issuer = $this->extractRdName($parsed['issuer']['O'] ?? null)
            ?? $this->extractRdName($parsed['issuer']['CN'] ?? null);

        $now = Carbon::now()->timestamp;
        $validFromTs = isset($parsed['validFrom_time_t']) ? (int) $parsed['validFrom_time_t'] : null;
        $validToTs = isset($parsed['validTo_time_t']) ? (int) $parsed['validTo_time_t'] : null;

        $expired = $validToTs !== null && $validToTs < $now;
        $notYetValid = $validFromTs !== null && $validFromTs > $now;
        $validTo = $validToTs !== null
            ? Carbon::createFromTimestamp($validToTs, config('app.timezone') ?: 'UTC')->format('Y-m-d H:i')
            : null;

        $sniMatched = null;
        if ($sni !== null) {
            $candidates = $dnsNames !== [] ? $dnsNames : ($subjectCn !== null ? [$subjectCn] : []);
            $sniMatched = false;
            foreach ($candidates as $pattern) {
                if ($this->matchHostname($pattern, $sni)) {
                    $sniMatched = true;
                    break;
                }
            }
        }

        return [
            'subject' => $subject,
            'issuer' => $issuer,
            'valid_to' => $validTo,
            'chain_bytes' => $chainBytes > 0 ? $chainBytes : null,
            'sni_matched' => $sniMatched,
            'expired' => $expired,
            'not_yet_valid' => $notYetValid,
        ];
    }

    private function pemToDer(string $pem): ?string
    {
        if (!preg_match('/-----BEGIN CERTIFICATE-----(.*?)-----END CERTIFICATE-----/s', $pem, $m)) {
            return null;
        }
        $body = preg_replace('/\s+/', '', $m[1]);
        if (!is_string($body) || $body === '') {
            return null;
        }
        $der = base64_decode($body, true);
        return $der !== false && $der !== '' ? $der : null;
    }

    /** @return list<string> */
    private function extractDnsSans(mixed $rawSan): array
    {
        if (!is_string($rawSan) || $rawSan === '') {
            return [];
        }
        $names = [];
        foreach (explode(',', $rawSan) as $entry) {
            $entry = trim($entry);
            if (stripos($entry, 'DNS:') === 0) {
                $name = trim(substr($entry, 4));
                if ($name !== '') {
                    $names[] = strtolower($name);
                }
            }
        }
        return array_values(array_unique($names));
    }

    private function extractRdName(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = end($value);
        }
        if (!is_string($value)) {
            return null;
        }
        $trimmed = trim($value);
        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * RFC 6125 single-label wildcard matching.
     */
    private function matchHostname(string $pattern, string $hostname): bool
    {
        $pattern = rtrim(strtolower($pattern), '.');
        $hostname = rtrim(strtolower($hostname), '.');
        if ($pattern === '' || $hostname === '') {
            return false;
        }
        if ($pattern === $hostname) {
            return true;
        }
        if (str_starts_with($pattern, '*.')) {
            $suffix = substr($pattern, 2);
            if ($suffix === '' || !str_contains($suffix, '.')) {
                return false;
            }
            $parts = explode('.', $hostname, 2);
            return count($parts) === 2 && $parts[0] !== '' && $parts[1] === $suffix;
        }
        return false;
    }
}
