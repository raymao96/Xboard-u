<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('example_notice_categories', function (Blueprint $table) {
            $table->increments('category_id');
            $table->string('name');
            $table->boolean('enabled');
            $table->float('ratio')->nullable();
            $table->text('rules')->nullable();
            $table->text('notes')->nullable();
            $table->string('scope')->default('all');
            $table->unsignedInteger('created_at');
        });

        foreach (range(1, 21) as $id) {
            DB::table('example_notice_categories')->insert([
                'name' => sprintf('公告分类 %02d', $id),
                'enabled' => $id % 2 === 1,
                'ratio' => 80,
                'rules' => '[]',
                'notes' => 'level: 1',
                'created_at' => 1700000000 + $id - 1,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('example_notice_categories');
    }
};
