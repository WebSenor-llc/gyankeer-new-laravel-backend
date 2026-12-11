<?php

namespace App\Services;

use App\Models\AttendanceDaily;
use App\Models\Employee;
use App\Models\SalaryStructure;
use App\Models\Payslip;
use App\Models\SalaryRun;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

/**
 * Hreasy by WebSenor — Payroll Engine
 * ====================================
 * Orchestrates monthly salary computation: earnings, statutory deductions,
 * employer contributions, net pay and CTC. Plug-in calculators for each
 * statutory head are injected via constructor.
 */
class PayrollEngine
{
    public function __construct(
        protected PFCalculator       $pf,
        protected ESICalculator      $esi,
        protected PTCalculator       $pt,
        protected LWFCalculator      $lwf,
        protected TaxCalculator      $tax,
        protected GratuityCalculator $gratuity,
        protected BonusCalculator    $bonus,
    ) {}

    /**
     * Run payroll for a company / period and persist Payslip rows.
     *
     * @param  int  $companyId
     * @param  int  $year
     * @param  int  $month
     * @return SalaryRun
     */
    public function run(int $companyId, int $year, int $month): SalaryRun
    {
        return DB::transaction(function () use ($companyId, $year, $month) {

            $run = SalaryRun::create([
                'run_code'     => sprintf('SALRUN-%04d-%02d', $year, $month),
                'period_year'  => $year,
                'period_month' => $month,
                'company_id'   => $companyId,
                'status'       => 'Draft',
                'run_started_at' => now(),
                'created_by'   => auth()->user()?->name ?? 'system',
            ]);

            $employees = Employee::where('company_id', $companyId)
                ->where('active_flag', true)
                ->where('employment_status', 'Active')
                ->cursor();

            $totals = [
                'earnings' => 0, 'deductions' => 0, 'net' => 0, 'ctc' => 0,
                'pf_emp' => 0, 'pf_er' => 0, 'eps' => 0, 'edli' => 0, 'admin' => 0,
                'esi_emp' => 0, 'esi_er' => 0, 'pt' => 0, 'lwf_emp' => 0, 'lwf_er' => 0,
                'tds' => 0, 'bonus' => 0, 'gratuity' => 0,
            ];

            foreach ($employees as $emp) {
                $payslip = $this->computeForEmployee($emp, $run);
                foreach (['earnings','deductions','net','ctc'] as $k) {
                    $totals[$k] += $payslip->{
                        match($k){
                            'earnings'=>'gross_earnings',
                            'deductions'=>'total_deductions',
                            'net'=>'net_pay',
                            'ctc'=>'total_employer_cost',
                        }
                    };
                }
                $totals['pf_emp']  += $payslip->epf_emp;
                $totals['pf_er']   += $payslip->employer_pf;
                $totals['eps']     += $payslip->eps;
                $totals['edli']    += $payslip->edli;
                $totals['admin']   += $payslip->pf_admin;
                $totals['esi_emp'] += $payslip->esi_emp;
                $totals['esi_er']  += $payslip->employer_esi;
                $totals['pt']      += $payslip->pt;
                $totals['lwf_emp'] += $payslip->lwf_emp;
                $totals['lwf_er']  += $payslip->lwf_employer;
                $totals['tds']     += $payslip->tds;
                $totals['bonus']   += $payslip->bonus;
                $totals['gratuity']+= $payslip->gratuity_provision;
            }

            $run->update([
                'eligible_emp_count'         => $employees->count(),
                'total_earnings'             => $totals['earnings'],
                'total_deductions'           => $totals['deductions'],
                'total_net_payout'           => $totals['net'],
                'total_employer_cost'        => $totals['ctc'],
                'total_pf_emp'               => $totals['pf_emp'],
                'total_pf_er'                => $totals['pf_er'],
                'total_eps'                  => $totals['eps'],
                'total_edli'                 => $totals['edli'],
                'total_admin'                => $totals['admin'],
                'total_esi_emp'              => $totals['esi_emp'],
                'total_esi_er'               => $totals['esi_er'],
                'total_pt'                   => $totals['pt'],
                'total_lwf_emp'              => $totals['lwf_emp'],
                'total_lwf_er'               => $totals['lwf_er'],
                'total_tds'                  => $totals['tds'],
                'total_bonus_provision'      => $totals['bonus'],
                'total_gratuity_provision'   => $totals['gratuity'],
                'total_arrears' => Payslip::where('run_id', $run->run_id)->sum('arrear'),
                'calc_completed_at'          => now(),
            ]);

            $this->finaliseStatutoryTotals($run);

            return $run->fresh();
        });
    }

