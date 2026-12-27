<?php

namespace App\Services\Plugin;

use App\Models\PluginInstall;
use Illuminate\Database\Migrations\DatabaseMigrationRepository;
use RuntimeException;

/** Used only while installing. Record each successful up() alongside Laravel's log row. */
final class InstallMigrationRepository extends DatabaseMigrationRepository
{
    public function __construct(
        private readonly PluginInstall $attempt,
        private readonly array $files,
    ) {
        parent::__construct(app('db'), config('database.migrations'));
    }

    public function log($file, $batch): void
    {
        $hash = hash_file('sha256', $this->files[$file]);
        if ($hash === false) {
            throw new RuntimeException("无法核对插件迁移：{$file}");
        }
        // Do not wrap DDL in this transaction. MySQL may commit it implicitly.
        $this->getConnection()->transaction(function () use ($file, $batch, $hash) {
            $id = $this->table()->insertGetId(['migration' => $file, 'batch' => $batch]);
            $this->attempt->migrations = [
                ...$this->attempt->migrations,
                $file => ['id' => (int) $id, 'sha256' => $hash],
            ];
            $this->attempt->saveOrFail();
        });
    }
}
