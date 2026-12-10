<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            if (!Schema::hasColumn('visits', 'status')) {
                $table->string('status')->default('pending')->after('type');
            }
            if (!Schema::hasColumn('visits', 'completed_at')) {
                $table->timestamp('completed_at')->nullable()->after('status');
            }
        });
    }

    public function down(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $cols = [];
            if (Schema::hasColumn('visits', 'status')) {
                $cols[] = 'status';
            }
            if (Schema::hasColumn('visits', 'completed_at')) {
                $cols[] = 'completed_at';
            }
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};

