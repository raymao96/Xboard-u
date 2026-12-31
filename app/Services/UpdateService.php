<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

class UpdateService
{
    const CACHE_UPDATE_INFO = 'UPDATE_INFO';
    const CACHE_LAST_CHECK = 'LAST_UPDATE_CHECK';
    const CACHE_VERSION = 'CURRENT_VERSION';
    const CACHE_VERSION_DATE = 'CURRENT_VERSION_DATE';

    public function __construct(
        private readonly ?string $buildMetaPath = null,
    ) {
    }

    public function getCurrentVersion(): string
    {
        $metaPath = $this->buildMetaPath ?? base_path('.build-meta.json');
        $rawVersion = '';
        $rawCommit = '';

        if (is_file($metaPath) && is_readable($metaPath)) {
            $decoded = json_decode((string) file_get_contents($metaPath), true);
            if (is_array($decoded)) {
                $rawVersion = trim((string) ($decoded['version'] ?? ''));
                $rawCommit = trim((string) ($decoded['commit'] ?? ''));
            }
            if ($rawVersion === '') {
                $rawVersion = trim((string) config('app.version'));
            }
        } else {
            $rawVersion = trim((string) config('app.version'));
            $rawCommit = $this->resolveGitCommit();
        }

        $formattedVersion = $this->formatVersionLabel($rawVersion);
        $shortCommit = $this->formatShortCommit($rawCommit);

        return $shortCommit !== ''
            ? "{$formattedVersion} ({$shortCommit})"
            : $formattedVersion;
    }

    private function formatVersionLabel(string $version): string
    {
        if ($version === '') {
            return 'v2.5.3';
        }

        if (preg_match('/^\d+(?:\.\d+)*(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?$/', $version) === 1) {
            return 'v' . $version;
        }

        return $version;
    }

    private function formatShortCommit(string $commit): string
    {
        if ($commit === '') {
            return '';
        }

        return strtolower(substr($commit, 0, 7));
    }

    private function resolveGitCommit(): string
    {
        $gitPath = base_path('.git');
        $gitDir = null;

        if (is_dir($gitPath)) {
            $gitDir = $gitPath;
        } elseif (is_file($gitPath) && is_readable($gitPath)) {
            $content = trim((string) file_get_contents($gitPath));
            if (str_starts_with($content, 'gitdir:')) {
                $candidate = trim(substr($content, 7));
                if ($candidate !== '') {
                    $gitDir = str_starts_with($candidate, '/')
                        ? $candidate
                        : base_path($candidate);
                }
            }
        }

        if ($gitDir === null) {
            return '';
        }

        $headPath = $gitDir . '/HEAD';
        if (!is_file($headPath) || !is_readable($headPath)) {
            return '';
        }

        $head = trim((string) file_get_contents($headPath));
        if ($head === '') {
            return '';
        }

        if (!str_starts_with($head, 'ref:')) {
            return preg_match('/^[0-9a-fA-F]{7,40}$/', $head) === 1 ? $head : '';
        }

        $ref = trim(substr($head, 4));
        if ($ref === '') {
            return '';
        }

        $commonDir = $gitDir;
        $commonDirFile = $gitDir . '/commondir';
        if (is_file($commonDirFile) && is_readable($commonDirFile)) {
            $common = trim((string) file_get_contents($commonDirFile));
            if ($common !== '') {
                $commonDir = str_starts_with($common, '/')
                    ? $common
                    : $gitDir . '/' . $common;
            }
        }

        foreach (array_unique([$gitDir, $commonDir]) as $dir) {
            $refFile = $dir . '/' . $ref;
            if (is_file($refFile) && is_readable($refFile)) {
                $sha = trim((string) file_get_contents($refFile));
                if (preg_match('/^[0-9a-fA-F]{7,40}$/', $sha) === 1) {
                    return $sha;
                }
            }

            $packedRefs = $dir . '/packed-refs';
            if (is_file($packedRefs) && is_readable($packedRefs)) {
                $lines = file($packedRefs, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
                if (is_array($lines)) {
                    foreach ($lines as $line) {
                        if (str_starts_with($line, '#') || str_starts_with($line, '^')) {
                            continue;
                        }
                        $parts = preg_split('/\s+/', trim($line), 2);
                        if (is_array($parts) && count($parts) === 2 && $parts[1] === $ref) {
                            return preg_match('/^[0-9a-fA-F]{7,40}$/', $parts[0]) === 1 ? $parts[0] : '';
                        }
                    }
                }
            }
        }

        return '';
    }

    public function updateVersionCache(): void
    {
        Cache::forever(self::CACHE_VERSION_DATE, date('Ymd'));
        Cache::forever(self::CACHE_VERSION, $this->getCurrentVersion());
        Cache::forget(self::CACHE_UPDATE_INFO);
    }

    public function checkForUpdates(): array
    {
        // The original updater fetches/reset-hard to the upstream project.
        // Fork deployments must keep their reviewed code and existing data.
        $currentVersion = $this->getCurrentVersion();
        return [
            'has_update' => false,
            'is_local_newer' => false,
            'current_version' => $currentVersion,
            'latest_version' => $currentVersion,
            'update_logs' => [],
            'download_url' => '',
            'published_at' => '',
            'author' => '',
            'update_mode' => 'deployment',
        ];
    }

    public function executeUpdate(): array
    {
        return [
            'success' => false,
            'message' => 'xboard-u 请通过经过验证的源码或镜像更新，参阅 docs/UPGRADE-XBOARD-U.md。',
        ];
    }

    public function getLastCheckTime()
    {
        return Cache::get(self::CACHE_LAST_CHECK);
    }

    public function getCachedUpdateInfo(): array
    {
        // Ignore stale upstream-update metadata carried across an upgrade.
        return $this->checkForUpdates();
    }
}
