<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveEncashment;
use App\Models\LeaveType;
use App\Models\SalaryRun;
use App\Models\SalaryStructure;
use App\Support\LeaveYear;
use Carbon\Carbon;

/**
 * Hreasy by WebSenor — leave year-end (config hreasy.leave).
 *
 * Runs per employee inside the year-end month's payroll (Dec by default),
 * after that month's leave consumption is ledgered:
 *
 *   PL   : balance = opening + accrued − availed
 *          encash  = max(0, balance − retain_days)          e.g. 50 → 20 paid, 30 kept
 *          amount  = (monthly Basic + DA) ÷ divisor × encash
 *          next year opening = balance − encash + annual_credit (30 + 20 = 50)
 *   CL/SL: whatever is left lapses (not paid); next year opens at annual_quota.
 *
 * Only for config('hreasy.leave.employee_types'); employees relieved on or
 * before the year end are skipped (exit settlement is manual).
 *
 * Idempotent: every value is recomputed from opening + accrued − availed, so
 * re-running / recomputing December overwrites instead of stacking.
 */
class LeaveYearEndService
{
    public function isYearEndRun(SalaryRun $run): bool
    {
        return (int) $run->period_month === LeaveYear::endMonth();
    }

    public function appliesTo(Employee $e, SalaryRun $run): bool
    {
        $types = (array) config('hreasy.leave.employee_types', []);
        if (!in_array((string) $e->employee_type, $types, true)) {
            return false;
        }
        $yearEnd = Carbon::create((int) $run->period_year, (int) $run->period_month, 1)->endOfMonth();
        if ($e->date_of_relieving && Carbon::parse($e->date_of_relieving)->lte($yearEnd)) {
            return false;
        }

        return true;
    }

    public function processEmployee(Employee $e, SalaryRun $run): ?LeaveEncashment
    {
        if (!$this->isYearEndRun($run)) {
            return null;
        }

        $leaveYear = LeaveYear::forPeriod((int) $run->period_year, (int) $run->period_month);

        if (!$this->appliesTo($e, $run)) {
            // Clear a register row left from an earlier compute (type changed etc.)
            LeaveEncashment::where('emp_id', $e->emp_id)->where('leave_year', $leaveYear)->delete();
            return null;
        }

        foreach ((array) config('hreasy.leave.lapse_codes', []) as $code) {
            $this->lapse($e, (string) $code, $leaveYear);
        }

        return $this->encash($e, $run, $leaveYear);
    }

    protected function encash(Employee $e, SalaryRun $run, int $leaveYear): ?LeaveEncashment
    {
        $cfg     = (array) config('hreasy.leave.encash');
        $code    = (string) ($cfg['code'] ?? 'PL');
        $retain  = (float) ($cfg['retain_days'] ?? 30);
        $credit  = (float) ($cfg['annual_credit'] ?? 20);
        $divisor = max(1, (int) ($cfg['divisor'] ?? 30));

        $bal = $this->balance($e, $code, $leaveYear);
        if (!$bal) {
            return null;
        }

        $before = $this->preYearEnd($bal);
        $days   = round(max(0.0, $before - $retain), 2);

        $this->closeRow($bal, encashed: $days, lapsed: 0.0);
        $this->openNextYear($e, $code, $leaveYear + 1, round($before - $days + $credit, 2));

        if ($days <= 0) {
            LeaveEncashment::where('emp_id', $e->emp_id)->where('leave_code', $code)
                ->where('leave_year', $leaveYear)->delete();
            return null;
        }

        [$basic, $da] = $this->monthlyBasicDa($e, $run);
        $amount = round(($basic + $da) * $days / $divisor, 2);

        // TDS is entered by HR on the statement; keep it across recomputes.
        $tds = (float) (LeaveEncashment::where('emp_id', $e->emp_id)->where('leave_code', $code)
            ->where('leave_year', $leaveYear)->value('tds') ?? 0);
        $tds = min($tds, $amount);

        return LeaveEncashment::updateOrCreate(
            ['emp_id' => $e->emp_id, 'leave_code' => $code, 'leave_year' => $leaveYear],
            [
                'company_id'    => $e->company_id,
                'run_id'        => $run->run_id,
                'period_year'   => $run->period_year,
                'period_month'  => $run->period_month,
                'balance_days'  => $before,
                'retain_days'   => $retain,
                'encash_days'   => $days,
                'monthly_basic' => $basic,
                'monthly_da'    => $da,
                'divisor'       => $divisor,
                'per_day_rate'  => round(($basic + $da) / $divisor, 4),
                'amount'        => $amount,
                'tds'           => $tds,
                'net_amount'    => round($amount - $tds, 2),
            ]
        );
    }

