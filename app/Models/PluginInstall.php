<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Transient state outside the installation transaction. A null ticket means
 * initialization committed and only the runtime switch remains.
 *
 * @property string $code
 * @property string $package_hash
 * @property string|null $ticket
 * @property array<string, array{id: int, sha256: string}> $migrations
 */
final class PluginInstall extends Model
{
    protected $table = 'v2_plugin_installs';
    protected $primaryKey = 'code';
    protected $keyType = 'string';
    public $incrementing = false;
    protected $fillable = ['code'];
    protected $hidden = ['ticket', 'package_hash', 'migrations'];
    protected $casts = ['migrations' => 'array'];
    protected $attributes = ['migrations' => '[]'];

    public function allows(string $action): bool
    {
        return match ($action) {
            'install' => true,
            'upload' => $this->ticket !== null,
            'delete' => $this->canDiscard(),
            default => false,
        };
    }

    public function canDiscard(): bool
    {
        return $this->ticket !== null && !$this->migrations;
    }
}
