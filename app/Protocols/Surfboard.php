<?php

namespace App\Protocols;

use App\Models\Server;
use App\Support\AbstractProtocol;
use App\Support\SubscriptionAddress;
use App\Support\SubscriptionHeaders;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

class Surfboard extends AbstractProtocol
{
    protected bool $supportsNativeSingBoxTransport = true;

    public $flags = ['surfboard'];
    public $allowedProtocols = [
        Server::TYPE_SHADOWSOCKS,
        Server::TYPE_VMESS,
        Server::TYPE_TROJAN,
        Server::TYPE_ANYTLS,
    ];
    const CUSTOM_TEMPLATE_FILE = 'resources/rules/custom.surfboard.conf';
    const DEFAULT_TEMPLATE_FILE = 'resources/rules/default.surfboard.conf';

    private const ALLOWED_SS_CIPHERS = [
        'aes-128-gcm',
        'aes-192-gcm',
        'aes-256-gcm',
        'chacha20-ietf-poly1305',
        '2022-blake3-aes-128-gcm',
        '2022-blake3-aes-256-gcm',
        '2022-blake3-chacha20-poly1305',
    ];

    public function handle()
    {
        $user = $this->user;
        $appName = trim(str_replace(["\r", "\n"], ' ', (string) admin_setting('app_name', 'XBoard')));
        if ($appName === '') {
            $appName = 'XBoard';
        }

        $config = (string) subscribe_template('surfboard');
        $newline = str_contains($config, "\r\n") ? "\r\n" : "\n";

        $used = $this->reservedNames($config);
        $lines = [];
        $names = [];
        foreach ($this->servers as $item) {
            $base = trim(preg_replace('/[\p{Cc},=";]/u', ' ', (string) ($item['name'] ?? '')) ?? '');
            $base = trim(preg_replace('/^[#;\[\s]+/u', '', $base) ?? '');
            if ($base === '') {
                $base = 'Node';
            }
            $name = $base;
            for ($suffix = 2; isset($used[strtoupper($name)]); $suffix++) {
                $name = $base . ' (' . $suffix . ')';
            }
            $item['name'] = $name;
            $password = $item['password'] ?? '';
            try {
                $line = match ($item['type']) {
                    Server::TYPE_SHADOWSOCKS => self::buildShadowsocksLine($password, $item),
                    Server::TYPE_VMESS => self::buildVmessLine($password, $item),
                    Server::TYPE_TROJAN => self::buildTrojanLine($password, $item),
                    Server::TYPE_ANYTLS => self::buildAnyTLSLine($password, $item),
                    default => '',
                };
            } catch (InvalidArgumentException $error) {
                Log::warning('Skipped incompatible Surfboard node', [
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
            $lines[] = $line;
            $names[] = $name;
        }

        $address = (str_contains($config, '$subs_domain') || str_contains($config, '$subs_link'))
            ? SubscriptionAddress::forCurrentResponse($user['token'])
            : null;
        $subsLink = $address ? $address->updateUrl(['flag' => 'surfboard']) : '';
        $hosts = $address?->hosts ?? [];

        $upload = round($user['u'] / (1024 * 1024 * 1024), 2);
        $download = round($user['d'] / (1024 * 1024 * 1024), 2);
        $useTraffic = $upload + $download;
        $totalTraffic = round($user['transfer_enable'] / (1024 * 1024 * 1024), 2);
        $unusedTraffic = $totalTraffic - $useTraffic;
        $expireDate = $user['expired_at'] === null ? '长期有效' : date('Y-m-d H:i:s', $user['expired_at']);
        $subscribeInfo = "title={$appName}订阅信息, content=上传流量：{$upload}GB\\n下载流量：{$download}GB\\n剩余流量：{$unusedTraffic}GB\\n套餐流量：{$totalTraffic}GB\\n到期时间：{$expireDate}";

        $rendered = $this->renderTemplate($config, $newline, [
            'proxies' => implode($newline, $lines),
            'names' => $names,
            'hosts' => $hosts,
            'subsLink' => $subsLink,
            'subscribeInfo' => $subscribeInfo,
        ]);

        return response($rendered, 200)
            ->header('Content-Type', 'text/plain; charset=utf-8')
            ->header('Subscription-Userinfo', SubscriptionHeaders::userInfo($user))
            ->header('Content-Disposition', "attachment;filename*=UTF-8''" . rawurlencode($appName) . '.conf');
    }

    private function reservedNames(string $config): array
    {
        $used = array_fill_keys(['DIRECT', 'REJECT', 'REJECT-TINYGIF', 'REJECT-DROP'], true);
        $section = '';
        foreach (preg_split('/\r?\n/', $config) as $raw) {
            $trimmed = trim($raw);
            if ($trimmed === '' || str_starts_with($trimmed, '#') || str_starts_with($trimmed, ';') || str_starts_with($trimmed, '//')) {
                continue;
            }
            if (preg_match('/^\[([^\[\]]+)\]$/D', $trimmed, $m)) {
                $section = strtolower(trim($m[1]));
                continue;
            }
            if (in_array($section, ['proxy group', 'proxy'], true) && str_contains($trimmed, '=')) {
                $name = trim(explode('=', $trimmed, 2)[0]);
                if ($name !== '' && $name !== '$proxies') {
                    $used[strtoupper($name)] = true;
                }
            }
        }
        return $used;
    }

    private static function hasActiveProxyPlaceholder(array $lines): bool
    {
        $section = '';
        foreach ($lines as $raw) {
            $trimmed = trim($raw);
            if ($trimmed === '' || str_starts_with($trimmed, '#') || str_starts_with($trimmed, ';') || str_starts_with($trimmed, '//')) {
                continue;
            }
            if (preg_match('/^\[([^\[\]]+)\]$/D', $trimmed, $m)) {
                $section = strtolower(trim($m[1]));
                continue;
            }
            if ($section === 'proxy' && $trimmed === '$proxies') {
                return true;
            }
        }
        return false;
    }

    private function renderTemplate(string $config, string $newline, array $ctx): string
    {
        $lines = preg_split('/\r?\n/', $config);
        $hasActiveProxies = self::hasActiveProxyPlaceholder($lines);
        $activeNames = $hasActiveProxies ? $ctx['names'] : [];
        $replacements = [
            '$subs_link' => $ctx['subsLink'],
            '$subs_domain' => $ctx['hosts'][0] ?? '',
            '$proxies' => $hasActiveProxies ? $ctx['proxies'] : '',
            '$proxy_group' => implode(', ', $activeNames),
            '$subscribe_info' => $ctx['subscribeInfo'],
        ];
        $section = '';
        foreach ($lines as $index => $line) {
            $trimmed = trim($line);
            if (preg_match('/^#!MANAGED-CONFIG(?:\s|$)/i', $trimmed) === 1) {
                $lines[$index] = strtr($line, [
                    '$subs_link' => $ctx['subsLink'],
                    '$subs_domain' => $ctx['hosts'][0] ?? '',
                ]);
                continue;
            }
            if (str_starts_with($trimmed, '#') || str_starts_with($trimmed, ';') || str_starts_with($trimmed, '//')) {
                continue;
            }
            if (preg_match('/^\[([^\[\]]+)\]$/D', $trimmed, $m)) {
                $section = strtolower(trim($m[1]));
                continue;
            }
            if ($section === 'rule' && preg_match('/^DOMAIN\s*,\s*\$subs_domain\s*,\s*DIRECT\s*(,.*)?$/iD', $trimmed)) {
                $lines[$index] = SubscriptionAddress::expandDomainLines(['[Rule]', $line], $ctx['hosts'], $newline)[1];
                continue;
            }
            if ($section === 'proxy group'
                && $trimmed !== ''
                && str_contains($trimmed, '$proxy_group')
                && str_contains($trimmed, '=')) {
                [$groupName, $rhs] = array_map('trim', explode('=', $trimmed, 2));
                $parts = self::splitCsv($rhs);
                if ($parts !== []) {
                    $type = array_shift($parts);
                    $outputParts = [];
                    $hasSource = false;
                    foreach ($parts as $part) {
                        if ($part === '$proxy_group') {
                            array_push($outputParts, ...$activeNames);
                            $hasSource = $hasSource || count($activeNames) > 0;
                        } else {
                            $replaced = strtr($part, $replacements);
                            $outputParts[] = $replaced;
                            if (!str_contains($replaced, '=')) {
                                $hasSource = true;
                            } else {
                                [$optKey, $optVal] = array_map('trim', explode('=', $replaced, 2));
                                $optKeyLower = strtolower($optKey);
                                if (($optKeyLower === 'policy-path' && $optVal !== '')
                                    || ($optKeyLower === 'include-other-group' && $optVal !== '')
                                    || ($optKeyLower === 'include-all-proxies' && strtolower($optVal) === 'true')) {
                                    $hasSource = true;
                                }
                            }
                        }
                    }
                    $lines[$index] = $hasSource
                        ? $groupName . ' = ' . implode(', ', [$type, ...$outputParts])
                        : $groupName . ' = select,REJECT';
                    continue;
                }
            }
            $lines[$index] = strtr($line, $replacements);
        }
        return implode($newline, $lines);
    }

    private static function splitCsv(string $value): array
    {
        $parts = [];
        $current = '';
        $inQuotes = false;
        $len = strlen($value);
        for ($i = 0; $i < $len; $i++) {
            $ch = $value[$i];
            if ($ch === '"' && ($i === 0 || $value[$i - 1] !== '\\')) {
                $inQuotes = !$inQuotes;
                $current .= $ch;
            } elseif ($ch === ',' && !$inQuotes) {
                $trimmed = trim($current);
                if ($trimmed !== '') {
                    $parts[] = $trimmed;
                }
                $current = '';
            } else {
                $current .= $ch;
            }
        }
        $trimmed = trim($current);
        if ($trimmed !== '') {
            $parts[] = $trimmed;
        }
        return $parts;
    }

    private static function value(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (!is_scalar($value) && $value !== null) {
            throw new InvalidArgumentException('invalid Surfboard field value');
        }
        $str = (string) $value;
        if (preg_match('/[\x00-\x1f\x7f]/', $str) === 1) {
            throw new InvalidArgumentException('control characters are not allowed in Surfboard fields');
        }
        return $str === '' || preg_match('/[,=\s"\\\\#;]/u', $str) === 1
            ? '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $str) . '"'
            : $str;
    }

    private static function wsHeaders(mixed $headers): ?string
    {
        if (!is_array($headers) || $headers === []) {
            return null;
        }
        $pairs = [];
        foreach ($headers as $name => $val) {
            if (!is_string($val) || $val === '' || preg_match('/[\x00-\x1f\x7f|]/', $val) === 1) {
                throw new InvalidArgumentException('invalid Surfboard ws-headers value');
            }
            if (!preg_match('/^[!#$%&\x27*+.^_`~0-9a-z-]+$/iD', (string) $name)) {
                throw new InvalidArgumentException('invalid Surfboard ws-headers name');
            }
            $pairs[] = $name . ':' . $val;
        }
        return $pairs ? implode('|', $pairs) : null;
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
        if (!in_array($cipher, self::ALLOWED_SS_CIPHERS, true)) {
            throw new InvalidArgumentException('unsupported Surfboard Shadowsocks cipher');
        }
        $config = [
            "{$server['name']}=ss",
            self::value($server['host']),
            self::value($server['port']),
            'encrypt-method=' . self::value($cipher),
            'password=' . self::value($password),
            'tfo=true',
            'udp-relay=true',
        ];

        if (data_get($protocol_settings, 'plugin') && data_get($protocol_settings, 'plugin_opts')) {
            $plugin = data_get($protocol_settings, 'plugin');
            if ($plugin !== 'obfs') {
                throw new InvalidArgumentException('unsupported Surfboard Shadowsocks plugin');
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
                throw new InvalidArgumentException('missing Surfboard Shadowsocks obfs mode');
            }
            $config[] = 'obfs=' . self::value($parsedOpts['obfs']);
            if (isset($parsedOpts['obfs-host']) && $parsedOpts['obfs-host'] !== '') {
                $config[] = 'obfs-host=' . self::value($parsedOpts['obfs-host']);
            }
            if (isset($parsedOpts['path']) && $parsedOpts['path'] !== '') {
                $config[] = 'obfs-uri=' . self::value($parsedOpts['path']);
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
        $tls = (int) data_get($protocol_settings, 'tls', 0);
        if ($tls === 2 || !in_array($tls, [0, 1], true)) {
            throw new InvalidArgumentException('unsupported Surfboard VMess TLS mode');
        }
        if (data_get($protocol_settings, 'tls_settings.ech.enabled')) {
            throw new InvalidArgumentException('Surfboard does not support ECH');
        }

        $network = data_get($protocol_settings, 'network', 'tcp');
        if (!in_array($network, [null, '', 'tcp', 'ws'], true)) {
            throw new InvalidArgumentException('unsupported Surfboard VMess transport');
        }
        if (in_array($network, [null, '', 'tcp'], true)) {
            $headerType = data_get($protocol_settings, 'network_settings.header.type');
            if ($headerType !== null && $headerType !== '' && $headerType !== 'none') {
                throw new InvalidArgumentException('unsupported Surfboard VMess TCP header');
            }
        }

        $config = [
            "{$server['name']}=vmess",
            self::value($server['host']),
            self::value($server['port']),
            'username=' . self::value($uuid),
            'vmess-aead=true',
            'tfo=true',
            'udp-relay=true',
        ];

        if ($tls === 1) {
            $config[] = 'tls=true';
            if ($tlsSettings = data_get($protocol_settings, 'tls_settings')) {
                if (data_get($tlsSettings, 'allow_insecure')) {
                    $config[] = 'skip-cert-verify=true';
                }
                if ($sni = data_get($tlsSettings, 'server_name')) {
                    $config[] = 'sni=' . self::value($sni);
                }
            }
        }
        if ($network === 'ws') {
            $config[] = 'ws=true';
            if ($wsSettings = data_get($protocol_settings, 'network_settings')) {
                if (!empty($wsSettings['max_early_data']) || !empty($wsSettings['early_data_header_name'])) {
                    throw new InvalidArgumentException('transport options cannot be represented in Surfboard');
                }
                if (!empty($wsSettings['path'])) {
                    $config[] = 'ws-path=' . self::value($wsSettings['path']);
                }
                if ($wsHeaders = self::wsHeaders($wsSettings['headers'] ?? null)) {
                    $config[] = 'ws-headers=' . self::value($wsHeaders);
                }
            }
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
        if ((int) data_get($protocol_settings, 'tls', 1) !== 1) {
            throw new InvalidArgumentException('Surfboard Trojan requires ordinary TLS');
        }
        if (data_get($protocol_settings, 'tls_settings.ech.enabled')) {
            throw new InvalidArgumentException('Surfboard does not support ECH');
        }

        $network = data_get($protocol_settings, 'network', 'tcp');
        if (!in_array($network, [null, '', 'tcp', 'ws'], true)) {
            throw new InvalidArgumentException('unsupported Surfboard Trojan transport');
        }
        if (in_array($network, [null, '', 'tcp'], true)) {
            $headerType = data_get($protocol_settings, 'network_settings.header.type');
            if ($headerType !== null && $headerType !== '' && $headerType !== 'none') {
                throw new InvalidArgumentException('unsupported Surfboard Trojan TCP header');
            }
        }

        $config = [
            "{$server['name']}=trojan",
            self::value($server['host']),
            self::value($server['port']),
            'password=' . self::value($password),
            'tfo=true',
            'udp-relay=true',
        ];
        if ($sni = data_get($protocol_settings, 'tls_settings.server_name')) {
            $config[] = 'sni=' . self::value($sni);
        }
        if (data_get($protocol_settings, 'tls_settings.allow_insecure', false)) {
            $config[] = 'skip-cert-verify=true';
        }
        if ($network === 'ws') {
            $config[] = 'ws=true';
            if ($wsSettings = data_get($protocol_settings, 'network_settings')) {
                if (!empty($wsSettings['max_early_data']) || !empty($wsSettings['early_data_header_name'])) {
                    throw new InvalidArgumentException('transport options cannot be represented in Surfboard');
                }
                if (!empty($wsSettings['path'])) {
                    $config[] = 'ws-path=' . self::value($wsSettings['path']);
                }
                if ($wsHeaders = self::wsHeaders($wsSettings['headers'] ?? null)) {
                    $config[] = 'ws-headers=' . self::value($wsHeaders);
                }
            }
        }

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
        if (data_get($protocol_settings, 'tls.ech.enabled')) {
            throw new InvalidArgumentException('Surfboard does not support ECH');
        }

        $config = [
            "{$server['name']}=anytls",
            self::value($server['host']),
            self::value($server['port']),
            'password=' . self::value($password),
            'tfo=true',
            'udp-relay=true',
        ];

        if ($serverName = data_get($protocol_settings, 'tls.server_name')) {
            $config[] = 'sni=' . self::value($serverName);
        }
        if (data_get($protocol_settings, 'tls.allow_insecure')) {
            $config[] = 'skip-cert-verify=true';
        }

        return implode(',', array_filter($config, static fn ($v) => $v !== '')) . "\r\n";
    }
}
