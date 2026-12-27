<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        // Failed initialization must remain resumable without publishing a plugin.
        Schema::create('v2_plugin_installs', function (Blueprint $table) {
            $table->string('code')->primary();
            $table->char('package_hash', 64);
            $table->uuid('ticket')->nullable();
            $table->json('migrations');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_plugin_installs');
    }
};
