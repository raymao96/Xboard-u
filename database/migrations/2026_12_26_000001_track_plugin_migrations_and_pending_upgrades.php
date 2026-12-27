<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_plugins', function (Blueprint $table) {
            // Null history identifies an installation made before tracking was introduced.
            $table->json('migration_names')->nullable();
            $table->json('pending_upgrade')->nullable();
        });

        // Capture the deployed filenames without loading any plugin PHP. Some
        // deployments run panel migrations before mounting the plugins volume.
        $migrator = app('migrator');
        $ran = $migrator->getRepository()->getRan();
        foreach (DB::table('v2_plugins')->get(['id', 'code']) as $plugin) {
            if (!preg_match('/^[a-z0-9_]+$/D', $plugin->code)) {
                continue;
            }
            foreach (['plugins-core', 'plugins'] as $root) {
                $path = base_path($root . '/' . Str::studly($plugin->code));
                if (!is_dir($path)) {
                    continue;
                }
                $files = $migrator->getMigrationFiles([$path . '/database/migrations']);
                $names = array_values(array_intersect($ran, array_keys($files)));
                DB::table('v2_plugins')->where('id', $plugin->id)
                    ->update(['migration_names' => json_encode($names, JSON_THROW_ON_ERROR)]);
                break;
            }
        }
    }

    public function down(): void
    {
        Schema::table('v2_plugins', function (Blueprint $table) {
            $table->dropColumn(['pending_upgrade', 'migration_names']);
        });
    }
};
