<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Add financial fields to employees (specialists)
        Schema::table('employees', function (Blueprint $table) {
            if (!Schema::hasColumn('employees', 'category')) {
                $table->string('category')->nullable()->after('phone');
            }
            if (!Schema::hasColumn('employees', 'specialist_percentage')) {
                $table->decimal('specialist_percentage', 5, 2)->default(0)->after('category');
            }
            if (!Schema::hasColumn('employees', 'supervisor_percentage')) {
                $table->decimal('supervisor_percentage', 5, 2)->default(0)->after('specialist_percentage');
            }
            if (!Schema::hasColumn('employees', 'wallet_number')) {
                $table->string('wallet_number')->nullable()->after('supervisor_percentage');
            }
        });

        // 2. Add payment breakdown to visits (Kashier vs Cash)
        Schema::table('visits', function (Blueprint $table) {
            if (!Schema::hasColumn('visits', 'kashier_paid')) {
                $table->decimal('kashier_paid', 10, 2)->default(0)->after('paid');
            }
            if (!Schema::hasColumn('visits', 'cash_paid')) {
                $table->decimal('cash_paid', 10, 2)->default(0)->after('kashier_paid');
            }
        });

        // 3. Add classification & automation fields to expenses
        Schema::table('expenses', function (Blueprint $table) {
            if (!Schema::hasColumn('expenses', 'category')) {
                $table->string('category')->default('نثريات')->after('description');
            }
            if (!Schema::hasColumn('expenses', 'payment_method')) {
                $table->string('payment_method')->default('cash')->after('value');
            }
            if (!Schema::hasColumn('expenses', 'is_automated')) {
                $table->boolean('is_automated')->default(false)->after('payment_method');
            }
            if (!Schema::hasColumn('expenses', 'employee_id')) {
                $table->foreignId('employee_id')->nullable()->after('is_automated')->constrained('employees')->nullOnDelete();
            }
            if (!Schema::hasColumn('expenses', 'expense_date')) {
                $table->date('expense_date')->nullable()->after('employee_id');
            }
            if (!Schema::hasColumn('expenses', 'status')) {
                $table->string('status')->default('paid')->after('expense_date');
            }
        });

        // 4. Add ledger fields to transactions
        Schema::table('transactions', function (Blueprint $table) {
            if (!Schema::hasColumn('transactions', 'type')) {
                $table->string('type')->default('salary_payout')->after('description');
            }
            if (!Schema::hasColumn('transactions', 'direction')) {
                $table->string('direction')->default('out')->after('type'); // 'in' or 'out'
            }
            if (!Schema::hasColumn('transactions', 'payment_method')) {
                $table->string('payment_method')->default('kashier')->after('value');
            }
            if (!Schema::hasColumn('transactions', 'status')) {
                $table->string('status')->default('pending')->after('payment_method'); // 'pending', 'paid'
            }
            if (!Schema::hasColumn('transactions', 'wallet_number')) {
                $table->string('wallet_number')->nullable()->after('status');
            }
            if (!Schema::hasColumn('transactions', 'reference_number')) {
                $table->string('reference_number')->nullable()->after('wallet_number');
            }
            if (!Schema::hasColumn('transactions', 'transaction_date')) {
                $table->date('transaction_date')->nullable()->after('reference_number');
            }
            if (!Schema::hasColumn('transactions', 'visit_id')) {
                $table->foreignId('visit_id')->nullable()->after('employee_id')->constrained('visits')->nullOnDelete();
            }
            if (!Schema::hasColumn('transactions', 'expense_id')) {
                $table->foreignId('expense_id')->nullable()->after('visit_id')->constrained('expenses')->nullOnDelete();
            }
            if (!Schema::hasColumn('transactions', 'paid_at')) {
                $table->timestamp('paid_at')->nullable()->after('expense_id');
            }
            if (!Schema::hasColumn('transactions', 'meta')) {
                $table->json('meta')->nullable()->after('paid_at');
            }
            $table->foreignId('employee_id')->nullable()->change();
            $table->decimal('value', 10, 2)->default(0)->change();
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn(['category', 'specialist_percentage', 'supervisor_percentage', 'wallet_number']);
        });

        Schema::table('visits', function (Blueprint $table) {
            $table->dropColumn(['kashier_paid', 'cash_paid']);
        });

        Schema::table('expenses', function (Blueprint $table) {
            $table->dropForeign(['employee_id']);
            $table->dropColumn(['category', 'payment_method', 'is_automated', 'employee_id', 'expense_date', 'status']);
        });

        Schema::table('transactions', function (Blueprint $table) {
            $table->dropForeign(['visit_id']);
            $table->dropForeign(['expense_id']);
            $table->dropColumn(['type', 'direction', 'payment_method', 'status', 'wallet_number', 'reference_number', 'transaction_date', 'visit_id', 'expense_id', 'paid_at', 'meta']);
        });
    }
};

