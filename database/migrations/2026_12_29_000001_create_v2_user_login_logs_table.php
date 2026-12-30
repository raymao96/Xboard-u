<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('v2_user_login_logs')) {
            Schema::create('v2_user_login_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('user_id');
                $table->string('ip', 45);
                $table->string('ip_subnet', 64)->nullable();
                $table->string('ip_location', 120)->nullable();
                $table->string('user_agent', 255)->nullable();
                $table->string('device_summary', 64)->nullable();
                $table->string('login_type', 24)->default('password');
                $table->integer('created_at')->index();

                $table->index(['user_id', 'created_at'], 'idx_user_login_logs_user_created');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_user_login_logs');
    }
};
