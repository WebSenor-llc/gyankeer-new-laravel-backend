<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\LeaveApplication;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use App\Support\LeaveYear;
use Carbon\Carbon;

/**
 * Hreasy by WebSenor — single source of truth for "how much leave is left".
 *
 * leave_balances.closing_balance only moves at payroll-compute time (via
 * leave_ledger, see PayrollEngine::…). Leave applied this month but not yet
 * payrolled is therefore NOT reflected in closing_balance — so a naive check
 * would let the same 5 CL be applied twice.
 *
 *     appliedInFy = SUM(leave_applications.days) for the FY (Pending+Approved)
 *     unledgered  = max(0, appliedInFy - availed_ytd)
 *     available   = closing_balance - unledgered
 *
 * Subtracting only the UNLEDGERED portion avoids double-counting consumption
 * that was backfilled straight into the ledger by RecordLeaveConsumptionBulk
 * (which writes ledger rows without matching leave_applications).
 *
 * No balance row for (emp, code, fy) → available = 0 (nothing was allotted).
 */
class LeaveBalanceService
{
    /** Current leave year (leave_balances.fy) — see App\Support\LeaveYear. */
    public function fy(?Carbon $on = null): int
    {
        return LeaveYear::current($on);
    }

    /** [start, end] Carbon dates of the leave year. */
    public function fyWindow(int $fy): array
    {
        return LeaveYear::window($fy);
    }

    /** Days of $leaveCode still available to this employee right now. */
    public function available(int $empId, ?string $leaveCode, ?int $fy = null): float
    {
        $code = trim((string) $leaveCode);
        if ($code === '') return 0.0;

        $fy  = $fy ?: $this->fy();
        $bal = $this->row($empId, $code, $fy);
        if (!$bal) return 0.0;

        return $this->availableFor($bal, $empId, $code, $fy);
    }

    /**
     * Every active leave type with its balance for this employee — types with
     * no balance row are still returned, with available = 0.
     *
     * @return array<int, array{leave_code:string, opening:float, availed:float, closing:float, available:float}>
     */
    public function availableAll(int $empId, ?int $fy = null): array
    {
        $fy   = $fy ?: $this->fy();
        $rows = LeaveBalance::where('emp_id', $empId)->where('fy', $fy)->get()->keyBy('leave_code');

        // Year not opened yet (December payroll pending): use the opening the
        // year-end will set, so January leave isn't refused as "0 available".
        $prevCodes = LeaveBalance::where('emp_id', $empId)->where('fy', $fy - 1)->pluck('leave_code');
        foreach ($prevCodes->diff($rows->keys()) as $code) {
            if ($p = $this->projected($empId, (string) $code, $fy)) $rows->put($code, $p);
        }

        $codes = LeaveType::where('active_flag', true)
            ->orderBy('leave_code')
            ->pluck('leave_code')
            ->filter()
            ->values();

        // Include any balance row whose code is no longer an active leave type,
        // so the UI never silently hides leave the employee actually holds.
        $codes = $codes->merge($rows->keys())->unique()->values();

        return $codes->map(function ($code) use ($rows, $empId, $fy) {
            $bal = $rows->get($code);

            return [
                'leave_code' => (string) $code,
                'opening'    => (float) ($bal->opening_balance ?? 0),
                'availed'    => (float) ($bal->availed_ytd ?? 0),
                'closing'    => (float) ($bal->closing_balance ?? 0),
                'available'  => $bal ? $this->availableFor($bal, $empId, (string) $code, $fy) : 0.0,
                'projected'  => $bal && !$bal->exists,
            ];
        })->all();
    }

    /** Saved row for (emp, code, leave year), else the projected opening. */
    private function row(int $empId, string $code, int $fy): ?LeaveBalance
    {
        return LeaveBalance::where('emp_id', $empId)->where('fy', $fy)->where('leave_code', $code)->first()
            ?? $this->projected($empId, $code, $fy);
    }

    private function projected(int $empId, string $code, int $fy): ?LeaveBalance
    {
        $emp = Employee::find($empId);

        return $emp ? app(LeaveYearEndService::class)->projectedRow($emp, $code, $fy) : null;
    }

    /** closing_balance minus applications not yet reflected in availed_ytd. */
    private function availableFor(LeaveBalance $bal, int $empId, string $code, int $fy): float
    {
        [$from, $to] = $this->fyWindow($fy);

        $appliedInFy = (float) LeaveApplication::where('emp_id', $empId)
            ->where('leave_code', $code)
            ->where('active_flag', true)
            ->whereIn('approval_status', ['Pending', 'Approved'])
            ->whereBetween('from_date', [$from->toDateString(), $to->toDateString()])
            ->sum('days');

        $unledgered = max(0.0, $appliedInFy - (float) ($bal->availed_ytd ?? 0));

        // Year-end encashment / lapse is undone and recomputed whenever the
        // December payroll is regenerated, so leave dated in that year is
        // checked against the balance before year-end (e.g. 1 CL left on
        // 31-Dec can still be applied after December payroll ran).
        $beforeYearEnd = (float) ($bal->closing_balance ?? 0)
            + (float) ($bal->encashed_ytd ?? 0) + (float) ($bal->lapsed_ytd ?? 0);

        return $beforeYearEnd - $unledgered;
    }
}
