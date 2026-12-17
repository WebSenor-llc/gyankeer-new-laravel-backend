<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Leave year moves from FY (Apr–Mar, fy = end year) to calendar Jan–Dec
 * (fy = that year). Existing FY 2027 rows (Apr-2026..Mar-2027, opened from the
 * 31-Mar-2026 closing) become leave year 2026 — leave_ledger only holds
 * Apr-2026 onward, so no consumption moves between windows.
 *
 * Leave types: HR's "PL" is Privilege Leave (leave_balances / leave_ledger /
 * leave_applications all use PL that way), but the master had PL = Paternity
 * and Privilege as "EL". EL becomes PL (20/yr, Jan upfront, encashable,
 * 30 retained); Paternity moves to PAT. All-zero EL balance rows are dropped.
 */
return new class extends Migration {
    public function up(): void
    {
        DB::table('leave_balances')->update(['fy' => DB::raw('fy - 1')]);

        DB::table('leave_types')->where('leave_code', 'PL')
            ->update(['leave_code' => 'PAT', 'updated_at' => now()]);
        DB::table('leave_types')->where('leave_code', 'EL')->update([
            'leave_code'        => 'PL',
            'leave_name'        => 'Privilege Leave',
            'annual_quota'      => 20,
            'accrual_method'    => 'Annual upfront (Jan)',
            'encashable'        => '1',
            'carry_forward_max' => 30,
            'updated_at'        => now(),
        ]);

        $plTypeId = DB::table('leave_types')->where('leave_code', 'PL')->value('leave_type_id');
        if ($plTypeId) {
            DB::table('leave_balances')->where('leave_code', 'PL')->update(['leave_type_id' => $plTypeId]);
        }

        DB::table('leave_balances')->where('leave_code', 'EL')->whereNull('deleted_at')
            ->whereRaw('COALESCE(opening_balance,0)+0 = 0 AND COALESCE(accrued_ytd,0)+0 = 0')
            ->whereRaw('COALESCE(availed_ytd,0)+0 = 0 AND COALESCE(closing_balance,0)+0 = 0')
            ->update(['deleted_at' => now()]);
    }

    public function down(): void
    {
        DB::table('leave_balances')->update(['fy' => DB::raw('fy + 1')]);
        DB::table('leave_types')->where('leave_code', 'PL')->update([
            'leave_code' => 'EL', 'leave_name' => 'Earned Leave', 'annual_quota' => 21,
            'accrual_method' => 'Monthly accrual 1.75/mo', 'carry_forward_max' => 60,
        ]);
        DB::table('leave_types')->where('leave_code', 'PAT')->update(['leave_code' => 'PL']);
    }
};