    protected function lapse(Employee $e, string $code, int $leaveYear): void
    {
        $bal = $this->balance($e, $code, $leaveYear);
        if (!$bal) {
            return;
        }

        $before = $this->preYearEnd($bal);
        $this->closeRow($bal, encashed: 0.0, lapsed: round(max(0.0, $before), 2));

        $quota = (float) (LeaveType::where('leave_code', $code)->where('active_flag', true)->value('annual_quota') ?? 0);
        $this->openNextYear($e, $code, $leaveYear + 1, $quota);
    }

    protected function balance(Employee $e, string $code, int $leaveYear): ?LeaveBalance
    {
        return LeaveBalance::where('emp_id', $e->emp_id)
            ->where('leave_code', $code)
            ->where('fy', $leaveYear)
            ->first();
    }

    protected function preYearEnd(LeaveBalance $bal): float
    {
        return round((float) $bal->opening_balance + (float) $bal->accrued_ytd - (float) $bal->availed_ytd, 2);
    }

    protected function closeRow(LeaveBalance $bal, float $encashed, float $lapsed): void
    {
        $bal->update([
            'encashed_ytd'    => (string) $encashed,
            'lapsed_ytd'      => (string) $lapsed,
            'closing_balance' => (string) round($this->preYearEnd($bal) - $encashed - $lapsed, 2),
        ]);
    }

    /** Create/refresh next leave year's row; keeps any consumption already on it. */
    protected function openNextYear(Employee $e, string $code, int $nextYear, float $opening): void
    {
        $row = LeaveBalance::withTrashed()->firstOrNew([
            'emp_id' => $e->emp_id, 'leave_code' => $code, 'fy' => $nextYear,
        ]);

        $row->fill([
            'company_id'      => $e->company_id,
            'employee_name'   => $e->full_name,
            'leave_type_id'   => LeaveType::where('leave_code', $code)->value('leave_type_id'),
            'opening_balance' => (string) $opening,
            'accrued_ytd'     => $row->accrued_ytd ?? '0',
            'availed_ytd'     => $row->availed_ytd ?? '0',
            'encashed_ytd'    => $row->encashed_ytd ?? '0',
            'lapsed_ytd'      => $row->lapsed_ytd ?? '0',
            'active_flag'     => true,
            'deleted_at'      => null,
        ]);
        $row->closing_balance = (string) round(
            $opening + (float) $row->accrued_ytd - (float) $row->availed_ytd
            - (float) $row->encashed_ytd - (float) $row->lapsed_ytd, 2);
        $row->save();
    }

    /** Full-month Basic and DA as on the last day of the run month. */
    protected function monthlyBasicDa(Employee $e, SalaryRun $run): array
    {
        $on = Carbon::create((int) $run->period_year, (int) $run->period_month, 1)->endOfMonth()->toDateString();

        $s = SalaryStructure::where('emp_id', $e->emp_id)
            ->where('status', 'Active')
            ->where(fn ($q) => $q->whereNull('effective_from')->orWhere('effective_from', '<=', $on))
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>=', $on))
            ->orderByDesc('effective_from')
            ->first();

        if ($s) {
            return [round((float) $s->basic, 2), round((float) $s->da, 2)];
        }

        return [round((float) ($e->current_basic ?? 0), 2), round((float) ($e->current_da ?? 0), 2)];
    }
}
