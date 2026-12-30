<?php

namespace Tests\Feature\Admin;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class UpdateGeoIpDatabaseTest extends TestCase
{
    public function test_auto_mode_skips_quietly_when_no_source_configured(): void
    {
        config([
            'geoip.maxmind_account_id' => '',
            'geoip.maxmind_license_key' => '',
            'geoip.city_download_url' => '',
            'geoip.asn_download_url' => '',
        ]);

        $this->artisan('geoip:update --source=auto')
            ->assertExitCode(0);
    }

    public function test_invalid_source_option_fails(): void
    {
        $this->artisan('geoip:update --source=invalid')
            ->assertExitCode(1);
    }

    public function test_maxmind_mode_requires_account_id_and_license_key(): void
    {
        config([
            'geoip.maxmind_account_id' => '',
            'geoip.maxmind_license_key' => 'secret-only',
        ]);

        $this->artisan('geoip:update --source=maxmind')
            ->assertExitCode(1);
    }

    public function test_mirror_mode_preserves_existing_file_on_corrupt_download(): void
    {
        $tmpDir = sys_get_temp_dir() . '/xboard_geoip_test_' . bin2hex(random_bytes(6));
        mkdir($tmpDir, 0755, true);
        $cityPath = $tmpDir . '/GeoLite2-City.mmdb';
        $originalContent = 'existing-valid-sentinel';
        file_put_contents($cityPath, $originalContent);

        try {
            config([
                'geoip.city_db_path' => $cityPath,
                'geoip.asn_db_path' => $tmpDir . '/GeoLite2-ASN.mmdb',
                'geoip.city_download_url' => 'https://mirror.example.test/GeoLite2-City.mmdb',
                'geoip.asn_download_url' => '',
            ]);

            Http::fake([
                'https://mirror.example.test/*' => Http::response('not-a-valid-mmdb-binary', 200),
            ]);

            $this->artisan('geoip:update --source=mirror')
                ->assertExitCode(1);

            $this->assertFileExists($cityPath);
            $this->assertSame($originalContent, file_get_contents($cityPath));
        } finally {
            @unlink($cityPath);
            @rmdir($tmpDir);
        }
    }
}
