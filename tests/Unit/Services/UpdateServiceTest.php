<?php

namespace Tests\Unit\Services;

use App\Services\UpdateService;
use Tests\TestCase;

class UpdateServiceTest extends TestCase
{
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->tempFiles = [];
        parent::tearDown();
    }

    private function writeBuildMeta(array $data): string
    {
        $path = tempnam(sys_get_temp_dir(), 'xboard_meta_');
        $this->tempFiles[] = $path;
        file_put_contents($path, json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        return $path;
    }

    public function test_returns_version_and_short_commit_when_build_meta_is_complete(): void
    {
        $metaPath = $this->writeBuildMeta([
            'version' => '2.5.2',
            'commit' => 'A1B2C3D4E5F67890123456789012345678901234',
        ]);

        $service = new UpdateService($metaPath);
        $this->assertSame('v2.5.2 (a1b2c3d)', $service->getCurrentVersion());
    }

    public function test_preserves_branch_tag_and_appends_short_commit(): void
    {
        $metaPath = $this->writeBuildMeta([
            'version' => 'rapps',
            'commit' => 'deadbeef0123456789',
        ]);

        $service = new UpdateService($metaPath);
        $this->assertSame('rapps (deadbee)', $service->getCurrentVersion());
    }

    public function test_returns_version_only_when_build_meta_commit_is_missing(): void
    {
        $metaPath = $this->writeBuildMeta([
            'version' => 'v2.5.2',
            'commit' => '',
        ]);

        $service = new UpdateService($metaPath);
        $this->assertSame('v2.5.2', $service->getCurrentVersion());
    }

    public function test_falls_back_to_app_version_when_build_meta_file_does_not_exist(): void
    {
        config(['app.version' => '2.5.2']);
        $missingPath = sys_get_temp_dir() . '/xboard_meta_missing_' . uniqid('', true) . '.json';

        $service = new UpdateService($missingPath);
        $this->assertMatchesRegularExpression('/^v2\.5\.2(?: \([0-9a-f]{7}\))?$/', $service->getCurrentVersion());
    }
}
