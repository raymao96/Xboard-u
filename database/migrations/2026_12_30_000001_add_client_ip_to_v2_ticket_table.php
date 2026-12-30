<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('v2_ticket')) {
            return;
        }

        Schema::table('v2_ticket', function (Blueprint $table) {
            if (!Schema::hasColumn('v2_ticket', 'client_ip')) {
                $table->string('client_ip', 45)->nullable();
            }
            if (!Schema::hasColumn('v2_ticket', 'client_ip_subnet')) {
                $table->string('client_ip_subnet', 64)->nullable();
            }
            if (!Schema::hasColumn('v2_ticket', 'client_ip_location')) {
                $table->string('client_ip_location', 120)->nullable();
            }
            if (!Schema::hasColumn('v2_ticket', 'client_device_summary')) {
                $table->string('client_device_summary', 64)->nullable();
            }
            if (!Schema::hasColumn('v2_ticket', 'client_ip_recorded_at')) {
                $table->integer('client_ip_recorded_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('v2_ticket')) {
            return;
        }

        $columns = array_values(array_filter([
            'client_ip',
            'client_ip_subnet',
            'client_ip_location',
            'client_device_summary',
            'client_ip_recorded_at',
        ], static fn (string $column): bool => Schema::hasColumn('v2_ticket', $column)));

        if ($columns !== []) {
            Schema::table('v2_ticket', function (Blueprint $table) use ($columns) {
                $table->dropColumn($columns);
            });
        }
    }
};
