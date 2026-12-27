<?php

namespace App\Services\Plugin;

use App\Models\Plugin;
use App\Models\PluginInstall;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Laravel's migration repository is shared by the panel and all plugins.
 * Keep ownership separate from the repository's global batch numbers.
 */
final class PluginMigrations extends Migrator
{
    public function __construct(
        private readonly string $code,
        private readonly string $path,
        private readonly array $roots,
    ) {
        parent::__construct(app('migration.repository'), app('db'), app('files'), app('events'));
    }

    private function filesIn(string $path): array
    {
        $dir = $path . '/database/migrations';
        if (is_link($path . '/database') || is_link($dir)) {
            throw new RuntimeException('插件迁移目录不能为符号链接');
        }
        $files = $this->getMigrationFiles([$dir]);
        foreach ($files as $name => $file) {
            if (is_link($file) || !is_file($file)) {
                throw new RuntimeException("无效的插件迁移文件：{$name}");
            }
        }
        return $files;
    }

    private function checkOwnership(array $names): void
    {
        if (!$names) {
            return;
        }
        $check = static function (array $others) use ($names) {
            if ($duplicates = array_uintersect($names, $others, 'strcasecmp')) {
                throw new RuntimeException('迁移名与面板或其他插件重复：' . reset($duplicates));
            }
        };
        // The migration ledger has no uniqueness constraint, and some MySQL
        // collations delete case variants together when removing a migration.
        $wanted = [];
        foreach ($names as $name) {
            $key = strtolower($name);
            if (isset($wanted[$key])) {
                throw new RuntimeException("插件迁移名重复或只有大小写不同：{$name}");
            }
            $wanted[$key] = $name;
        }
        $seen = [];
        foreach ($this->getRepository()->getRan() as $name) {
            $key = strtolower($name);
            if (isset($wanted[$key]) && ($wanted[$key] !== $name || isset($seen[$key]))) {
                throw new RuntimeException("迁移记录重名：{$name}");
            }
            $seen[$key] = true;
        }
        $check(array_keys($this->getMigrationFiles([database_path('migrations')])));
        foreach ($this->roots as $root) {
            foreach (is_dir($root) ? File::directories($root) : [] as $other) {
                if (realpath($other) !== realpath($this->path)) {
                    $check(array_keys($this->getMigrationFiles([$other . '/database/migrations'])));
                }
            }
        }
        foreach (Plugin::where('code', '!=', $this->code)->whereNotNull('migration_names')->get(['migration_names']) as $other) {
            $check($other->migration_names);
        }
        foreach (PluginInstall::where('code', '!=', $this->code)->get(['migrations']) as $pending) {
            $check(array_keys($pending->migrations));
        }
    }

    /** Capture the old package's executed files before replacing it, including legacy installations. */
    public function history(Plugin $plugin): array
    {
        if ($plugin->migration_names !== null) {
            return $plugin->migration_names;
        }
        if (!is_dir($this->path)) {
            throw new RuntimeException('插件目录缺失，无法核对历史迁移');
        }
        $names = array_values(array_intersect($this->getRepository()->getRan(), array_keys($this->filesIn($this->path))));
        $this->checkOwnership($names);
        return $names;
    }

    /** Check the incoming package before stopping an installed plugin. */
    public function validatePackage(string $path, array $history): array
    {
        $files = $this->filesIn($path);
        $names = array_keys($files);
        $this->checkOwnership($names);
        if ($missing = array_diff($history, $names)) {
            throw new RuntimeException('插件缺少历史迁移文件：' . reset($missing));
        }
        $existing = array_intersect($names, $this->getRepository()->getRan());
        if ($unknown = array_diff($existing, $history)) {
            throw new RuntimeException('迁移已存在，无法确认归属：' . reset($unknown));
        }
        return $files;
    }

    public function validateInstallation(string $path, PluginInstall $attempt): array
    {
        $receipts = $attempt->migrations;
        $files = $this->validatePackage($path, array_keys($receipts));
        if ($receipts) {
            $ids = DB::table(config('database.migrations'))->whereIn('migration', array_keys($receipts))
                ->pluck('id', 'migration');
            foreach ($receipts as $name => $receipt) {
                if ((int) $ids->get($name) !== $receipt['id']
                    || hash_file('sha256', $files[$name]) !== $receipt['sha256']) {
                    throw new RuntimeException("安装中断后迁移文件或登记发生变化：{$name}");
                }
            }
        }

        return $files;
    }

    public function install(PluginInstall $attempt): array
    {
        $files = $this->validateInstallation($this->path, $attempt);
        if ($files) {
            // This migrator is scoped to one plugin. Never change Laravel's global repository.
            $this->repository = new InstallMigrationRepository($attempt, $files);
            $this->run(array_values($files));
        }

        return array_keys($attempt->migrations);
    }

    public function apply(Plugin $plugin): array
    {
        if (!$this->repositoryExists()) {
            $this->getRepository()->createRepository();
        }
        $history = $this->history($plugin);
        $files = $this->validatePackage($this->path, $history);
        if (!$files) {
            return [];
        }
        try {
            $this->run(array_values($files));
        } finally {
            // DDL may commit before a later migration throws. Keep successful steps for a retry.
            $executed = array_values(array_intersect($this->getRepository()->getRan(), array_keys($files)));
            if ($plugin->migration_names !== $executed) {
                $plugin->update(['migration_names' => $executed]);
            }
        }
        return $executed;
    }

    public function revert(Plugin $plugin): void
    {
        $history = $this->history($plugin);
        $ran = $this->getRepository()->getRan();
        $files = $this->filesIn($this->path);
        $names = array_values(array_intersect($ran, $history));
        $untracked = array_diff(array_intersect($ran, array_keys($files)), $history);
        if ($untracked) {
            throw new RuntimeException('迁移归属不明，无法卸载：' . reset($untracked));
        }
        if (!$names) {
            return;
        }
        $this->checkOwnership($names);
        if ($missing = array_diff($names, array_keys($files))) {
            throw new RuntimeException('插件缺少历史迁移文件：' . reset($missing));
        }
        $target = array_intersect_key($files, array_flip($names));
        // Preflight the entire set. Laravel otherwise forgets migrations without a down() method.
        $this->requireFiles($target);
        foreach ($target as $name => $file) {
            $migration = $this->resolvePath($file);
            if (!method_exists($migration, 'down') || !(new \ReflectionMethod($migration, 'down'))->isPublic()) {
                throw new RuntimeException("插件迁移缺少 down()：{$name}");
            }
        }
        // reset() walks all batches in reverse, restricted to these exact files.
        $rolled = $this->reset(array_values($target));
        $actual = array_map($this->getMigrationName(...), $rolled);
        if ($actual !== array_reverse($names) || array_intersect($names, $this->getRepository()->getRan())) {
            throw new RuntimeException('插件迁移未完整回滚，请核对数据库后重试');
        }
    }
}
