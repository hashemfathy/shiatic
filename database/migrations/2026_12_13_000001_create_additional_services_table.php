<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('additional_services', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('pricing_type')->default('per_unit'); // per_unit | fixed
            $table->decimal('unit_price', 10, 2)->default(0);
            $table->string('unit_label')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();
        });

        $now = now();
        DB::table('additional_services')->insert([
            [
                'name' => 'إبر جافة',
                'pricing_type' => 'per_unit',
                'unit_price' => 50.00,
                'unit_label' => 'عدد الإبر',
                'is_active' => true,
                'sort_order' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'name' => 'إبر تنشيطية',
                'pricing_type' => 'per_unit',
                'unit_price' => 100.00,
                'unit_label' => 'عدد الإبر',
                'is_active' => true,
                'sort_order' => 2,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'name' => 'تأهيل',
                'pricing_type' => 'per_unit',
                'unit_price' => 10.00,
                'unit_label' => 'المدة (بالدقائق)',
                'is_active' => true,
                'sort_order' => 3,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'name' => 'فحص',
                'pricing_type' => 'per_unit',
                'unit_price' => 10.00,
                'unit_label' => 'المدة (بالدقائق)',
                'is_active' => true,
                'sort_order' => 4,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'name' => 'حجامة تشريطية',
                'pricing_type' => 'per_unit',
                'unit_price' => 45.00,
                'unit_label' => 'عدد الكاسات',
                'is_active' => true,
                'sort_order' => 5,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'name' => 'حجامة سليكونية',
                'pricing_type' => 'per_unit',
                'unit_price' => 25.00,
                'unit_label' => 'عدد الكاسات',
                'is_active' => true,
                'sort_order' => 6,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('additional_services');
    }
};