    /**
     * Compute one employee's payslip for a period.
     */
    public function computeForEmployee(Employee $e, SalaryRun $run): Payslip
    {
        // Period window
        $periodStart = Carbon::createFromDate($run->period_year, $run->period_month, 1)->startOfDay();
        $periodEnd   = (clone $periodStart)->endOfMonth();
        $periodDays  = (int) $periodStart->daysInMonth;

        // Fetch every Active structure whose [effective_from, effective_to?? +∞]
        // overlaps this period. When two overlap (mid-month hike) we weight each
        // component by the number of days it was in effect.
        $structures = SalaryStructure::where('emp_id', $e->emp_id)
            ->where('status', 'Active')
            ->where(function ($q) use ($periodEnd) {
                $q->whereNull('effective_from')->orWhere('effective_from', '<=', $periodEnd->toDateString());
            })
            ->where(function ($q) use ($periodStart) {
                $q->whereNull('effective_to')->orWhere('effective_to', '>=', $periodStart->toDateString());
            })
            ->orderBy('effective_from')
            ->get();

        $components = ['basic' => 0.0, 'hra' => 0.0, 'da' => 0.0, 'conv' => 0.0, 'med' => 0.0, 'spl' => 0.0];

        if ($structures->count() === 1) {
            $s = $structures->first();
            $components['basic'] = (float) $s->basic;
            $components['hra']   = (float) $s->hra;
            $components['da']    = (float) $s->da;
            $components['conv']  = (float) $s->conveyance;
            $components['med']   = (float) $s->medical;
            $components['spl']   = (float) $s->special_allowance;
        } elseif ($structures->count() > 1) {
            $psDate = $periodStart->copy()->startOfDay();
            $peDate = $periodEnd->copy()->startOfDay();
            foreach ($structures as $s) {
                $sFrom = $s->effective_from ? Carbon::parse($s->effective_from)->startOfDay() : $psDate;
                $sTo   = $s->effective_to   ? Carbon::parse($s->effective_to)->startOfDay()   : $peDate;
                $winStart = $sFrom->greaterThan($psDate) ? $sFrom : $psDate;
                $winEnd   = $sTo->lessThan($peDate)      ? $sTo   : $peDate;
                $days = (int) $winStart->diffInDays($winEnd) + 1;
                if ($days <= 0) continue;
                $w = $days / $periodDays;
                $components['basic'] += ((float) $s->basic)             * $w;
                $components['hra']   += ((float) $s->hra)               * $w;
                $components['da']    += ((float) $s->da)                * $w;
                $components['conv']  += ((float) $s->conveyance)        * $w;
                $components['med']   += ((float) $s->medical)           * $w;
                $components['spl']   += ((float) $s->special_allowance) * $w;
            }
        } else {
            // Legacy employees with no structure row — fall back to employee master.
            $components['basic'] = (float) ($e->current_basic ?? 0);
            $components['hra']   = (float) ($e->current_hra   ?? 0);
            $components['da']    = (float) ($e->current_da    ?? 0);
            $components['conv']  = (float) (is_numeric($e->current_conv ?? 0) ? $e->current_conv : 0);
            $components['med']   = (float) (is_numeric($e->current_med  ?? 0) ? $e->current_med  : 0);
            $components['spl']   = (float) ($e->current_spl ?? 0);
        }

        $basic = $components['basic'];
        $hra   = $components['hra'];
        $da    = $components['da'];
        $conv  = $components['conv'];
        $med   = $components['med'];
        $spl   = $components['spl'];

        // If gross is set but components don't add up (Excel imports often had
        // House Rent / Education on top), backfill the residual into spl_allow.
        // Only apply the current_gross fallback when we used the legacy current_*
        // path (no structures) — for structure-driven runs the sum is authoritative.
        $sum   = $basic + $hra + $da + $conv + $med + $spl;
        if ($structures->isEmpty()) {
            $gross = (float) ($e->current_gross ?? $sum);
            if ($gross > 0 && $sum < $gross) {
                $spl += ($gross - $sum);
            } elseif ($gross <= 0) {
                $gross = $sum;
            }
        } else {
            $gross = $sum;
        }

        // === Attendance-driven proration ===
        // Total days in this period (28/29/30/31)
        $totalDays = $periodDays;

        // === Final Settlement (FNF) — exited employees ===
        // If date_of_relieving falls inside this month, cap the period to that
        // date. If it's BEFORE this month, the engine query already excluded
        // the employee. If it's AFTER this month, normal payroll runs.
        $isFinalSettlement = false;
        if (\Illuminate\Support\Facades\Schema::hasColumn('employees', 'date_of_relieving') && !empty($e->date_of_relieving)) {
            $relieve = Carbon::parse($e->date_of_relieving);
            if ($relieve->lt($periodStart)) {
                // Already left before this month — should not be on payroll.
                throw new \RuntimeException("Employee {$e->emp_id} relieved on {$relieve->toDateString()}, before period start.");
            }
            if ($relieve->lte($periodEnd)) {
                // Mid-month exit → only count up to relieving day
                $totalDays = (int) $relieve->day;
                $isFinalSettlement = true;
            }
        }

        // Pull attendance for this employee in this period
        $start = Carbon::createFromDate($run->period_year, $run->period_month, 1)->startOfDay();
        $end   = (clone $start)->endOfMonth();

        // ── Prefer attendance_summary (raw fractional counts entered via
        //    /attendance/counts). Falls back to attendance_daily for legacy data. ──
        $absentDays  = 0;
        $halfDays    = 0;
        $presentDays = 0;
        $paidLeaves  = 0;
        $paidHolidays= 0;     // PH — paid holidays (Republic Day, Diwali, etc.)
        $usedSummary = false;

        if (\Illuminate\Support\Facades\Schema::hasTable('attendance_summary')) {
            $summary = \App\Models\AttendanceSummary::where('emp_id', $e->emp_id)
                ->where('period_year', $run->period_year)
                ->where('period_month', $run->period_month)
                ->first();
            if ($summary) {
                $presentDays  = (float) $summary->p_count;
                $paidLeaves   = $summary->totalLeaveDays() + (float) $summary->w_count;
                $absentDays   = (float) $summary->a_count;
                $halfDays     = (float) $summary->hd_count;
                $paidHolidays = (float) ($summary->ph_count ?? 0);
                $usedSummary  = true;
            }
        }

        // Detect whether this is a contract-worker salary group early — needed
        // for the unmarked-day handling below (different policy per category).
        $groupNameForCheck  = (string) ($e->salary_group->salary_group_name ?? '');
        $isWorkerForFallback = (bool) preg_match('/^\s*Cont(r?)a(r?)ctor\b/i', $groupNameForCheck);

        if (!$usedSummary) {
            $attendance = AttendanceDaily::where('emp_id', $e->emp_id)
                ->whereBetween('attn_date', [$start->toDateString(), $end->toDateString()])
                ->get()
                ->keyBy(fn ($r) => Carbon::parse($r->attn_date)->toDateString());

            $unpaidStatuses = ['Absent', 'LOP', 'Unpaid Leave'];

            if ($attendance->count() > 0) {
                foreach ($attendance as $row) {
                    $s = (string) ($row->status ?? '');
                    if (in_array($s, $unpaidStatuses, true))      $absentDays++;
                    elseif ($s === 'Half Day')                    $halfDays++;
                    elseif ($s === 'Present' || $s === 'On Duty') $presentDays++;
                    elseif ($s !== '')                            $paidLeaves++;   // On Leave / Holiday / Weekly Off
                }
                // ── Unmarked-day handling ──
                //   Regular employees (monthly salary): unmarked → Present
                //     (legacy: salaried staff don't always track daily attendance)
                //   Contract workers (daily wage): unmarked → ABSENT
                //     (you must explicitly mark each Present day, otherwise no pay)
                $unmarked = max(0, $totalDays - $attendance->count());
                if ($isWorkerForFallback) {
                    $absentDays += $unmarked;     // strict — no inflated salary
                } else {
                    $presentDays += $unmarked;
                }
            } else {
                // No attendance entries at all
                if ($isWorkerForFallback) {
                    // No attendance for a worker → no pay (fail-safe)
                    $absentDays = $totalDays;
                } else {
                    // Legacy behavior for staff: full attendance assumed
                    $presentDays = $totalDays;
                }
            }
        }

        // ─── Determine wage model: contract worker vs regular employee ─────
        // Contract workers (employees in a "Contractor" salary group with type
        // Worker/Sub-Staff/Labour) are paid ONLY for actual present days.
        // Weekly Offs, CL, SL, PL are NOT paid — pure daily-wage model.
        // Regular employees (Staff, etc.) get paid for W/Off + paid leaves
        // (full-month-attendance assumption, prorated only for absent + HD/2).
        $isContractWorker = false;
        $groupName = (string) ($e->salary_group->salary_group_name ?? '');
        // Match "Contractor" / "Contarctor" (legacy typo) anywhere in the name —
        // at the start ("Contractor - Hari Singh"), end ("Gajendra Singh
        // Kitawat Contractor"), or middle. Case-insensitive.
        if (preg_match('/Cont(r?)a(r?)ctor/i', $groupName)) {
            $isContractWorker = true;
        }

        if ($isContractWorker) {
            // ── Contract worker daily-wage formula ───────────────────────
            //   Salary    = Basic + HRA + DA + Conv + Med + Spl  (sum)
            //   per_day   = Salary ÷ 26 (workable days)
            //   payable_days = Present + Paid Holidays + 0.5×Half-Days
            //   final_salary = per_day × payable_days
            //   ⇒ payRatio   = payable_days ÷ 26
            // PH (paid holiday — Republic Day, Diwali, etc.) is treated
            // exactly like Present for workers. W/Off and CL/SL/PL stay UNPAID.
            $payableDays   = $presentDays + $paidHolidays + ($halfDays * 0.5);
            $workableDays  = (int) config('hreasy.payroll.worker_divisor', 26);
            $payRatio      = $workableDays > 0 ? ($payableDays / $workableDays) : 0;
            // For payslip display, show LOP relative to the 26-day standard
            $lopDays       = max(0, $workableDays - $payableDays);
        } else {
            // ── Regular employee (Staff, Sub-Staff) — UNCHANGED ──────────
            // Monthly-salaried employees get paid everything except Absent
            // + 0.5×HD. PH is irrelevant here (their pay isn't day-based).
            $lopDays     = $absentDays + ($halfDays * 0.5);
            $payableDays = max(0, $totalDays - $lopDays);
            $payRatio    = $totalDays > 0 ? ($payableDays / $totalDays) : 1;
        }

        // Prorate every component
        $basic = round($basic * $payRatio, 2);
        $hra   = round($hra   * $payRatio, 2);
        $da    = round($da    * $payRatio, 2);
        $conv  = round((float) $conv * $payRatio, 2);
        $med   = round((float) $med  * $payRatio, 2);
        $spl   = round($spl   * $payRatio, 2);
        $gross = round($gross * $payRatio, 2);

        // === Lookup OT for record-keeping ONLY ===
        // OT is paid separately (outside the salary slip) per HR policy. The
        // amount is stored on the payslip for audit/reporting but is NEVER
        // added to gross_earnings, total_deductions, or net_pay.
        $otAmount = 0.0;
        if (\Illuminate\Support\Facades\Schema::hasTable('overtime_records')) {
            $ot = \App\Models\OvertimeRecord::where('emp_id', $e->emp_id)
                ->where('period_year',  $run->period_year)
                ->where('period_month', $run->period_month)
                ->first();
            if ($ot) {
                $otAmount = (float) $ot->ot_amount;
            }
        }

        // === Statutory (computed on PRORATED wages — EXCLUDING OT) ===
        // CoSS 2020 §2(88): pass full component breakdown so PF & ESI use
        // the unified wage definition with the 50% add-back proviso. Wages
        // for ESI/PF are NOT the same as gross when HRA + Conv + etc. exceed
        // half of total remuneration.
        // OT is intentionally excluded from this $gross because per HR policy
        // ESI/PF are not deducted on overtime — OT is paid in full as a top-up.
        $components = [
            'basic'   => $basic,
            'da'      => $da,
            'hra'     => (float) $hra,
            'conv'    => (float) $conv,
            'medical' => (float) $med,
            'spl'     => (float) $spl,
            'gross'   => $gross,
        ];
        // ── Per-employee statutory toggles (Manage Salary > Config flags) ──
        // === Arrears posted to this period (Payroll > Arrears) ===
        // Paid in full, not prorated. Matched on posting period only, so
        // regenerating a run never loses or doubles them. Kept out of $gross
        // until after bonus/gratuity, which run on regular wages.
        $arrears       = \App\Models\Arrear::forPosting(
            (int) $e->emp_id, (int) $run->period_year, (int) $run->period_month
        )->get();
        $arrearTotal   = round((float) $arrears->sum('total_arrear'), 2);
        $arrearPfWage  = round((float) $arrears->where('pf_wage_flag', true)->sum('total_arrear'), 2);
        $arrearEsiWage = round((float) $arrears->where('esi_wage_flag', true)->sum('total_arrear'), 2);

        // Default behavior when flags are not set / column missing: applicable.
        // When HR explicitly unchecks PF/ESI/LWF on /payroll/manage-salary/{id}/config,
        // the corresponding deduction is set to ₹0 here.
        $pfApplicable  = !\Illuminate\Support\Facades\Schema::hasColumn('employees', 'pf_applicable_flag')
                         || ($e->pf_applicable_flag ?? true) == true;
        $esiApplicable = !\Illuminate\Support\Facades\Schema::hasColumn('employees', 'esi_applicable_flag')
                         || ($e->esi_applicable_flag ?? true) == true;
        $lwfApplicable = !\Illuminate\Support\Facades\Schema::hasColumn('employees', 'lwf_apply_flag')
                         || ($e->lwf_apply_flag ?? true) == true;

        // EPFO 2026: ceiling resolved per-period from statutory_slabs. Prorate
        // the cap ONLY for mid-month joiners/exits — NOT for LOP. Per EPFO
        // practice, LOP reduces earned EPF wage but the ceiling stays at full
        // monthly value; NCP days are reported separately in the ECR.
        $period = sprintf('%04d-%02d', (int) $run->period_year, (int) $run->period_month);
        $iwFlag = \Illuminate\Support\Facades\Schema::hasColumn('employees', 'iw_flag')
                  && ($e->iw_flag ?? false) == true;
        // Mid-month DOJ check: joined inside this period window.
        $isMidMonthJoiner = false;
        if (\Illuminate\Support\Facades\Schema::hasColumn('employees', 'date_of_joining') && !empty($e->date_of_joining)) {
            $doj = Carbon::parse($e->date_of_joining);
            if ($doj->gte($periodStart) && $doj->lte($periodEnd) && $doj->day > 1) {
                $isMidMonthJoiner = true;
            }
        }
        // Worked days for cap proration: full month unless FNF/mid-month join.
        $pfWorkedDays = 0;
        $pfMonthDays  = 0;
        if ($isFinalSettlement) {
            $pfWorkedDays = (int) $totalDays;
            $pfMonthDays  = (int) $periodDays;
        } elseif ($isMidMonthJoiner) {
            $doj = Carbon::parse($e->date_of_joining);
            $pfWorkedDays = (int) ($periodDays - $doj->day + 1);
            $pfMonthDays  = (int) $periodDays;
        }
        $pf = $pfApplicable
            ? $this->pf->compute(
                $components + ['arrear' => $arrearPfWage],
                $period,
                $iwFlag,
                $pfWorkedDays,
                $pfMonthDays
            )
            : ['wage' => 0, 'employee' => 0, 'employer' => 0, 'eps' => 0, 'edli' => 0, 'admin' => 0, 'cap_snapshot' => 0];
        // FPF unchecked → no EPS; employer 12% routed fully to EPF.
        $fpfApplicable = !\Illuminate\Support\Facades\Schema::hasColumn('employees', 'fpf_applicable_flag')
                         || ($e->fpf_applicable_flag ?? true) == true;
        if ($pfApplicable && !$fpfApplicable) {
            $pf = $this->pf->withoutEps($pf);
        }
        $esi = $esiApplicable
            ? $this->esi->compute($components + ['arrear' => $arrearEsiWage])
            : ['eligible' => false, 'wage' => 0, 'employee' => 0, 'employer' => 0];
        // Default to RJ (Rajasthan — no PT, no LWF) when the employee record
        // doesn't specify a state. Override per-employee via the edit form.
        $pt  = $this->pt->compute($gross + $arrearTotal, $e->pt_state ?? 'RJ', $run->period_month);
        $lwf = $lwfApplicable
            ? $this->lwf->compute($e->lwf_state ?? 'RJ', $run->period_month)
            : ['employee' => 0, 'employer' => 0];
        // TDS — auto-computation DISABLED per HR policy. Defaults to 0 and is
        // only applied when manually entered via /payroll/salary-deductions/create
        // (handled in the manual_deductions block below).
        $tds = 0.0;
        $grat= $this->gratuity->provision($basic + $da);
        $bon = $this->bonus->monthlyProvision($basic + $da, $gross);

        // Arrears now join gross → net pay and CTC.
        $gross = round($gross + $arrearTotal, 2);

        // === OT is paid SEPARATELY (outside payslip) — do NOT add to gross.
        //     The $otAmount is stored on the payslip's ot_amount column purely
        //     for reference, but gross_earnings stays at the regular wage. ===

        // === Manual deductions (entered before payroll runs) ===
        // HR can pre-enter advances, loans, TDS overrides, VPF, mobile/canteen/etc.
        // via /payroll/salary-deductions/create. The engine applies them here.
        $advanceRecovery = 0.0;
        $loanEmi         = 0.0;
        // VPF is a standing election on the employee master (employees.vpf_amount):
        // a fixed amount that auto-applies every month. A per-month manual entry
        // (manual_deductions.vpf_deduction), if present and > 0, overrides it.
        $vpfAmount       = (float) ($e->vpf_amount ?? 0);  // Voluntary PF (extra employee EPF contribution)
        $postDeduction   = 0.0;  // sum of AG donation + maintenance + mobile + canteen + misc + rent
        if (\Illuminate\Support\Facades\Schema::hasTable('manual_deductions')) {
            $manual = \App\Models\ManualDeduction::where('emp_id', $e->emp_id)
                ->where('period_year', $run->period_year)
                ->where('period_month', $run->period_month)
                ->first();
            if ($manual) {
                $advanceRecovery = (float) $manual->advance_deduction;
                $loanEmi         = (float) $manual->loan_deduction;
                $postDeduction   = $manual->postDeductionTotal();
                if (\Illuminate\Support\Facades\Schema::hasColumn('manual_deductions','vpf_deduction')
                    && (float) ($manual->vpf_deduction ?? 0) > 0) {
                    $vpfAmount   = (float) $manual->vpf_deduction;
                }
                // TDS comes ONLY from manual entry now (auto-compute is disabled).
                // Use whatever HR entered, including 0.
                $tds = (float) ($manual->tds_deduction ?? 0);
            }
        }

        // VPF is an extra EPF contribution — impossible without PF membership.
        if (!$pfApplicable) {
            $vpfAmount = 0.0;
        }

        // === Aggregate ===
        $totalDed =$pf['employee'] + $esi['employee'] + $pt + $lwf['employee'] + $tds
                  + $vpfAmount
                  + $loanEmi + $advanceRecovery + $postDeduction;
        $netPay   = $gross - $totalDed;
        $ctc      = $gross + $pf['employer'] + $pf['eps'] + $pf['edli'] + $pf['admin']
                          + $esi['employer'] + $grat + $lwf['employer'];

        $payslipPayload = [
            'run_id'              => $run->run_id,
            'emp_id'              => $e->emp_id,
            'period_year'         => $run->period_year,
            'period_month'        => $run->period_month,
            'payable_days'        => $payableDays,
            'lop_days'            => $lopDays,
            'present_days'        => $presentDays,
            'basic'               => $basic,
            'hra'                 => $hra,
            'da'                  => $da,
            'conveyance'          => $conv,
            'medical'             => $med,
            'spl_allow'           => $spl,
            'ot_amount'           => $otAmount,
            'arrear'              => $arrearTotal,
            'arrear_pf_wage'      => $pfApplicable ? $arrearPfWage : 0,
            'arrear_esi_wage'     => $esi['eligible'] ? $arrearEsiWage : 0,
            'gross_earnings'      => $gross,
            'epf_emp'             => $pf['employee'],
            'esi_emp'             => $esi['employee'],
            'pt'                  => $pt,
            'lwf_emp'             => $lwf['employee'],
            'tds'                 => $tds,
            'bonus'               => $bon,
            'loan_emi'            => $loanEmi,
            'advance_recovery'    => $advanceRecovery,
            'post_deduction'      => $postDeduction,
            'total_deductions'    => $totalDed,
            'net_pay'             => $netPay,
            'employer_pf'         => $pf['employer'],
            'eps'                 => $pf['eps'],
            'edli'                => $pf['edli'],
            'pf_admin'            => $pf['admin'],
            'employer_esi'        => $esi['employer'],
            'gratuity_provision'  => $grat,
            'lwf_employer'        => $lwf['employer'],
            'total_employer_cost' => $ctc,
            'bank_id'             => $e->bank_id,
            'bank_account'        => $e->bank_account_no,
            'ifsc'                => $e->bank_ifsc,
            'disbursement_mode'   => $e->salary_disbursement_mode ?? 'NEFT',
            'disbursement_status' => 'Pending',
            'generated_at'        => now(),
        ];
        // Include VPF only if the column has been migrated
        if (\Illuminate\Support\Facades\Schema::hasColumn('payslips', 'vpf')) {
            $payslipPayload['vpf'] = $vpfAmount;
        }
        // Immutable per-slip cap snapshot — ESS payslip renders this value, not
        // the current config/slab. Guarantees old slips redisplay with the cap
        // that was in force when the run was computed (EPFO 2026 cutover).
        if (\Illuminate\Support\Facades\Schema::hasColumn('payslips', 'pf_wage_cap_snapshot')) {
            $payslipPayload['pf_wage_cap_snapshot'] = $pf['cap_snapshot'] ?? 0;
        }
        $payslip = Payslip::create($payslipPayload);

        // Audit: which run paid these arrears
        foreach ($arrears as $arrear) {
            $arrear->update(['posting_run_id' => $run->run_id]);
        }

        // Backfill manual_deductions row with the new payslip_id (so future
        // joins / reports can link line items to their payslip)
        if (isset($manual) && $manual) {
            $manual->update(['payslip_id' => $payslip->payslip_id]);
        }

        // ── Leave-balance decrement (idempotent via leave_ledger) ──
        // Uses attendance_summary CL/PL/SL counts for this period; writes a
        // ledger row per (emp × code × period) then recomputes closing balance
        // on leave_balances from opening + accrued − sum(ledger).
        try {
            $this->applyLeaveLedger($e, $run);
        } catch (\Throwable $ex) {
            // Don't break payroll if leave tables are missing/locked — just log
            \Log::warning("LeaveLedger update skipped for emp {$e->emp_id}: " . $ex->getMessage());
        }

        // ── Leave year-end (Dec run): PL encashment on its own slip, CL/SL
        // lapse, next year's balances opened. Never touches this payslip.
        try {
            app(LeaveYearEndService::class)->processEmployee($e, $run);
        } catch (\Throwable $ex) {
            \Log::warning("Leave year-end skipped for emp {$e->emp_id}: " . $ex->getMessage());
        }

        return $payslip;
    }

