<?php

namespace Tests\Feature;

use App\Models\Plugin;
use App\Models\PluginInstall;
use App\Services\Plugin\PluginManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class PluginMigrationTest extends TestCase
{
    use RefreshDatabase;

    private PluginManager $manager;
    private string $root;
    private string $code;
    private string $dir;
    private string $create;
    private string $add;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir() . '/xbu-migrations-' . bin2hex(random_bytes(8));
        $this->manager = new class($this->root) extends PluginManager {
            public function __construct(string $root)
            {
                $this->pluginPath = $root . '/plugins';
                $this->corePluginPath = $root . '/core';
            }

            // These rollback cases use custom roots and an uncommitted test transaction.
            // PluginInstallTest exercises the real CLI handoff with committed rows.
            protected function runInstaller(PluginInstall $attempt, array $config): void
            {
                $this->commitInstall($attempt, $config);
            }
        };
        $this->code = 'fixture_' . bin2hex(random_bytes(6));
        $path = $this->manager->getUserPluginPath($this->code);
        $this->dir = $path . '/database/migrations';
        File::ensureDirectoryExists($this->dir);
        File::put($path . '/config.json', json_encode([
            'code' => $this->code, 'name' => 'Test', 'version' => '1.0.0',
            'description' => 'Test', 'author' => 'Test',
        ]));
        $ns = $this->manager->getPluginNamespace($this->code);
        File::put($path . '/Plugin.php', "<?php namespace $ns; class Plugin extends \\App\\Services\\Plugin\\AbstractPlugin {}");
        $this->create = '2026_12_26_000001_create_' . $this->code;
        $this->add = '2026_12_26_000002_extend_' . $this->code;
        $this->migration($this->create,
            "Schema::create('$this->code', fn (\$t) => \$t->id());",
            "Schema::dropIfExists('$this->code');");
        $this->migration($this->add,
            "Schema::table('$this->code', fn (\$t) => \$t->string('mark')->nullable());",
            "Schema::table('$this->code', fn (\$t) => \$t->dropColumn('mark'));");
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    private function migration(string $name, string $up, ?string $down): void
    {
        $reverse = $down === null ? '' : "public function down(): void { $down }";
        File::put("$this->dir/$name.php", "<?php
            use Illuminate\\Support\\Facades\\Schema;
            return new class extends \\Illuminate\\Database\\Migrations\\Migration {
                public function up(): void { $up }
                $reverse
            };");
    }

    public static function batches(): array
    {
        return [
            'last batch belongs to plugin' => [false, false],
            'later unrelated batch' => [true, false],
            'pre-existing installation' => [true, true],
        ];
    }

    #[DataProvider('batches')]
    public function test_uninstall_reverses_only_this_plugins_migrations_across_batches(bool $later, bool $legacy): void
    {
        $this->manager->install($this->code);
        $repo = DB::table('migrations');
        $batch = $repo->max('batch');
        (clone $repo)->where('migration', $this->add)->update(['batch' => $batch + 1]);
        if ($legacy) {
            Plugin::where('code', $this->code)->update(['migration_names' => null]);
        }
        DB::table($this->code)->insert(['mark' => 'modified']);
        $repo->insert(['migration' => 'other_fixture', 'batch' => $batch + ($later ? 2 : 1)]);
        $others = fn () => DB::table('migrations')->whereNotIn('migration', [$this->create, $this->add])
            ->orderBy('id')->get()->toJson();
        $before = $others();
        $this->manager->uninstall($this->code);
        $this->assertFalse(Schema::hasTable($this->code));
        $this->assertFalse(Plugin::where('code', $this->code)->exists());
        $this->assertEquals(0, $repo->whereIn('migration', [$this->create, $this->add])->count());
        $this->assertSame($before, $others());
        $this->manager->install($this->code);
        $this->assertEquals(0, DB::table($this->code)->count());
        $this->assertTrue(Schema::hasColumn($this->code, 'mark'));
    }

    public static function unsafeFiles(): array
    {
        return [['missing'], ['collision'], ['irreversible'], ['duplicate-row'], ['untracked']];
    }

    #[DataProvider('unsafeFiles')]
    public function test_incomplete_or_ambiguous_sources_abort_before_any_down(string $problem): void
    {
        if ($problem === 'irreversible') {
            $this->migration($this->create, "Schema::create('$this->code', fn (\$t) => \$t->id());", null);
        }
        $this->manager->install($this->code);
        $file = "$this->dir/$this->create.php";
        if ($problem === 'duplicate-row') {
            DB::table('migrations')->insert(['migration' => $this->create, 'batch' => 1]);
        } elseif ($problem === 'untracked') {
            Plugin::where('code', $this->code)->update(['migration_names' => json_encode([$this->add])]);
        } elseif ($problem === 'missing') {
            File::delete($file);
        } elseif ($problem === 'collision') {
            $other = $this->root . '/plugins/Other/database/migrations';
            File::ensureDirectoryExists($other);
            File::copy($file, "$other/$this->create.php");
        }
        try {
            $this->manager->uninstall($this->code);
            $this->fail('Unsafe rollback was allowed');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($this->create, $e->getMessage());
        }
        $this->assertTrue(Schema::hasColumn($this->code, 'mark'));
        $this->assertTrue(Plugin::where('code', $this->code)->where('is_enabled', false)->exists());
        $this->assertSame($problem === 'duplicate-row' ? 3 : 2,
            DB::table('migrations')->whereIn('migration', [$this->create, $this->add])->count());
    }

    public function test_interrupted_uninstall_keeps_registration_and_resumes_only_remaining_steps(): void
    {
        $marker = var_export($this->root . '/allow', true);
        $this->migration($this->create,
            "Schema::create('$this->code', fn (\$t) => \$t->id());",
            "if (!is_file($marker)) throw new \\RuntimeException('interrupted'); Schema::dropIfExists('$this->code');");
        $this->manager->install($this->code);
        try {
            $this->manager->uninstall($this->code);
            $this->fail('Expected an interrupted down()');
        } catch (RuntimeException $e) {
            $this->assertSame('interrupted', $e->getMessage());
        }
        $this->assertTrue(Plugin::where('code', $this->code)->exists());
        $this->assertFalse(Schema::hasColumn($this->code, 'mark'));
        File::put($this->root . '/allow', '1');
        $this->manager->uninstall($this->code);
        $this->assertFalse(Schema::hasTable($this->code));
    }
}
