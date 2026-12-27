<?php

namespace App\Console\Commands;

use App\Services\Plugin\PluginManager;
use Illuminate\Console\Command;

final class ApplyPluginUpgrade extends Command
{
    protected $signature = 'plugin:apply-upgrade {code} {ticket}';
    protected $description = 'Apply a prepared plugin upgrade in a fresh PHP process';
    protected $hidden = true;

    public function handle(PluginManager $manager): int
    {
        $manager->applyUpgrade($this->argument('code'), $this->argument('ticket'));

        return self::SUCCESS;
    }
}
