<?php

namespace App\Protocols;

use App\Models\Server;
use App\Support\AbstractProtocol;
use App\Support\LoonTemplate;
use App\Support\SubscriptionAddress;
use App\Support\SubscriptionHeaders;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class Loon extends AbstractProtocol
{
    public $flags = ['loon'];

    public $allowedProtocols = [
        Server::TYPE_SHADOWSOCKS,
        Server::TYPE_VMESS,
        Server::TYPE_TROJAN,
        Server::TYPE_HYSTERIA,
        Server::TYPE_VLESS,
        Server::TYPE_ANYTLS,
    ];

    protected function filterServersByVersion()
    {
        $servers = parent::filterServersByVersion();
        return array_filter($servers, function ($server) {
            $settings = $server['protocol_settings'] ?? [];
            if ($server['type'] === Server::TYPE_HYSTERIA) {
                return (int) ($settings['version'] ?? 0) === 2 && $this->supports('3.1.3', 637, true);
            }
            if ($server['type'] === Server::TYPE_TROJAN) {
                return (int) ($settings['tls'] ?? 1) === 2
                    ? $this->supports('3.5.0', 970, false)
                    : $this->supports('3.2.1', 0, true);
            }
            return true;
        });
    }

    private function supports(string $release, int $build, bool $unknown): bool
    {
        $version = $this->clientVersion;
        if (preg_match('~\bLoon[/ ]+v?\d+\.\d+(?:\.\d+)?\s*\((?:build\s*)?(\d{3,})\)~i', (string) $this->userAgent, $m)) {
            $version = $m[1];
        }
        if (!$version) return $unknown;
        return ctype_digit($version) ? (int) $version >= $build : version_compare($version, $release, '>=');
    }

    public function handle()
    {
        $template = LoonTemplate::state()['template'];
        $isRemoteNodes = request()->query('loon_nodes') === '1' || request()->query('nodelist') === '1';
        if ($isRemoteNodes) {
            $nodes = $this->nodeLines($template['names']);
            $body = $nodes ? base64_encode(implode("\n", $nodes)."\n") : '';
        } else {
            $nodes = $template['proxyLine'] === null ? [] : $this->nodeLines($template['names']);
            $remote = $template['remoteLine'] !== null;
            $address = $remote || str_contains(implode("\n", $template['lines']), '$subs_domain')
                ? SubscriptionAddress::forCurrentResponse($this->user['token'])
                : null;
            $nodesUrl = $remote ? $address->updateUrl(['loon_nodes' => '1']) : null;
            $body = LoonTemplate::render($template, $nodes, $address?->hosts ?? [], $nodesUrl);
        }
        $headers = [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'private, no-store',
            'Subscription-Userinfo' => SubscriptionHeaders::userInfo($this->user),
        ];
        if (!$isRemoteNodes) {
            $appName = rawurlencode((string) admin_setting('app_name', 'XBoard'));
            $timestamp = date('YmdHis');
            $headers['Content-Disposition'] = "attachment;filename*=UTF-8''{$appName}_{$timestamp}.conf";
        }
        $response = response($body, 200, $headers);
        $response->setVary('User-Agent', false);
        return $response;
    }

    private function nodeLines(array $used): array
    {
        $used['PROXY'] = true;
        $nodes = [];
        foreach ($this->servers as $item) {
            $base = trim(preg_replace('/[\p{Cc},=";]/u', ' ', (string) ($item['name'] ?? '')) ?? '');
            $base = trim(preg_replace('/^[#;\[\s]+/u', '', $base) ?? '');
            if ($base === '') $base = 'Node';
            $name = $base;
            for ($suffix = 2; isset($used[strtoupper($name)]); $suffix++) {
                $name = $base.' ('.$suffix.')';
            }
            $item['name'] = $name;
            $password = $item['password'] ?? '';
            try {
                $line = match ($item['type']) {
                    Server::TYPE_SHADOWSOCKS => self::buildShadowsocksLine($password, $item),
                    Server::TYPE_VMESS => self::buildVmessLine($password, $item),
                    Server::TYPE_TROJAN => self::buildTrojanLine($password, $item),
                    Server::TYPE_HYSTERIA => self::buildHysteriaLine($password, $item),
                    Server::TYPE_VLESS => self::buildVlessLine($password, $item),
                    Server::TYPE_ANYTLS => self::buildAnyTLSLine($password, $item),
                    default => '',
                };
            } catch (InvalidArgumentException $error) {
                Log::warning('Skipped incompatible Loon node', [
                    'node_id' => $item['id'] ?? null,
                    'reason' => $error->getMessage(),
                ]);
                continue;
            }
            $line = rtrim((string) $line, "\r\n");
            if ($line === '' || strpbrk($line, "\r\n") !== false) {
                continue;
            }
            $used[strtoupper($name)] = true;
            $nodes[$name] = $line;
        }
        return $nodes;
    }

    private static function appendTransport(array &$config, $protocol_settings): void
    {
        switch (data_get($protocol_settings, 'network')) {
            case 'ws':
                $config[] = 'transport=ws';
                if ($path = data_get($protocol_settings, 'network_settings.path')) {
                    $config[] = 'path=' . self::fieldValue($path);
                }
                if ($host = data_get($protocol_settings, 'network_settings.headers.Host')) {
                    $config[] = 'host=' . self::fieldValue($host);
                }
                break;
            case 'grpc':
                $config[] = 'transport=grpc';
                if ($serviceName = data_get($protocol_settings, 'network_settings.serviceName')) {
                    $config[] = 'grpc-service-name=' . self::fieldValue($serviceName);
                }
                break;
            case 'h2':
                $config[] = 'transport=h2';
                if ($path = data_get($protocol_settings, 'network_settings.path')) {
                    $config[] = 'path=' . self::fieldValue($path);
                }
                if ($host = data_get($protocol_settings, 'network_settings.host')) {
                    $scalarHost = is_array($host) ? ($host[0] ?? null) : $host;
                    if (is_string($scalarHost) && $scalarHost !== '') {
                        $config[] = 'host=' . self::fieldValue($scalarHost);
                    }
                }
                break;
        }
    }

    private static function fieldValue(mixed $value, bool $positional = false): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (!is_scalar($value) && $value !== null) {
            throw new InvalidArgumentException('invalid Loon field value');
        }
        $str = (string) $value;
        if (preg_match('/[\x00-\x1f\x7f]/', $str) === 1) {
            throw new InvalidArgumentException('control characters are not allowed in Loon node fields');
        }
        if (str_contains($str, '"')) {
            throw new InvalidArgumentException('double quotes are not representable in Loon node fields');
        }
        $pattern = $positional ? '/[,=\s#;]/u' : '/[,#\s;]/u';
        if ($str === '' || preg_match($pattern, $str) === 1) {
            return '"' . $str . '"';
        }
        return $str;
    }

    private static function httpUpgradeHost(array $protocolSettings, array $server, bool $fallbackServerHost): ?string
    {
        $host = data_get($protocolSettings, 'network_settings.host');
        if (is_array($host)) {
            foreach ($host as $candidate) {
                if (is_string($candidate) && $candidate !== '') {
                    return $candidate;
                }
            }
            $host = null;
        }
        if (is_string($host) && $host !== '') {
            return $host;
        }
        $headers = data_get($protocolSettings, 'network_settings.headers');
        if (is_array($headers)) {
            foreach ($headers as $key => $val) {
                if (strcasecmp((string) $key, 'Host') === 0 && is_string($val) && $val !== '') {
                    return $val;
                }
            }
        }
        return $fallbackServerHost ? (string) ($server['host'] ?? '') : null;
    }

    public static function buildShadowsocks($password, $server)
    {
        try {
            return self::buildShadowsocksLine($password, $server);
        } catch (InvalidArgumentException) {
            return '';
        }
    }

    private static function buildShadowsocksLine($password, array $server): string
    {
        $protocol_settings = $server['protocol_settings'] ?? [];
        $cipher = data_get($protocol_settings, 'cipher');
        if (!is_string($cipher) || $cipher === '') {
            throw new InvalidArgumentException('missing Shadowsocks cipher');
        }

        $config = [
            "{$server['name']}=Shadowsocks",
            self::fieldValue($server['host'], true),
            self::fieldValue($server['port'], true),
            self::fieldValue($cipher, true),
            self::fieldValue($password, true),
            'fast-open=false',
            'udp=true',
        ];

        if (data_get($protocol_settings, 'plugin') && data_get($protocol_settings, 'plugin_opts')) {
            $plugin = data_get($protocol_settings, 'plugin');
            if ($plugin !== 'obfs') {
                throw new InvalidArgumentException('unsupported Loon Shadowsocks plugin');
            }
            $pluginOpts = (string) data_get($protocol_settings, 'plugin_opts', '');
            $parsedOpts = collect(explode(';', $pluginOpts))
                ->filter()
                ->mapWithKeys(function ($pair) {
                    if (!str_contains($pair, '=')) {
                        return [];
                    }
                    [$key, $value] = explode('=', $pair, 2);
                    return [trim($key) => trim($value)];
                })
                ->all();
            if (empty($parsedOpts['obfs'])) {
                throw new InvalidArgumentException('missing Shadowsocks obfs mode');
            }
            $config[] = 'obfs-name=' . self::fieldValue($parsedOpts['obfs']);
            if (isset($parsedOpts['obfs-host']) && $parsedOpts['obfs-host'] !== '') {
                $config[] = 'obfs-host=' . self::fieldValue($parsedOpts['obfs-host']);
            }
            if (isset($parsedOpts['path']) && $parsedOpts['path'] !== '') {
                $config[] = 'obfs-uri=' . self::fieldValue($parsedOpts['path']);
            }
        }

        return implode(',', array_filter($config, static fn ($v) => $v !== '')) . "\r\n";
    }

    public static function buildVmess($uuid, $server)
    {
        try {
            return self::buildVmessLine($uuid, $server);
        } catch (InvalidArgumentException) {
            return '';
        }
    }

    private static function buildVmessLine($uuid, array $server): string
    {
        $protocol_settings = $server['protocol_settings'] ?? [];
        if ((int) data_get($protocol_settings, 'tls', 0) === 2) {
            throw new InvalidArgumentException('Loon VMess does not support Reality');
        }

        $config = [
            "{$server['name']}=vmess",
            self::fieldValue($server['host'], true),
            self::fieldValue($server['port'], true),
            'auto',
            self::fieldValue($uuid, true),
            'fast-open=false',
            'udp=true',
            'alterId=0',
        ];

        if (data_get($protocol_settings, 'tls')) {
            $config[] = 'over-tls=true';
            if ($tls_settings = data_get($protocol_settings, 'tls_settings')) {
                $config[] = 'skip-cert-verify=' . (data_get($tls_settings, 'allow_insecure') ? 'true' : 'false');
                if ($sni = data_get($tls_settings, 'server_name')) {
                    $config[] = 'tls-name=' . self::fieldValue($sni);
                }
            }
        }

        $network = data_get($protocol_settings, 'network');
        switch ($network) {
            case null:
            case '':
            case 'tcp':
                $tcpSettings = data_get($protocol_settings, 'network_settings', []);
                $headerType = data_get($tcpSettings, 'header.type');
                if ($headerType === 'http') {
                    $config[] = 'transport=http';
                    if ($paths = data_get($tcpSettings, 'header.request.path')) {
                        $path = is_array($paths) ? $paths[array_rand($paths)] : $paths;
                        if (is_string($path) && $path !== '') {
                            $config[] = 'path=' . self::fieldValue($path);
                        }
                    }
                    if ($hosts = data_get($tcpSettings, 'header.request.headers.Host')) {
                        $host = is_array($hosts) ? $hosts[array_rand($hosts)] : $hosts;
                        if (is_string($host) && $host !== '') {
                            $config[] = 'host=' . self::fieldValue($host);
                        }
                    }
                } elseif ($headerType !== null && $headerType !== '' && $headerType !== 'none') {
                    throw new InvalidArgumentException('unsupported Loon VMess TCP header');
                } else {
                    $config[] = 'transport=tcp';
                }
                break;
            case 'ws':
            case 'grpc':
            case 'h2':
                self::appendTransport($config, $protocol_settings);
                break;
            case 'httpupgrade':
                $config[] = 'transport=httpupgrade';
                if ($path = data_get($protocol_settings, 'network_settings.path')) {
                    $config[] = 'path=' . self::fieldValue($path);
                }
                if ($host = self::httpUpgradeHost($protocol_settings, $server, false)) {
                    $config[] = 'host=' . self::fieldValue($host);
                }
                break;
            default:
                throw new InvalidArgumentException('unsupported Loon VMess transport');
        }

        return implode(',', $config) . "\r\n";
    }

    public static function buildTrojan($password, $server)
    {
        try {
            return self::buildTrojanLine($password, $server);
        } catch (InvalidArgumentException) {
            return '';
        }
    }

    private static function buildTrojanLine($password, array $server): string
    {
        $protocol_settings = $server['protocol_settings'] ?? [];
        $tlsMode = (int) data_get($protocol_settings, 'tls', 1);
        if (!in_array($tlsMode, [1, 2], true)) {
            throw new InvalidArgumentException('unsupported Loon Trojan TLS mode');
        }

        $config = [
            "{$server['name']}=trojan",
            self::fieldValue($server['host'], true),
            self::fieldValue($server['port'], true),
            self::fieldValue($password, true),
        ];

        switch ($tlsMode) {
            case 2: // Reality
                if ($serverName = data_get($protocol_settings, 'reality_settings.server_name')) {
                    $config[] = 'sni=' . self::fieldValue($serverName);
                }
                if ($pubkey = data_get($protocol_settings, 'reality_settings.public_key')) {
                    $config[] = 'public-key=' . self::fieldValue($pubkey);
                }
                if ($shortid = data_get($protocol_settings, 'reality_settings.short_id')) {
                    $config[] = 'short-id=' . self::fieldValue($shortid);
                }
                $config[] = 'skip-cert-verify=' . (data_get($protocol_settings, 'reality_settings.allow_insecure', false) ? 'true' : 'false');
                break;
            default: // Standard TLS
                if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
                    $config[] = 'tls-name=' . self::fieldValue($serverName);
                }
                $config[] = 'skip-cert-verify=' . (data_get($protocol_settings, 'tls_settings.allow_insecure', false) ? 'true' : 'false');
                break;
        }

        switch (data_get($protocol_settings, 'network', 'tcp')) {
            case null:
            case '':
            case 'tcp':
                $headerType = data_get($protocol_settings, 'network_settings.header.type');
                if ($headerType !== null && $headerType !== '' && $headerType !== 'none') {
                    throw new InvalidArgumentException('unsupported Loon Trojan TCP header');
                }
                break;
            case 'ws':
            case 'grpc':
            case 'h2':
                self::appendTransport($config, $protocol_settings);
                break;
            case 'httpupgrade':
                $config[] = 'transport=httpupgrade';
                if ($path = data_get($protocol_settings, 'network_settings.path')) {
                    $config[] = 'path=' . self::fieldValue($path);
                }
                if ($host = self::httpUpgradeHost($protocol_settings, $server, true)) {
                    $config[] = 'host=' . self::fieldValue($host);
                }
                break;
            default:
                throw new InvalidArgumentException('unsupported Loon Trojan transport');
        }

        return implode(',', array_filter($config, static fn ($v) => $v !== '')) . "\r\n";
    }

    public static function buildVless($password, $server)
    {
        try {
            return self::buildVlessLine($password, $server);
        } catch (InvalidArgumentException) {
            return '';
        }
    }

    private static function buildVlessLine($password, array $server): string
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);

        if ((bool) data_get($protocol_settings, 'encryption.enabled', false)) {
            $enc = data_get($protocol_settings, 'encryption.encryption');
            $encText = is_string($enc) ? trim($enc) : '';
            if (strcasecmp($encText, 'none') !== 0) {
                throw new InvalidArgumentException('VLESS Encryption is not supported in Loon');
            }
        }

        $config = [
            "{$server['name']}=VLESS",
            self::fieldValue($server['host'], true),
            self::fieldValue($server['port'], true),
            self::fieldValue($password, true),
            'udp=true',
        ];

        if ($flow = data_get($protocol_settings, 'flow')) {
            $config[] = 'flow=' . self::fieldValue($flow);
        }

        switch (data_get($protocol_settings, 'tls')) {
            case 1:
                $config[] = 'over-tls=true';
                $config[] = 'skip-cert-verify=' . (data_get($protocol_settings, 'tls_settings.allow_insecure', false) ? 'true' : 'false');
                if ($serverName = data_get($protocol_settings, 'tls_settings.server_name')) {
                    $config[] = 'sni=' . self::fieldValue($serverName);
                }
                break;
            case 2:
                $config[] = 'over-tls=true';
                $config[] = 'skip-cert-verify=' . (data_get($protocol_settings, 'reality_settings.allow_insecure', false) ? 'true' : 'false');
                if ($serverName = data_get($protocol_settings, 'reality_settings.server_name')) {
                    $config[] = 'sni=' . self::fieldValue($serverName);
                }
                if ($pubkey = data_get($protocol_settings, 'reality_settings.public_key')) {
                    $config[] = 'public-key=' . self::fieldValue($pubkey);
                }
                if ($shortid = data_get($protocol_settings, 'reality_settings.short_id')) {
                    $config[] = 'short-id=' . self::fieldValue($shortid);
                }
                break;
            default:
                $config[] = 'over-tls=false';
                break;
        }

        switch (data_get($protocol_settings, 'network')) {
            case 'ws':
            case 'grpc':
            case 'h2':
                self::appendTransport($config, $protocol_settings);
                break;
            case 'httpupgrade':
                $config[] = 'transport=httpupgrade';
                if ($path = data_get($protocol_settings, 'network_settings.path')) {
                    $config[] = 'path=' . self::fieldValue($path);
                }
                if ($host = self::httpUpgradeHost($protocol_settings, $server, true)) {
                    $config[] = 'host=' . self::fieldValue($host);
                }
                break;
            case null:
            case '':
            case 'tcp':
                $headerType = data_get($protocol_settings, 'network_settings.header.type');
                if ($headerType !== null && $headerType !== '' && $headerType !== 'none') {
                    throw new InvalidArgumentException('unsupported Loon VLESS TCP header');
                }
                $config[] = 'transport=tcp';
                break;
            default:
                throw new InvalidArgumentException('unsupported Loon VLESS transport');
        }

        return implode(',', array_filter($config, static fn ($v) => $v !== '')) . "\r\n";
    }

    public static function buildHysteria($password, $server, $user)
    {
        try {
            return self::buildHysteriaLine($password, $server);
        } catch (InvalidArgumentException) {
            return '';
        }
    }

    private static function buildHysteriaLine($password, array $server): string
    {
        $protocol_settings = $server['protocol_settings'] ?? [];
        if ((int) ($protocol_settings['version'] ?? 0) !== 2) {
            throw new InvalidArgumentException('Loon only supports Hysteria2');
        }
        $config = [
            "{$server['name']}=Hysteria2",
            self::fieldValue($server['host'], true),
            self::fieldValue($server['port'], true),
            self::fieldValue($password, true),
        ];
        if ($sni = data_get($protocol_settings, 'tls.server_name')) {
            $config[] = 'sni=' . self::fieldValue($sni);
        }
        if (data_get($protocol_settings, 'tls.allow_insecure')) {
            $config[] = 'skip-cert-verify=true';
        }
        if ($down = data_get($protocol_settings, 'bandwidth.down')) {
            $config[] = 'download-bandwidth=' . self::fieldValue($down);
        }
        if (data_get($protocol_settings, 'obfs.open')) {
            $type = strtolower(trim((string) (data_get($protocol_settings, 'obfs.type') ?? 'salamander')));
            $secret = data_get($protocol_settings, 'obfs.password');
            if (!in_array($type, ['salamander', 'gecko'], true) || !is_string($secret) || $secret === '') {
                throw new InvalidArgumentException('unsupported or missing Loon Hysteria2 obfuscation');
            }
            $config[] = $type . '-password=' . self::fieldValue($secret);
        }
        $ports = trim((string) ($server['ports'] ?? ''));
        if ($ports !== '') {
            $config[] = 'server-ports=' . self::fieldValue(str_replace('-', ':', $ports));
            $config[] = 'hop-interval=' . self::fieldValue(\App\Support\Hysteria2PortHopping::interval($protocol_settings));
        }
        $config[] = 'udp=true';
        return implode(',', array_filter($config, static fn ($v) => $v !== '')) . "\r\n";
    }

    public static function buildAnyTLS($password, $server)
    {
        try {
            return self::buildAnyTLSLine($password, $server);
        } catch (InvalidArgumentException) {
            return '';
        }
    }

    private static function buildAnyTLSLine($password, array $server): string
    {
        $protocol_settings = data_get($server, 'protocol_settings', []);

        $config = [
            "{$server['name']}=anytls",
            self::fieldValue($server['host'], true),
            self::fieldValue($server['port'], true),
            self::fieldValue($password, true),
            'udp=true',
        ];

        if ($serverName = data_get($protocol_settings, 'tls.server_name')) {
            $config[] = 'sni=' . self::fieldValue($serverName);
        }
        if (data_get($protocol_settings, 'tls.allow_insecure')) {
            $config[] = 'skip-cert-verify=true';
        }

        return implode(',', array_filter($config, static fn ($v) => $v !== '')) . "\r\n";
    }
}
