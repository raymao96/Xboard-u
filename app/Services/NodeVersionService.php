<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

final class NodeVersionService
{
    private const RELEASE_URL = 'https://api.github.com/repos/Toto0912/xboard-node-u/releases/latest';
    private const CACHE_KEY = 'node:latest-stable-version';

    public static function reported(mixed $version): ?string
    {
        if (!is_string($version)) {
            return null;
        }
        $version = trim($version);
        return preg_match('/\A[A-Za-z0-9._+-]{1,64}\z/', $version) ? $version : null;
    }

    public function latestStable(): ?string
    {
        $cached = Cache::get(self::CACHE_KEY);
        if ($cached !== null) {
            return $cached;
        }

        try {
            $response = Http::acceptJson()->withUserAgent('Xboard-u')
                ->connectTimeout(2)->timeout(4)->get(self::RELEASE_URL);
        } catch (ConnectionException) {
            return null;
        }

        if (!$response->ok()) {
            return null;
        }
        $release = $response->json();
        $tag = $release['tag_name'] ?? null;
        if (!is_string($tag) || strlen($tag) > 64 || !empty($release['draft']) || !empty($release['prerelease'])
            || !preg_match('/\Av?([0-9]+\.[0-9]+\.[0-9]+)\z/', $tag, $matches)) {
            return null;
        }

        $version = 'v' . $matches[1];
        Cache::put(self::CACHE_KEY, $version, 1800);
        return $version;
    }
}
