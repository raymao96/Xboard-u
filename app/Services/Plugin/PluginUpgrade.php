<?php

namespace App\Services\Plugin;

use App\Models\Plugin;
use App\Support\PackageFiles;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The upload request may have already loaded the old plugin. Only the separate
 * PHP process is allowed to migrate, execute update() and boot the new code.
 */
final class PluginUpgrade
{
    public function __construct(
        private readonly Plugin $plugin,
        private readonly string $path,
        private readonly PluginMigrations $migrations,
    ) {
    }

    public function run(string $version, ?string $source, Closure $disable): void
    {
        $plugin = $this->plugin;
        $pending = $plugin->pending_upgrade;
        $resume = $pending && $pending['to'] === $version;
        if (!$resume && version_compare($version, $pending['to'] ?? $plugin->version, '<=')) {
            throw new RuntimeException('Plugin is already up to date');
        }

        $php = $resume && $pending['booted'] ? null : PluginRuntime::php();
        $hash = PluginRuntime::fingerprint($source ?? $this->path);
        if ($resume && ($pending['hash'] !== $hash || PluginRuntime::fingerprint($this->path) !== $hash)) {
            throw new RuntimeException('待升级文件与原包不一致，请恢复原包或上传更高版本');
        }

        $history = $this->migrations->history($plugin);
        $this->migrations->validatePackage($source ?? $this->path, $history);
        if (!$resume) {
            $pending = $this->switchPackage($version, $source, $hash, $disable);
        }

        if (!$pending['booted']) {
            $pending['ticket'] = (string) Str::uuid();
            $plugin->update(['migration_names' => $history, 'pending_upgrade' => $pending, 'is_enabled' => false]);
            if (!PluginRuntime::execute($php, 'plugin:apply-upgrade', $plugin->code, $pending['ticket'], [
                'from' => $pending['from'], 'to' => $pending['to'], 'backup' => $pending['backup'],
            ])) {
                throw new UpgradeIncompleteException('插件升级未完成，已停用。请核对面板日志和插件数据后重试升级');
            }
            $plugin->refresh();
            if ($plugin->version !== $version || !($plugin->pending_upgrade['booted'] ?? false)) {
                throw new UpgradeIncompleteException('插件升级结果未确认，已保留禁用状态，请核对日志后重试');
            }
        }

        try {
            PluginRuntime::reload($this->path);
        } catch (Throwable $e) {
            report($e);
            throw new UpgradeIncompleteException('升级回调已完成，Octane 重载失败。请检查服务后重试升级', 0, $e);
        }
        Cache::forget("plugin_config_{$plugin->code}");
        $plugin->update(['pending_upgrade' => null, 'is_enabled' => true]);
        $backup = $pending['backup'];
        if ($backup && !File::deleteDirectory($this->backupPath($backup))) {
            Log::warning('Plugin upgrade backup cleanup failed', ['code' => $plugin->code, 'backup' => $backup]);
        }
    }

    private function switchPackage(string $version, ?string $source, string $hash, Closure $disable): array
    {
        $plugin = $this->plugin;
        $backup = $plugin->pending_upgrade['backup'] ?? null;
        try {
            if ($plugin->is_enabled) {
                $disable();
            }
            if ($source) {
                // Keep the first known package across failed attempts, outside plugin discovery.
                $keep = $backup === null && is_dir($this->path);
                if ($keep) {
                    $backup = (string) Str::uuid();
                }
                PackageFiles::replace($source, $this->path, backup: $keep ? $this->backupPath($backup) : null);
            }
        } catch (Throwable $e) {
            // cleanup() runs after deactivation. The UI must re-read the status even if the files never moved.
            report($e);
            throw new UpgradeIncompleteException('插件切换中断，请核对插件状态和面板日志后重试', 0, $e);
        }

        return [
            'from' => $plugin->version, 'to' => $version, 'hash' => $hash,
            'backup' => $backup, 'booted' => false,
        ];
    }

    public function apply(string $ticket, Closure $update, Closure $boot): void
    {
        $plugin = $this->plugin;
        $pending = $plugin->pending_upgrade;
        if (PHP_SAPI !== 'cli' || !$pending || $pending['booted'] || $plugin->is_enabled
            || $pending['ticket'] !== $ticket || !in_array($plugin->version, [$pending['from'], $pending['to']], true)
            || $pending['hash'] !== PluginRuntime::fingerprint($this->path)
            || class_exists('Plugin\\' . Str::studly($plugin->code) . '\\Plugin', false)) {
            throw new RuntimeException('插件升级任务已失效或未在独立进程中运行');
        }

        if ($plugin->version !== $pending['to']) {
            $this->migrations->apply($plugin);
            // Keep transactional data backfills and the version stamp together.
            // Schema changes are deliberately run by the migrator outside this transaction.
            $plugin->getConnection()->transaction(function () use ($plugin, $pending, $update) {
                $update($pending['from'], $pending['to']);
                $plugin->update(['version' => $pending['to']]);
            });
        }
        $boot();
        $pending['booted'] = true;
        $plugin->update(['pending_upgrade' => $pending]);
    }

    private function backupPath(string $id): string
    {
        return PackageFiles::directory(dirname($this->path) . '/.xboard-upgrades', $id);
    }
}
