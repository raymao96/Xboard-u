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
use PHPUnit\Framework\Attributes\DataProvider;
use ZipArchive;

class PluginInstallTest extends PluginProcessTestCase
{
    private string $prefix;
    private string $create;

    protected function setUp(): void
    {
        parent::setUp();
        $this->prefix = '/api/v2/' . hash('crc32b', config('app.key')) . '/plugin/';
        Sanctum::actingAs(new User(['is_admin' => true]));
        $this->create = '2026_12_26_000011_create_' . $this->code;
    }

    private function package(string $version = '1.0.0', string $mode = ''): UploadedFile
    {
        $dir = var_export($this->tmp, true);
        $code = $this->code;
        $zip = new ZipArchive();
        $zip->open($this->tmp . '/sample.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('Sample/config.json', json_encode([
            'code' => $code, 'name' => 'Install sample', 'description' => 'Tests',
            'version' => $version, 'author' => 'Tests', 'config' => ['mode' => ['default' => 'auto']],
        ]));
        $plugin = <<<'PHP'
            <?php
            namespace Plugin\__NS__;
            use Illuminate\Support\Facades\DB;
            class Plugin extends \App\Services\Plugin\AbstractPlugin {
                public function install(): void {
                    $path = __DIR_PATH__;
                    $rows = DB::table($this->getPluginCode())->update(['mark' => '__VERSION__']);
                    $event = ['__VERSION__', getmypid(), $rows];
                    file_put_contents($path.'/calls', json_encode($event).PHP_EOL, FILE_APPEND);
                    if ('__MODE__' === 'fail' && !is_file($path.'/allow')) {
                        throw new \RuntimeException('Temporary error');
                    }
                }
            }
            PHP;
        $zip->addFromString('Sample/Plugin.php', strtr($plugin, [
            '__NS__' => Str::studly($code), '__DIR_PATH__' => $dir,
            '__VERSION__' => $version, '__MODE__' => $mode,
        ]));
        if ($mode !== 'missing') {
            $zip->addFromString("Sample/database/migrations/$this->create.php",
                "<?php use Illuminate\\Support\\Facades\\Schema;
                use Illuminate\\Support\\Facades\\DB;
                return new class extends \\Illuminate\\Database\\Migrations\\Migration {
                    public function up(): void {
                        Schema::create('$code', fn (\$t) => \$t->string('mark')->nullable());
                        DB::table('$code')->insert(array_fill(0, 21, ['mark' => null]));
                        file_put_contents($dir.'/migration', getmypid().PHP_EOL, FILE_APPEND);
                    }
                    public function down(): void { Schema::dropIfExists('$code'); }
                };" . ($mode === 'modified' ? "\n// modified migration" : ''));
        }
        if ($mode === 'partial') {
            $zip->addFromString("Sample/database/migrations/2026_12_26_000012_extend_$code.php",
                "<?php use Illuminate\\Support\\Facades\\Schema;
                return new class extends \\Illuminate\\Database\\Migrations\\Migration {
                    public function up(): void {
                        if (!is_file($dir.'/allow')) throw new \\RuntimeException('Interrupted migration');
                        Schema::table('$code', fn (\$t) => \$t->string('extra')->nullable());
                    }
                    public function down(): void { Schema::table('$code', fn (\$t) => \$t->dropColumn('extra')); }
                };");
        }
        $zip->close();
        return UploadedFile::fake()->createWithContent('Sample.zip', File::get($this->tmp . '/sample.zip'));
    }

    private function action(string $action, int $status = 200): void
    {
        $this->postJson($this->prefix . $action, ['code' => $this->code])->assertStatus($status);
    }

    private function item(): array
    {
        return collect($this->getJson($this->prefix . 'getPlugins')->assertOk()->json('data'))
            ->firstWhere('code', $this->code);
    }

    private function calls(): array
    {
        return array_map(fn ($line) => json_decode($line, true), file($this->tmp . '/calls'));
    }

    public static function retryPackages(): array
    {
        return [['1.0.0'], ['1.0.1']];
    }

    #[DataProvider('retryPackages')]
    public function test_install_failure_resumes_only_its_own_migrations(string $version): void
    {
        $this->manager->upload($this->package('1.0.0', 'fail'));
        $this->action('install', 400);
        $this->assertFalse(Plugin::where('code', $this->code)->exists());
        $this->assertFalse($this->item()['is_installed']);
        $this->assertSame(21, DB::table($this->code)->whereNull('mark')->count());
        $ledger = fn () => DB::table('migrations')->where('migration', $this->create)->get()->toJson();
        $before = $ledger();
        if ($version === '1.0.0') {
            File::put($this->tmp . '/allow', '1');
        } else {
            $this->manager->upload($this->package($version));
        }
        $this->action('install');
        $this->assertSame($before, $ledger());
        $this->assertSame(['1.0.0', $version], array_column($this->calls(), 0));
        $this->assertCount(1, file($this->tmp . '/migration'));
        $this->assertSame(21, DB::table($this->code)->where('mark', $version)->count());
        $installed = Plugin::where('code', $this->code)->firstOrFail();
        $this->assertFalse($installed->is_enabled);
        $this->assertSame($version, $installed->version);
        $this->assertSame([$this->create], $installed->migration_names);
        $this->assertSame('auto', json_decode($installed->config, true)['mode']);
        $this->assertDatabaseMissing('v2_plugin_installs', ['code' => $this->code]);
        $this->action('install', 400);
        $this->assertCount(2, $this->calls());
        $this->action('uninstall');
        $this->assertFalse(Schema::hasTable($this->code));
    }

    public function test_retry_after_a_later_migration_fails_does_not_run_the_first_one_again(): void
    {
        $this->manager->upload($this->package('1.0.0', 'partial'));
        $this->action('install', 400);
        $this->assertTrue(Schema::hasTable($this->code));
        $this->assertFalse(Schema::hasColumn($this->code, 'extra'));
        $this->assertFileDoesNotExist($this->tmp . '/calls');
        File::put($this->tmp . '/allow', '1');
        $this->action('install');
        $this->assertTrue(Schema::hasColumn($this->code, 'extra'));
        $this->assertCount(1, file($this->tmp . '/migration'));
        $this->assertCount(2, Plugin::where('code', $this->code)->firstOrFail()->migration_names);
        $this->action('uninstall');
        $this->assertFalse(Schema::hasTable($this->code));
    }

    public static function unsafeHistory(): array
    {
        return [['missing'], ['modified'], ['replaced'], ['duplicate']];
    }

    #[DataProvider('unsafeHistory')]
    public function test_retry_rejects_missing_changed_or_ambiguous_history(string $problem): void
    {
        $this->manager->upload($this->package('1.0.0', 'fail'));
        $this->action('install', 400);
        $this->assertFalse($this->item()['can_be_deleted']);
        foreach (['delete', 'enable', 'disable', 'uninstall', 'upgrade'] as $action) {
            $this->action($action, 400);
        }
        $this->postJson($this->prefix . 'config', ['code' => $this->code, 'config' => ['mode' => 'changed']])
            ->assertStatus(400);
        File::put($this->tmp . '/allow', '1');
        if (in_array($problem, ['missing', 'modified'], true)) {
            $this->post($this->prefix . 'upload', ['file' => $this->package('1.0.1', $problem)])
                ->assertStatus(400)->assertJsonMissingPath('data.code');
            $this->assertSame('1.0.0', $this->item()['version']);
            $this->assertSame('1.0.0', json_decode(File::get($this->dir . '/config.json'), true)['version']);
        } else {
            $row = DB::table('migrations')->where('migration', $this->create)->first();
            if ($problem === 'replaced') {
                DB::table('migrations')->where('id', $row->id)->delete();
            }
            DB::table('migrations')->insert(['migration' => $row->migration, 'batch' => $row->batch]);
            $this->action('install', 400);
        }
        $this->assertCount(1, $this->calls());
        $this->assertCount(1, file($this->tmp . '/migration'));
        $this->assertSame(21, DB::table($this->code)->whereNull('mark')->count());
        $this->assertFalse(Plugin::where('code', $this->code)->exists());
        $this->assertDatabaseHas('v2_plugin_installs', ['code' => $this->code]);
    }

    public function test_install_cannot_adopt_an_existing_migration_without_ownership(): void
    {
        $this->manager->upload($this->package());
        DB::table('migrations')->insert(['migration' => $this->create, 'batch' => 3]);
        $this->action('install', 400);
        $this->assertDatabaseMissing('v2_plugin_installs', ['code' => $this->code]);
        $this->assertFalse(Plugin::where('code', $this->code)->exists());
        $this->assertFalse(Schema::hasTable($this->code));
        $this->assertFileDoesNotExist($this->tmp . '/calls');
        $this->assertDatabaseHas('migrations', ['migration' => $this->create, 'batch' => 3]);
    }

    public function test_a_corrected_package_can_add_a_migration_to_the_recorded_set(): void
    {
        $this->manager->upload($this->package('1.0.0', 'fail'));
        $this->action('install', 400);
        File::put($this->tmp . '/allow', '1');
        $this->manager->upload($this->package('1.0.1', 'partial'));
        $this->action('install');
        $this->assertCount(1, file($this->tmp . '/migration'));
        $this->assertSame(['1.0.0', '1.0.1'], array_column($this->calls(), 0));
        $this->assertTrue(Schema::hasColumn($this->code, 'extra'));
        $this->assertCount(2, Plugin::where('code', $this->code)->firstOrFail()->migration_names);
        $this->action('uninstall');
        $this->assertFalse(Schema::hasTable($this->code));
    }

    public function test_replace_after_delete_runs_new_install_and_migrations_in_a_fresh_process(): void
    {
        $this->manager->upload($this->package());
        $this->action('install');
        $this->action('enable');
        $this->action('disable');
        $this->action('uninstall');
        $this->action('delete');
        $this->manager->upload($this->package('1.0.1'));
        $this->action('install');
        $calls = $this->calls();
        $this->assertSame(['1.0.0', '1.0.1'], array_column($calls, 0));
        $this->assertSame(21, DB::table($this->code)->where('mark', '1.0.1')->count());
        $this->assertNotSame(getmypid(), $calls[1][1]);
        $this->assertSame(array_column($calls, 1), array_map('intval', file($this->tmp . '/migration')));
        $this->assertFalse($this->item()['is_enabled']);
    }

    public function test_failed_package_with_no_executed_migrations_can_be_discarded(): void
    {
        // This package attempts to initialize a table without shipping its migration.
        $this->manager->upload($this->package('1.0.0', 'missing'));
        $this->action('install', 400);
        $this->assertTrue($this->item()['can_be_deleted']);
        $this->action('delete');
        $this->assertDirectoryDoesNotExist($this->dir);
        $this->assertDatabaseMissing('v2_plugin_installs', ['code' => $this->code]);
        $this->manager->upload($this->package('1.0.1'));
        $this->action('install');
        $this->assertSame(21, DB::table($this->code)->where('mark', '1.0.1')->count());
    }

    public function test_busy_plugin_does_not_start_another_install_or_replace_its_attempt(): void
    {
        $this->manager->upload($this->package('1.0.0', 'fail'));
        $this->action('install', 400);
        $attempt = fn () => DB::table('v2_plugin_installs')->where('code', $this->code)->first();
        $before = $attempt();
        $this->assertNotNull($before);
        $lock = Cache::lock('plugin:lifecycle:' . Str::studly($this->code), 30);
        $this->assertTrue($lock->get());
        try {
            $this->action('install', 400);
            $this->assertEquals($before, $attempt());
            $this->assertCount(1, $this->calls());
        } finally {
            $lock->release();
        }
    }

    public function test_failed_reload_retries_only_the_switch_and_does_not_publish_the_plugin(): void
    {
        $this->manager->upload($this->package());
        $this->app->instance(Client::class, Mockery::mock(Client::class));
        $inspector = Mockery::mock(ServerProcessInspector::class);
        $inspector->shouldReceive('serverIsRunning')->twice()->andReturn(false, true);
        $inspector->shouldReceive('reloadServer')->once();
        $this->app->instance(ServerProcessInspector::class, $inspector);
        config(['octane.server' => 'swoole']);
        $this->action('install', 400);
        $item = $this->item();
        $this->assertFalse($item['is_installed']);
        $this->assertFalse($item['can_be_deleted']);
        $this->assertFalse($item['is_enabled']);
        foreach (['enable', 'upgrade', 'uninstall', 'delete'] as $action) {
            $this->action($action, 400);
        }
        $this->post($this->prefix . 'upload', ['file' => $this->package('1.0.1')])->assertStatus(400);
        $this->action('install');
        $this->assertTrue($this->item()['is_installed']);
        $this->assertFalse($this->item()['is_enabled']);
        $this->assertCount(1, $this->calls());
        $this->assertDatabaseMissing('v2_plugin_installs', ['code' => $this->code]);
    }
}
