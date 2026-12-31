<?php

namespace Tests\Unit\Services;

use App\Services\UpdateService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class ForkUpdateTest extends TestCase
{
    public function test_fork_never_runs_the_upstream_destructive_updater(): void
    {
        Http::fake();
        Process::fake();
        Cache::put(UpdateService::CACHE_UPDATE_INFO, ['has_update' => true, 'latest_version' => 'upstream']);
        $service = new UpdateService();
        $this->assertFalse($service->checkForUpdates()['has_update']);
        $this->assertSame('deployment', $service->getCachedUpdateInfo()['update_mode']);
        $this->assertFalse($service->executeUpdate()['success']);
        Http::assertNothingSent();
        Process::assertNothingRan();
    }

    public function test_current_version_uses_clean_app_version_without_stale_cache_or_date_prefix(): void
    {
        Process::fake();
        Cache::forever(UpdateService::CACHE_VERSION_DATE, '20261124');
        Cache::forever(UpdateService::CACHE_VERSION, '2.3.0-xboard-u');

        $service = new UpdateService();
        $version = $service->getCurrentVersion();
        $this->assertMatchesRegularExpression('/^v2\.5\.3(?: \([0-9a-f]{7}\))?$/', $version);
        $this->assertSame($version, $service->checkForUpdates()['current_version']);
        $this->assertStringNotContainsString('20261124', $version);
        $this->assertStringNotContainsString('2.3.0-xboard-u', $version);
        Process::assertNothingRan();
    }
}
