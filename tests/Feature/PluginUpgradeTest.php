<?php

namespace Tests\Feature;

use App\Models\Plugin;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Octane\Contracts\Client;
use Laravel\Octane\Swoole\ServerProcessInspector;
use Laravel\Sanctum\Sanctum;
use Mockery;
use RuntimeException;
use ZipArchive;

class PluginUpgradeTest extends PluginProcessTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->manager->upload($this->package('1.0.0'));
        $this->manager->install($this->code);
        $this->manager->enable($this->code);
    }

    private function package(string $version, string $fail = ''): UploadedFile
    {
        $path = $this->tmp . '/test.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('Example/config.json', json_encode([
            'code' => $this->code, 'version' => $version, 'name' => 'Fixture',
            'author' => 'Tests', 'description' => 'Upgrade fixture',
        ]));
        $source = <<<'PHP'
            <?php
            namespace Plugin\__CLASS_NAME__;
            use Illuminate\Support\Facades\DB;
            class Plugin extends \App\Services\Plugin\AbstractPlugin {
                private function record(string $event, array $args = []): void {
                    $dir = __TEST_DIR__;
                    $entry = [$event, '__VERSION__', getmypid(), $args];
                    file_put_contents($dir.'/trace', json_encode($entry).PHP_EOL, FILE_APPEND);
                    if (($event === '__FAIL__' || file_exists($dir.'/fail-'.$event)) && !file_exists($dir.'/allow')) {
                        throw new \RuntimeException('Simulated failure');
                    }
                }
                public function cleanup(): void { $this->record('cleanup'); }
                public function boot(): void { $this->record('boot'); }
                public function update(string $oldVersion, string $newVersion): void {
                    // The simulated callback can throw after writing data.
                    DB::table($this->getPluginCode())->insert(['implementation' => '__VERSION__']);
                    $this->record('update', [$oldVersion, $newVersion]);
                }
            }
            PHP;
        $zip->addFromString('Example/Plugin.php', strtr($source, [
            '__CLASS_NAME__' => Str::studly($this->code), '__VERSION__' => $version,
            '__TEST_DIR__' => var_export($this->tmp, true), '__FAIL__' => $fail,
        ]));
        if ($version !== '1.0.0') {
            $zip->addFromString("Example/database/migrations/2026_12_26_000001_create_$this->code.php",
                "<?php use Illuminate\\Support\\Facades\\Schema;
                return new class extends \\Illuminate\\Database\\Migrations\\Migration {
                    public function up(): void {
                        Schema::create('$this->code', fn (\$t) => \$t->string('implementation'));
                    }
                    public function down(): void { Schema::dropIfExists('$this->code'); }
                };");
        }
        if (version_compare($version, '1.2.1', '>=')) {
            $zip->addFromString("Example/database/migrations/2026_12_26_000002_extend_$this->code.php",
                "<?php use Illuminate\\Support\\Facades\\Schema;
                return new class extends \\Illuminate\\Database\\Migrations\\Migration {
                    public function up(): void {
                        Schema::table('$this->code', fn (\$t) => \$t->string('mark')->nullable());
                    }
                    public function down(): void {
                        Schema::table('$this->code', fn (\$t) => \$t->dropColumn('mark'));
                    }
                };");
        }
        $zip->close();
        return UploadedFile::fake()->createWithContent('Example.zip', File::get($path));
    }

    private function events(string $name): array
    {
        return collect(file($this->tmp . '/trace'))->map(fn ($line) => json_decode($line, true))
            ->filter(fn ($event) => $event[0] === $name)->values()->all();
    }

    private function installed(): Plugin
    {
        return Plugin::where('code', $this->code)->firstOrFail();
    }

    public function test_hot_zip_and_disabled_manual_upgrade_execute_new_code_in_fresh_processes(): void
    {
        $this->assertTrue($this->manager->upload($this->package('1.1.0')));
        $this->assertSame(['1.1.0'], DB::table($this->code)->pluck('implementation')->all());
        $this->assertSame(['1.0.0'], array_column($this->events('cleanup'), 1));
        $this->assertSame(['1.0.0', '1.1.0'], $this->events('update')[0][3]);
        $this->assertNotSame(getmypid(), $this->events('update')[0][2]);
        $this->assertTrue($this->installed()->is_enabled);

        Plugin::where('code', $this->code)->update(['is_enabled' => false]);
        $this->package('1.2.0');
        $zip = new ZipArchive();
        $zip->open($this->tmp . '/test.zip');
        foreach (['Plugin.php', 'config.json'] as $name) {
            File::put("$this->dir/$name", $zip->getFromName("Example/$name"));
        }
        $zip->close();
        $this->assertTrue($this->manager->update($this->code));
        $this->assertSame(['1.1.0', '1.2.0'], DB::table($this->code)->pluck('implementation')->all());
        $this->assertSame('1.2.0', $this->installed()->version);
        $this->assertTrue($this->installed()->is_enabled);
        $this->assertNull($this->installed()->pending_upgrade);
    }

    public function test_callback_failure_can_resume_the_same_archive_without_repeating_migrations(): void
    {
        $zip = $this->package('1.1.0', 'update');
        try {
            $this->manager->upload($zip);
            $this->fail('Failed callback reported success');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('升级', $e->getMessage());
        }
        $this->assertSame('1.0.0', $this->installed()->version);
        $this->assertFalse($this->installed()->is_enabled);
        $this->assertNotNull($this->installed()->pending_upgrade);
        $this->assertSame(0, DB::table($this->code)->count());
        $backup = dirname($this->dir) . '/.xboard-upgrades/' . $this->installed()->pending_upgrade['backup'];
        $this->assertSame('1.0.0', json_decode(File::get($backup . '/config.json'), true)['version']);
        try {
            $this->manager->upload($this->package('1.1.0', 'boot'));
            $this->fail('A different package reused the pending version');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('不一致', $e->getMessage());
        }
        File::put($this->tmp . '/allow', '1');
        $this->manager->upload($zip);
        $this->assertDirectoryDoesNotExist($backup);
        $this->assertSame('1.1.0', $this->installed()->version);
        $this->assertSame(['1.1.0'], DB::table($this->code)->pluck('implementation')->all());
        $this->assertCount(1, $this->events('cleanup'));
        $this->assertNull($this->installed()->pending_upgrade);
    }

    public function test_activation_failure_and_retry_do_not_repeat_committed_callback(): void
    {
        try {
            $this->manager->upload($this->package('1.1.0', 'boot'));
            $this->fail('Failed activation reported success');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('升级', $e->getMessage());
        }
        $this->assertSame('1.1.0', $this->installed()->version);
        $this->assertFalse($this->installed()->is_enabled);
        File::put($this->tmp . '/allow', '1');
        $this->manager->update($this->code);
        $this->assertTrue($this->installed()->is_enabled);
        $this->assertCount(1, $this->events('update'));
        $this->assertSame(['1.1.0'], DB::table($this->code)->pluck('implementation')->all());
    }

    public function test_failed_octane_reload_is_resumable_from_the_normal_admin_action(): void
    {
        $this->app->instance(Client::class, Mockery::mock(Client::class));
        $inspector = Mockery::mock(ServerProcessInspector::class);
        $inspector->shouldReceive('serverIsRunning')->twice()->andReturn(false, true);
        $inspector->shouldReceive('reloadServer')->once();
        $this->app->instance(ServerProcessInspector::class, $inspector);
        config(['octane.server' => 'swoole']);
        Sanctum::actingAs(new User(['is_admin' => true]));
        $prefix = '/api/v2/' . hash('crc32b', config('app.key')) . '/plugin/';
        $this->post($prefix . 'upload', ['file' => $this->package('1.1.0')])->assertStatus(409);
        $plugin = $this->installed();
        $this->assertFalse($plugin->is_enabled);
        $this->assertSame('1.1.0', $plugin->version);
        $this->assertTrue($plugin->pending_upgrade['booted']);
        $item = collect($this->getJson($prefix . 'getPlugins')->assertOk()->json('data'))->firstWhere('code', $this->code);
        $this->assertTrue($item['need_upgrade']);
        $this->assertTrue($item['upgrade_pending']);
        $this->assertArrayNotHasKey('pending_upgrade', $item);
        $this->assertNull($item['admin_crud_availability']);
        foreach (['enable', 'uninstall', 'delete'] as $action) {
            $this->postJson($prefix . $action, ['code' => $this->code])->assertStatus(400);
        }
        $this->postJson($prefix . 'upgrade', ['code' => $this->code])->assertOk();
        $this->assertTrue($this->installed()->is_enabled);
        $this->assertNull($this->installed()->pending_upgrade);
        $this->assertCount(1, $this->events('update'));
        $this->assertSame(['1.1.0'], DB::table($this->code)->pluck('implementation')->all());
    }

    public function test_newer_zip_recovers_then_uninstall_and_reinstall_reverse_both_real_batches(): void
    {
        $this->manager->upload($this->package('1.1.0'));
        try {
            $this->manager->upload($this->package('1.2.1', 'update'));
            $this->fail('The failed callback was accepted');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('升级', $e->getMessage());
        }

        $failed = $this->installed();
        $this->assertSame('1.1.0', $failed->version);
        $this->assertFalse($failed->is_enabled);
        $this->assertCount(2, $failed->migration_names);
        $this->assertTrue(Schema::hasColumn($this->code, 'mark'));
        $history = fn () => DB::table('migrations')->whereIn('migration', $failed->migration_names);
        $this->assertCount(2, $history()->distinct()->pluck('batch'));

        $this->manager->upload($this->package('1.2.2'));
        $this->assertSame(['1.1.0', '1.2.2'], $this->events('update')[2][3]);
        $this->assertSame(['1.1.0', '1.2.2'], DB::table($this->code)->pluck('implementation')->all());
        $this->assertTrue($this->installed()->is_enabled);
        $this->assertNull($this->installed()->pending_upgrade);

        $this->manager->disable($this->code);
        $this->assertSame(2, DB::table($this->code)->count());
        $this->manager->uninstall($this->code);
        $this->assertFalse(Schema::hasTable($this->code));
        $this->assertFalse($history()->exists());
        $this->manager->install($this->code);
        $this->assertTrue(Schema::hasColumn($this->code, 'mark'));
        $this->assertSame(0, DB::table($this->code)->count());
    }

    public function test_cleanup_failure_refreshes_the_admin_list_without_replacing_the_old_package(): void
    {
        Sanctum::actingAs(new User(['is_admin' => true]));
        $prefix = '/api/v2/' . hash('crc32b', config('app.key')) . '/plugin/';
        File::put($this->tmp . '/fail-cleanup', '1');
        $this->post($prefix . 'upload', ['file' => $this->package('1.1.0')])->assertStatus(409);
        $this->assertFalse($this->installed()->is_enabled);
        $this->assertNull($this->installed()->pending_upgrade);
        $this->assertSame('1.0.0', json_decode(File::get($this->dir . '/config.json'), true)['version']);
        $this->assertSame([], $this->events('update'));
    }

    public function test_busy_lifecycle_rejects_a_racing_upload_before_changing_files(): void
    {
        $lock = Cache::lock('plugin:lifecycle:' . Str::studly($this->code), 30);
        $this->assertTrue($lock->get());
        try {
            $this->manager->upload($this->package('1.1.0'));
            $this->fail('Overlapping update was allowed');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('其他操作', $e->getMessage());
        } finally {
            $lock->release();
        }
        $this->assertSame('1.0.0', json_decode(File::get($this->dir . '/config.json'), true)['version']);
        $this->assertSame('1.0.0', $this->installed()->version);
        $this->assertTrue($this->installed()->is_enabled);
        $this->assertSame([], $this->events('update'));
    }

    public function test_panel_update_captures_existing_files_and_rejects_a_zip_missing_history(): void
    {
        $this->manager->upload($this->package('1.1.0'));
        $expected = $this->installed()->migration_names;
        $this->assertCount(1, $expected);
        // This test owns a separate SQLite file. Simulate the panel schema change on an installed plugin.
        $migration = require database_path('migrations/2026_12_26_000001_track_plugin_migrations_and_pending_upgrades.php');
        $migration->down();
        $migration->up();
        $this->assertSame($expected, $this->installed()->migration_names);

        $this->package('1.2.0');
        $zip = new ZipArchive();
        $path = $this->tmp . '/test.zip';
        $zip->open($path);
        $zip->deleteName('Example/database/migrations/' . $expected[0] . '.php');
        $zip->close();
        try {
            $this->manager->upload(UploadedFile::fake()->createWithContent('Example.zip', File::get($path)));
            $this->fail('The incoming ZIP omitted an executed migration');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($expected[0], $e->getMessage());
        }
        $this->assertSame('1.1.0', json_decode(File::get($this->dir . '/config.json'), true)['version']);
        $this->assertSame('1.1.0', $this->installed()->version);
        $this->assertTrue($this->installed()->is_enabled);
        $this->assertCount(1, $this->events('cleanup'));
        $this->assertCount(1, $this->events('update'));
    }
}
