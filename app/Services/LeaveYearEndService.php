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
        return $this->eligible($e, Carbon::create((int) $run->period_year, (int) $run->period_month, 1)->endOfMonth());
    }

    /** Staff / Sub-Staff not relieved on or before the leave-year end. */
    public function eligible(Employee $e, Carbon $yearEnd): bool
    {
        $types = (array) config('hreasy.leave.employee_types', []);
        if (!in_array((string) $e->employee_type, $types, true)) {
            return false;
        }
        if ($e->date_of_relieving && Carbon::parse($e->date_of_relieving)->lte($yearEnd)) {
            return false;
        }

        return true;
    }

    /**
     * Estimate without payroll: what the year-end would pay if it ran now.
     * Same maths as the December run, from the balance as ledgered so far
     * (only payrolled months' leave is deducted) and Basic+DA as on $asOf
     * (today, clamped into the leave year). Writes nothing; TDS = 0.
     */
    public function preview(Employee $e, int $leaveYear, ?Carbon $asOf = null): ?LeaveEncashment
    {
        [$from, $to] = LeaveYear::window($leaveYear);
        if (!$this->eligible($e, $to)) {
            return null;
        }

        $code = (string) config('hreasy.leave.encash.code', 'PL');
        $bal  = $this->balance($e, $code, $leaveYear);
        if (!$bal) {
            return null;
        }

        $asOf = ($asOf ?? now())->copy();
        $on   = ($asOf->lt($from) ? $from : ($asOf->gt($to) ? $to : $asOf))->toDateString();
        $calc = $this->calculate($e, $bal, $on);
        if ($calc['encash_days'] <= 0) {
            return null;
        }

        $row = new LeaveEncashment(array_merge($calc, [
            'company_id'   => $e->company_id,
            'emp_id'       => $e->emp_id,
            'leave_year'   => $leaveYear,
            'leave_code'   => $code,
            'period_year'  => $to->year,
            'period_month' => $to->month,
            'tds'          => 0,
            'net_amount'   => $calc['amount'],
            'status'       => 'Preview',
        ]));
        $row->setRelation('emp', $e);

        return $row;
    }

    /**
     * The year-end PL maths, shared by preview and the December run:
     * encash = max(0, opening + accrued − availed − retain_days), paid at
     * (monthly Basic + DA) ÷ divisor per day.
     */
    protected function calculate(Employee $e, LeaveBalance $bal, string $on): array
    {
        $cfg     = (array) config('hreasy.leave.encash');
        $retain  = (float) ($cfg['retain_days'] ?? 30);
        $divisor = max(1, (int) ($cfg['divisor'] ?? 30));

        $before = $this->preYearEnd($bal);
        $days   = round(max(0.0, $before - $retain), 2);
        [$basic, $da] = $this->monthlyBasicDa($e, $on);

        return [
            'balance_days'  => $before,
            'retain_days'   => $retain,
            'encash_days'   => $days,
            'monthly_basic' => $basic,
            'monthly_da'    => $da,
            'divisor'       => $divisor,
            'per_day_rate'  => round(($basic + $da) / $divisor, 4),
            'amount'        => round(($basic + $da) * $days / $divisor, 2),
        ];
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
        $credit  = (float) ($cfg['annual_credit'] ?? 20);

        $bal = $this->balance($e, $code, $leaveYear);
        if (!$bal) {
            return null;
        }

        $on     = Carbon::create((int) $run->period_year, (int) $run->period_month, 1)->endOfMonth()->toDateString();
        $calc   = $this->calculate($e, $bal, $on);
        $before = $calc['balance_days'];
        $days   = $calc['encash_days'];

        $this->closeRow($bal, encashed: $days, lapsed: 0.0);
        $this->openNextYear($e, $code, $leaveYear + 1, round($before - $days + $credit, 2));

        if ($days <= 0) {
            LeaveEncashment::where('emp_id', $e->emp_id)->where('leave_code', $code)
                ->where('leave_year', $leaveYear)->delete();
            return null;
        }

        $amount = $calc['amount'];

        // TDS is entered by HR on the statement; keep it across recomputes.
        $tds = (float) (LeaveEncashment::where('emp_id', $e->emp_id)->where('leave_code', $code)
            ->where('leave_year', $leaveYear)->value('tds') ?? 0);
        $tds = min($tds, $amount);

        return LeaveEncashment::updateOrCreate(
            ['emp_id' => $e->emp_id, 'leave_code' => $code, 'leave_year' => $leaveYear],
            array_merge($calc, [
                'company_id'    => $e->company_id,
                'run_id'        => $run->run_id,
                'period_year'   => $run->period_year,
                'period_month'  => $run->period_month,
                'tds'           => $tds,
                'net_amount'    => round($amount - $tds, 2),
                'status'        => 'Computed',
            ])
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

    /**
     * Unsaved stand-in for a leave-year row the December payroll has not
     * created yet (e.g. a January leave applied before December payroll ran).
     * Opening is what the year-end would set: PL = min(balance, retain) +
     * annual credit; CL/SL = annual quota. Same eligibility as the year-end.
     */
    public function projectedRow(Employee $e, string $code, int $leaveYear): ?LeaveBalance
    {
        $prev = $this->balance($e, $code, $leaveYear - 1);
        if (!$prev || !$this->eligible($e, LeaveYear::window($leaveYear - 1)[1])) {
            return null;
        }

        $cfg = (array) config('hreasy.leave.encash');
        if ($code === (string) ($cfg['code'] ?? 'PL')) {
            $before  = $this->preYearEnd($prev);
            $opening = round(min($before, (float) ($cfg['retain_days'] ?? 30)) + (float) ($cfg['annual_credit'] ?? 20), 2);
        } elseif (in_array($code, (array) config('hreasy.leave.lapse_codes', []), true)) {
            $opening = (float) (LeaveType::where('leave_code', $code)->where('active_flag', true)->value('annual_quota') ?? 0);
        } else {
            return null;
        }

        return new LeaveBalance([
            'emp_id' => $e->emp_id, 'company_id' => $e->company_id, 'fy' => $leaveYear, 'leave_code' => $code,
            'opening_balance' => (string) $opening, 'accrued_ytd' => '0', 'availed_ytd' => '0',
            'encashed_ytd' => '0', 'lapsed_ytd' => '0', 'closing_balance' => (string) $opening,
        ]);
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

    /** Full-month Basic and DA in effect on $on (Y-m-d). */
    protected function monthlyBasicDa(Employee $e, string $on): array
    {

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
