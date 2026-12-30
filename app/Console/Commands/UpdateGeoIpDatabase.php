<?php

namespace App\Console\Commands;

use App\Support\ClientIp;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

class UpdateGeoIpDatabase extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'geoip:update {--source=auto : Update source (auto, maxmind, or mirror)}';

    /**
     * The console command description.
     */
    protected $description = 'Download and atomically update local GeoLite2-City and GeoLite2-ASN databases';

    private const MAXMIND_DOWNLOAD_TEMPLATE = 'https://download.maxmind.com/geoip/databases/%s/download?suffix=tar.gz';

    public function handle(): int
    {
        $requestedSource = strtolower(trim((string) $this->option('source')));
        if (!in_array($requestedSource, ['auto', 'maxmind', 'mirror'], true)) {
            $this->error("Invalid --source option: {$requestedSource}. Expected auto, maxmind, or mirror.");
            return self::FAILURE;
        }

        $accountId = trim((string) config('geoip.maxmind_account_id', ''));
        $licenseKey = trim((string) config('geoip.maxmind_license_key', ''));
        $cityUrl = trim((string) config('geoip.city_download_url', ''));
        $asnUrl = trim((string) config('geoip.asn_download_url', ''));

        $hasMaxMind = $accountId !== '' && $licenseKey !== '';
        $hasMirror = $cityUrl !== '' || $asnUrl !== '';

        $effectiveSource = match ($requestedSource) {
            'maxmind' => 'maxmind',
            'mirror' => 'mirror',
            default => $hasMaxMind ? 'maxmind' : ($hasMirror ? 'mirror' : 'none'),
        };

        if ($effectiveSource === 'none') {
            $this->info('GeoIP update skipped: no MaxMind credentials or mirror URLs configured.');
            return self::SUCCESS;
        }

        if ($effectiveSource === 'maxmind' && !$hasMaxMind) {
            $this->error('MaxMind source requires both MAXMIND_ACCOUNT_ID and MAXMIND_LICENSE_KEY.');
            return self::FAILURE;
        }

        if ($effectiveSource === 'mirror' && !$hasMirror) {
            $this->error('Mirror source requires GEOIP_CITY_DOWNLOAD_URL and/or GEOIP_ASN_DOWNLOAD_URL.');
            return self::FAILURE;
        }

        if (!class_exists(\GeoIp2\Database\Reader::class)) {
            $this->error('The geoip2/geoip2 package is not installed.');
            return self::FAILURE;
        }

        $targets = [
            'GeoLite2-City' => [
                'path' => ClientIp::resolveDbPath((string) config('geoip.city_db_path', 'storage/app/geoip/GeoLite2-City.mmdb')),
                'url' => $effectiveSource === 'maxmind'
                    ? sprintf(self::MAXMIND_DOWNLOAD_TEMPLATE, 'GeoLite2-City')
                    : $cityUrl,
            ],
            'GeoLite2-ASN' => [
                'path' => ClientIp::resolveDbPath((string) config('geoip.asn_db_path', 'storage/app/geoip/GeoLite2-ASN.mmdb')),
                'url' => $effectiveSource === 'maxmind'
                    ? sprintf(self::MAXMIND_DOWNLOAD_TEMPLATE, 'GeoLite2-ASN')
                    : $asnUrl,
            ],
        ];

        $anyUpdated = false;
        $hasFailure = false;

        foreach ($targets as $edition => $target) {
            if ($target['url'] === '') {
                $this->line("Skipping {$edition}: no download URL configured.");
                continue;
            }

            $ok = $this->downloadAndReplace(
                edition: $edition,
                url: $target['url'],
                destinationPath: $target['path'],
                basicAuth: $effectiveSource === 'maxmind' ? [$accountId, $licenseKey] : null,
            );

            if ($ok) {
                $anyUpdated = true;
            } else {
                $hasFailure = true;
            }
        }

        if ($anyUpdated) {
            ClientIp::resetGeoIpReaders();
        }

        return $hasFailure ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Download an archive or raw .mmdb file, validate with GeoIp2 Reader, and atomically replace destination.
     *
     * @param array{0: string, 1: string}|null $basicAuth
     */
    private function downloadAndReplace(
        string $edition,
        string $url,
        string $destinationPath,
        ?array $basicAuth
    ): bool {
        $dir = dirname($destinationPath);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            $this->error("Failed to create directory: {$dir}");
            return false;
        }

        $token = bin2hex(random_bytes(8));
        $downloadTmp = "{$destinationPath}.download.{$token}";
        $mmdbTmp = "{$destinationPath}.tmp.{$token}";
        $extractDir = "{$dir}/.extract_{$token}";

        try {
            $request = Http::timeout(120)->connectTimeout(15);
            if ($basicAuth !== null) {
                $request = $request->withBasicAuth($basicAuth[0], $basicAuth[1]);
            }

            $response = $request->sink($downloadTmp)->get($url);
            if (!$response->successful()) {
                $this->error("Failed to download {$edition}: HTTP {$response->status()}");
                return false;
            }

            if (!is_file($downloadTmp) || filesize($downloadTmp) === 0) {
                $this->error("Downloaded {$edition} file is empty.");
                return false;
            }

            $isGzip = $this->looksLikeGzip($downloadTmp, $url, (string) $response->header('Content-Type'));
            if ($isGzip) {
                $extractedPath = $this->extractMmdbFromTarGz($downloadTmp, $extractDir, $mmdbTmp);
                if ($extractedPath === null) {
                    $this->error("Failed to extract .mmdb from {$edition} archive.");
                    return false;
                }
            } else {
                if (!@rename($downloadTmp, $mmdbTmp)) {
                    $this->error("Failed to stage {$edition} database file.");
                    return false;
                }
            }

            $validationError = $this->validateMmdbFile($mmdbTmp, $edition);
            if ($validationError !== null) {
                $this->error("Invalid {$edition} database: {$validationError}");
                return false;
            }

            @chmod($mmdbTmp, 0644);
            if (!@rename($mmdbTmp, $destinationPath)) {
                $this->error("Failed to atomically replace {$destinationPath}.");
                return false;
            }

            $this->info("Updated {$edition} -> {$destinationPath}");
            return true;
        } catch (\Throwable $e) {
            $this->error("Error updating {$edition}: {$e->getMessage()}");
            return false;
        } finally {
            @unlink($downloadTmp);
            @unlink($mmdbTmp);
            $this->removeDirectory($extractDir);
        }
    }

    private function looksLikeGzip(string $filePath, string $url, string $contentType): bool
    {
        $handle = @fopen($filePath, 'rb');
        if ($handle !== false) {
            $magic = fread($handle, 2);
            fclose($handle);
            if ($magic === "\x1f\x8b") {
                return true;
            }
        }

        $lowerUrl = strtolower((string) parse_url($url, PHP_URL_PATH));
        if (str_ends_with($lowerUrl, '.tar.gz') || str_ends_with($lowerUrl, '.tgz')) {
            return true;
        }

        return str_contains(strtolower($contentType), 'gzip');
    }

    private function extractMmdbFromTarGz(string $archivePath, string $extractDir, string $outputPath): ?string
    {
        if (!class_exists(\PharData::class)) {
            return null;
        }

        $tarGzPath = $archivePath . '.tar.gz';
        if (!@rename($archivePath, $tarGzPath)) {
            return null;
        }

        try {
            if (!@mkdir($extractDir, 0700, true) && !is_dir($extractDir)) {
                return null;
            }

            $phar = new \PharData($tarGzPath);
            $phar->extractTo($extractDir, null, true);

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($extractDir, \FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $fileInfo) {
                if ($fileInfo->isFile() && strtolower($fileInfo->getExtension()) === 'mmdb') {
                    if (@copy($fileInfo->getPathname(), $outputPath)) {
                        return $outputPath;
                    }
                    return null;
                }
            }

            return null;
        } catch (\Throwable) {
            return null;
        } finally {
            @unlink($tarGzPath);
        }
    }

    private function validateMmdbFile(string $path, string $edition): ?string
    {
        try {
            $reader = new \GeoIp2\Database\Reader($path);
            $metadata = $reader->metadata();
            $reader->close();

            if (!is_string($metadata->databaseType) || $metadata->databaseType === '') {
                return 'missing databaseType metadata';
            }

            $expectedTypeKeyword = match ($edition) {
                'GeoLite2-City' => 'City',
                'GeoLite2-ASN' => 'ASN',
                default => '',
            };
            if ($expectedTypeKeyword !== '' && stripos($metadata->databaseType, $expectedTypeKeyword) === false) {
                return "unexpected databaseType '{$metadata->databaseType}' for {$edition} (expected to contain '{$expectedTypeKeyword}')";
            }

            return null;
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }

        @rmdir($dir);
    }
}