    /**
     * EPFO 2026 — company-level finalisation after per-employee totals.
     *
     * 1) PF admin: enforce ₹500/month floor on aggregated admin, store the
     *    top-up on salary_runs.pf_admin_topup (ECR adds this on top).
     * 2) If company is an exempted trust, compute monthly inspection charges:
     *      EPF  : max(0.18% × total PF wages, ₹8750)
     *      EDLI : max(0.005% × total PF wages, ₹1250)
     *    Written to salary_runs.pf_inspection_epf / pf_inspection_edli.
     *
     * Called from run()/recompute/rebuild AFTER totals are aggregated.
     */
    public function finaliseStatutoryTotals(SalaryRun $run): void
    {
        if (!\Illuminate\Support\Facades\Schema::hasColumn('salary_runs', 'pf_admin_topup')) {
            return;
        }

        $totalAdmin = (float) ($run->total_admin ?? 0);
        $adminFloor = (float) config('hreasy.pf.admin_floor', 500);
        $topup      = max(0.0, round($adminFloor - $totalAdmin, 2));

        $update = ['pf_admin_topup' => $topup];

        $isExempted = \Illuminate\Support\Facades\Schema::hasColumn('companies', 'exempted_trust_flag')
            && (bool) \App\Models\Company::where('company_id', $run->company_id)
                ->value('exempted_trust_flag');

        if ($isExempted) {
            $totalPfWage = (float) \App\Models\Payslip::where('run_id', $run->run_id)
                ->sum(\Illuminate\Support\Facades\DB::raw('COALESCE(pf_wage_cap_snapshot, 0)'));
            // When snapshot absent (legacy), derive from employee EPF (÷ 12%)
            if ($totalPfWage <= 0) {
                $totalPfWage = (float) $run->total_pf_emp / (config('hreasy.pf.employee_rate') / 100);
            }
            $epfInsp = max(
                round($totalPfWage * (float) config('hreasy.pf.epf_inspection_rate', 0.18) / 100, 2),
                (float) config('hreasy.pf.epf_inspection_floor', 8750)
            );
            $edliInsp = max(
                round($totalPfWage * (float) config('hreasy.pf.edli_inspection_rate', 0.005) / 100, 2),
                (float) config('hreasy.pf.edli_inspection_floor', 1250)
            );
            $update['pf_inspection_epf']  = $epfInsp;
            $update['pf_inspection_edli'] = $edliInsp;
        }

        $run->update($update);
    }

