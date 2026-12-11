<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Year-end PL encashment register — one row per (emp, leave code, leave year).
 * Written by LeaveYearEndService during the year-end month's payroll; paid on
 * a separate encashment slip, never added to the salary payslip.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('leave_encashments', function (Blueprint $table) {
            $table->bigIncrements('encashment_id');
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->unsignedBigInteger('emp_id')->index();
            $table->unsignedBigInteger('run_id')->nullable()->index();
            $table->integer('leave_year');
            $table->string('leave_code', 10);
            $table->unsignedSmallInteger('period_year');
            $table->unsignedTinyInteger('period_month');
            $table->decimal('balance_days', 8, 2)->default(0);   // before encashment
            $table->decimal('retain_days', 8, 2)->default(0);
            $table->decimal('encash_days', 8, 2)->default(0);
            $table->decimal('monthly_basic', 15, 2)->default(0);
            $table->decimal('monthly_da', 15, 2)->default(0);
            $table->unsignedSmallInteger('divisor')->default(30);
            $table->decimal('per_day_rate', 15, 4)->default(0);
            $table->decimal('amount', 15, 2)->default(0);
            $table->decimal('tds', 15, 2)->default(0);
            $table->decimal('net_amount', 15, 2)->default(0);
            $table->string('status', 20)->default('Computed');
            $table->timestamps();
            $table->unique(['emp_id', 'leave_code', 'leave_year'], 'leave_encash_emp_code_year_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_encashments');
    }
};
