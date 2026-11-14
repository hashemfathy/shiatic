<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('sessions', function (Blueprint $table) {
            $table->decimal('price', 10, 2)->nullable()->default(0)->change();
        });

        Schema::table('visits', function (Blueprint $table) {
            $table->decimal('price', 10, 2)->nullable()->change();
            $table->decimal('due_to', 10, 2)->nullable()->default(0)->change();
            $table->decimal('due_from', 10, 2)->nullable()->default(0)->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('sessions', function (Blueprint $table) {
            $table->integer('price')->nullable()->default(0)->change();
        });

        Schema::table('visits', function (Blueprint $table) {
            $table->integer('price')->nullable()->change();
            $table->integer('due_to')->nullable()->default(0)->change();
            $table->integer('due_from')->nullable()->default(0)->change();
        });
    }
};

