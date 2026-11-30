<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Arrears → payroll wiring:
 *   - arrears.pf_wage_flag / esi_wage_flag            → HR choice per arrear
 *   - payslips.arrear_pf_wage / arrear_esi_wage       → snapshot used on the slip
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('arrears', function (Blueprint $table) {
            $table->boolean('pf_wage_flag')->default(true)->after('total_arrear');
            $table->boolean('esi_wage_flag')->default(true)->after('pf_wage_flag');
        });
        Schema::table('payslips', function (Blueprint $table) {
            $table->decimal('arrear_pf_wage', 15, 2)->default(0)->after('arrear');
            $table->decimal('arrear_esi_wage', 15, 2)->default(0)->after('arrear_pf_wage');
        });
    }

    public function down(): void
    {
        Schema::table('arrears', fn (Blueprint $table) => $table->dropColumn(['pf_wage_flag', 'esi_wage_flag']));
        Schema::table('payslips', fn (Blueprint $table) => $table->dropColumn(['arrear_pf_wage', 'arrear_esi_wage']));
    }
};