    /**
     * Apply the month's CL/PL/SL consumption to leave_ledger + leave_balances.
     * Called from computeForEmployee. Re-running for the same period UPDATES
     * the same ledger row (unique key), so balances never double-decrement.
     *
     * Leave year per App\Support\LeaveYear (default calendar: Jan..Dec 2026 = 2026).
     */
    protected function applyLeaveLedger(Employee $e, SalaryRun $run): void
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('leave_ledger')) return;
        if (!\Illuminate\Support\Facades\Schema::hasTable('leave_balances')) return;

        $year  = (int) $run->period_year;
        $month = (int) $run->period_month;

        $fy = \App\Support\LeaveYear::forPeriod($year, $month);
        [$fyFromKey, $fyToKey] = \App\Support\LeaveYear::periodKeys($fy);

        $att = \App\Models\AttendanceSummary::where('emp_id', $e->emp_id)
            ->where('period_year', $year)
            ->where('period_month', $month)
            ->first();
        if (!$att) return;

        $codeMap = [
            'CL' => (float) ($att->cl_count ?? 0),
            'PL' => (float) ($att->pl_count ?? 0),
            'SL' => (float) ($att->sl_count ?? 0),
        ];

        foreach ($codeMap as $code => $days) {
            // Always upsert the ledger row even when days = 0 so re-runs
            // remove a previously-recorded consumption if attendance was edited.
            \DB::table('leave_ledger')->updateOrInsert(
                [
                    'emp_id'       => $e->emp_id,
                    'leave_code'   => $code,
                    'period_year'  => $year,
                    'period_month' => $month,
                ],
                [
                    'company_id'    => $e->company_id,
                    'days_consumed' => $days,
                    'source'        => 'payroll',
                    'updated_at'    => now(),
                    'created_at'    => now(),
                ]
            );

            // Recompute closing balance for this employee+code+leave year from
            // opening + accrued − SUM(ledger consumed in the year) − encashed − lapsed
            $consumed = (float) \DB::table('leave_ledger')
                ->where('emp_id', $e->emp_id)
                ->where('leave_code', $code)
                ->whereRaw('(period_year * 12 + period_month) BETWEEN ? AND ?', [$fyFromKey, $fyToKey])
                ->sum('days_consumed');

            $bal = \App\Models\LeaveBalance::withTrashed()
                ->where('emp_id', $e->emp_id)
                ->where('leave_code', $code)
                ->where('fy', $fy)
                ->first();
            if (!$bal) continue;   // No opening row for this FY — skip silently

            $opening = (float) ($bal->opening_balance ?? 0);
            $accrued = (float) ($bal->accrued_ytd     ?? 0);
            $closing = $opening + $accrued - $consumed
                - (float) ($bal->encashed_ytd ?? 0) - (float) ($bal->lapsed_ytd ?? 0);

            $bal->update([
                'availed_ytd'       => (string) $consumed,
                'closing_balance'   => (string) $closing,
                'last_applied_date' => \Carbon\Carbon::createFromDate($year, $month, 1)->endOfMonth(),
            ]);
        }
    }

    /**
     * Approve the run — moves Draft → Approved
     */
    public function approve(SalaryRun $run, string $approver): SalaryRun
    {
        $run->update([
            'status'             => 'Approved',
            'finance_approved_at'=> now(),
            'created_by'         => $approver,
        ]);
        return $run;
    }

    /**
     * Post (commit) the run, generates GL transactions
     */
    public function post(SalaryRun $run): SalaryRun
    {
        DB::transaction(function () use ($run) {
            // Generate GL salary_transactions per payslip
            // (simplified — extend for full GL posting)
            $run->update(['status'=>'Posted','posted_at'=>now()]);
        });
        return $run;
    }
}
