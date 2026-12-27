<?php

namespace App\Services\Plugin;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Laravel\Octane\Contracts\Client;
use Laravel\Octane\FrankenPhp\ServerProcessInspector as FrankenPhpInspector;
use Laravel\Octane\RoadRunner\ServerProcessInspector as RoadRunnerInspector;
use Laravel\Octane\Swoole\ServerProcessInspector as SwooleInspector;
use RuntimeException;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;
use Throwable;

/** Swapping files cannot replace PHP classes in a running worker. */
final class PluginRuntime
{
    public static function php(): string
    {
        $php = (new PhpExecutableFinder())->find(false);
        if (!$php || !function_exists('proc_open')) {
            throw new RuntimeException('安装或升级插件需要可执行的 PHP CLI 和 proc_open');
        }

        return $php;
    }

    public static function execute(
        string $php,
        string $command,
        string $code,
        string $ticket,
        array $context = [],
    ): bool {
        $process = new Process([
            $php, '-d', 'opcache.enable_cli=0', base_path('artisan'), $command,
            $code, $ticket, '--no-interaction', '--no-ansi',
        ], base_path(), ['LARAVEL_OCTANE' => false]);
        $process->setTimeout(45);
        try {
            $process->disableOutput()->run();
            if ($process->isSuccessful()) {
                return true;
            }
        } catch (Throwable $e) {
            report($e);
        }
        Log::error('Plugin worker failed', ['code' => $code, 'command' => $command, 'exit' => $process->getExitCode()] + $context);

        return false;
    }

    public static function fingerprint(string $directory): string
    {
        if (!is_file($directory . '/Plugin.php')) {
            throw new RuntimeException('插件包缺少 Plugin.php');
        }
        try {
            if (!token_get_all(File::get($directory . '/Plugin.php'), TOKEN_PARSE)) {
                throw new RuntimeException('插件包 Plugin.php 为空');
            }
        } catch (\ParseError $e) {
            throw new RuntimeException('插件包 Plugin.php 语法错误', 0, $e);
        }
        $hashes = [];
        foreach (File::allFiles($directory, true) as $file) {
            if ($file->isLink()) {
                throw new RuntimeException('插件目录包含符号链接');
            }
            $hashes[$file->getRelativePathname()] = hash_file('sha256', $file->getPathname());
        }
        ksort($hashes);
        return hash('sha256', json_encode($hashes, JSON_THROW_ON_ERROR));
    }

    public static function reload(string $path): void
    {
        if (function_exists('opcache_invalidate') && ini_get('opcache.enable')) {
            foreach (File::allFiles($path) as $file) {
                if ($file->getExtension() === 'php') {
                    opcache_invalidate($file->getPathname(), true);
                }
            }
        }
        if (!app()->bound(Client::class)) {
            return;
        }
        // Octane registers its commands only in the console. Use the process
        // inspector behind octane:reload directly from the HTTP worker.
        $server = match (config('octane.server')) {
            'swoole' => app(SwooleInspector::class),
            'roadrunner' => app(RoadRunnerInspector::class),
            'frankenphp' => app(FrankenPhpInspector::class),
            default => throw new RuntimeException('Unsupported Octane server'),
        };
        if (!$server->serverIsRunning()) {
            throw new RuntimeException('Octane server is not running');
        }
        $server->reloadServer();
    }
}
