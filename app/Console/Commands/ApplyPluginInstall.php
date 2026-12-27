<?php

namespace App\Console\Commands;

use App\Services\Plugin\PluginManager;
use Illuminate\Console\Command;

final class ApplyPluginInstall extends Command
{
    protected $signature = 'plugin:apply-install {code} {ticket}';
    protected $description = 'Install a prepared plugin in a fresh PHP process';
    protected $hidden = true;

    public function handle(PluginManager $manager): int
    {
        $manager->applyInstall($this->argument('code'), $this->argument('ticket'));

        return self::SUCCESS;
    }
}
