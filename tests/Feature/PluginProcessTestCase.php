<?php

namespace Tests\Feature;

use App\Services\Plugin\PluginManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

abstract class PluginProcessTestCase extends TestCase
{
    // The CLI worker and HTTP process must see the same committed rows.
    private ?string $oldUrl;

    protected PluginManager $manager;
    protected string $code;
    protected string $dir;
    protected string $tmp;

    protected function setUp(): void
    {
        $this->oldUrl = $_ENV['DATABASE_URL'] ?? null;
        $this->code = 'process_' . bin2hex(random_bytes(6));
        $this->tmp = sys_get_temp_dir() . '/xboard-' . $this->code;
        mkdir($this->tmp, 0700);
        $db = $this->tmp . '/process.sqlite';
        touch($db);
        $_ENV['DATABASE_URL'] = 'sqlite://localhost/' . rawurlencode($db);
        parent::setUp();
        $this->assertSame($db, DB::connection()->getDatabaseName());
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();
        $this->manager = app(PluginManager::class);
        $this->dir = $this->manager->getUserPluginPath($this->code);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->dir)) {
                File::deleteDirectory($this->dir);
            }
            DB::purge();
            parent::tearDown();
        } finally {
            if ($this->oldUrl === null) {
                unset($_ENV['DATABASE_URL']);
            } else {
                $_ENV['DATABASE_URL'] = $this->oldUrl;
            }
            (new \Illuminate\Filesystem\Filesystem())->deleteDirectory($this->tmp);
        }
    }
}
