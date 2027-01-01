# Changelog

## 2027-01-01 — Leave balance follows the leave date

- **Leave › Apply**: balance is now shown and checked for the leave year of the **From date**, not today's. From 1 January, a December leave is checked against the 2026 balance (it showed 0 before). The label shows "Leave Year 2026" / "2027" (it said "FY 2026-27").
- **New year before December payroll**: if December payroll hasn't run yet, the new year's opening is estimated the way the year-end sets it (PL = carried up to 30 + 20, CL/SL = yearly quota), marked with *. Nothing is saved until December payroll runs.
- **December leave after December payroll**: December leave is checked against the balance before lapse/encashment (e.g. 1 CL left on 31 Dec can still be applied). Regenerate December payroll afterwards so encashment and lapse are recalculated.

## 2026-12-29 — PL encashment preview without payroll

- **Payroll › PL Encashment** has a **Preview (estimate, no payroll)** tab next to **Final (from payroll)**. It shows what the year-end would pay if it ran now, any time of the year, salary-group wise with subtotals, CSV and PDF.
- Preview counts only leave of months already payrolled; Basic + DA as on today; TDS shown as 0. Marked **ESTIMATE** on screen and in the PDF.
- Nothing is saved: no encashment rows, no leave-balance change. Preview and the December payroll use the same calculation, so Preview on 31 Dec matches Final.

## 2026-12-17 — Leave Balances shows Encashed and Lapsed

- **Leave › Leave Balances** now has a **PL Encashed** column and **CL / SL Lapsed** columns, so Opening − Availed − Encashed/Lapsed = Closing is visible after the December payroll. Non-zero values are highlighted.
- CSV / Excel export includes the same columns.

## 2026-12-17 — Exited employees out of payroll list

- **Payroll › Generate**: the employee list, the Excel export and "generate all" now leave out employees relieved before the payroll month, and employees marked Resigned/Exited without a relieving date. Employees relieved during the month stay in for their final salary.
- **Leave › Record**: the month filter accepts only YYYY-MM; free text from browsers without a month picker no longer errors.

## 2026-12-11 — PL encashment at year end, leave year Jan–Dec

- **PL encashment**: the December payroll pays PL above 30 days at (monthly Basic + DA) ÷ 30 per day. The 30 days carry forward and January adds 20. Example: 50 PL → 20 paid, 30 kept, 50 again in January. 30 or fewer → nothing paid.
- Paid on a **separate encashment slip**, not on the salary slip. See **Payroll › PL Encashment** (statement, CSV, PDF, per-employee slip). The statement and PDF are grouped by salary group with subtotals and a grand total, and can be filtered to one group, or the link on the December salary run.
- **CL / SL** lapse to 0 on 31 Dec (not paid). The new year opens at the leave type's yearly quota (CL = 10).
- **TDS on encashment** is entered by HR per employee on the statement; net = amount − TDS. Recomputing December payroll keeps the TDS entered.
- Applies to **Staff and Sub-Staff** only. Employees relieved on or before 31 Dec are skipped (exit settlement stays manual).
- **New joiners** get pro-rata PL: 20 ÷ 12 per month from the joining month, rounded to 0.5 (a July joiner gets 10).
- **Leave year is now Jan–Dec** (was Apr–Mar). Existing FY 2026-27 balances become leave year 2026. Leave Balances shows "Leave Year".
- Leave master: Privilege Leave is now `PL` (was "EL"); Paternity Leave moved to `PAT`.
- Fixed: closing balance now subtracts encashed and lapsed days (payroll and `leave:record` previously ignored them).
- Rules live in `config/hreasy.php` → `leave` (`HREASY_PL_RETAIN_DAYS`, `HREASY_PL_ANNUAL_CREDIT`, `HREASY_PL_ENCASH_DIVISOR`, `HREASY_LEAVE_YEAR_START_MONTH`).

## 2026-11-30 — Arrears paid through payroll

- **Payroll › Arrears** entries are now paid: amount posts to the salary slip of the *Posting* month (earnings, gross, net, CTC), in full, not prorated. Previously entries were saved but never paid.
- **PF / ESI** choosable per arrear. Arrear never affects ESI eligibility; PF ceiling still applies. Bonus and gratuity ignore arrears.
- PF ECR includes PF-able arrears; TDS annual gross no longer multiplies an arrear by 12.
- Arrear form: employee picker, validation, *Cancelled* status; locked once the posting month's salary is Posted. Unused manual PF/ESI/TDS diff inputs removed.
- Arrear form: duplicate entries blocked (no double pay); relieved, inactive or salary-less employees rejected (arrear would never be paid).
- Arrear form: Employee dropdown is searchable (name or ID).
- Add/edit forms keep unticked checkboxes unticked after a validation error.

## 2026-11-14 — PF/FPF/ESI/VPF toggles + salary config gross fixes

- **FPF unchecked** now zeroes EPS; full employer 12% goes to EPF A/C 1 (EE = EPS + ER kept). Applied on payslip and PF ECR (EPS wage 0).
- **VPF** no longer deducted when PF is off (VPF needs EPF membership).
- **VPF field** on Manage Salary › Config now pre-fills and saves `employees.vpf_amount` (was ignored).
- **Gross drop on config save** fixed: Excel-imported employees whose `current_gross` exceeded visible components lost the unmapped amount on save (e.g. emp 13120 ₹27,581 → ₹24,547). Gap now shown in *Other Allow* with a note, so save keeps gross. Gap uses auto-calc values so Education isn't double-counted.
- **Salary structure** `special_allowance` now includes Education (structure has no education column; structure-driven runs dropped it).

## 2026-11-13 — Payslip leave balance shown as of slip month

- Payslip / bulk print Leave Balance (CL, PL) now = opening + accrued − `leave_ledger` consumed from FY start through slip month. Previously showed current closing balance, so old slips reflected later leaves (e.g. May slip showed PL 42 after June leave instead of 50).
- PL now shows 1 decimal like CL.

## 2026-10-20 — EPF/EPS/EDLI wage ceiling ₹15,000 → ₹25,000 (EPFO 2026)

Period-aware ceiling via `statutory_slabs` with `effective_from` / `effective_to` columns. Cutover **01-Oct-2026**: Apr–Sep 2026 runs stay at ₹15k; Oct 2026 onward at ₹25k.

- `config/hreasy.php`: fallbacks bumped; added exempted-trust inspection rates/floors, admin floor, cutover period.
- `app/Services/PFCalculator.php`: period-aware ceiling lookup, International Workers (`iw_flag`) uncapped path, prorated cap for mid-month joiners, `cap_snapshot` returned.
- `app/Services/PayrollEngine.php`: passes period + IW + worked days to `PFCalculator`; writes `payslips.pf_wage_cap_snapshot`; new `finaliseStatutoryTotals()` enforces ₹500/month admin floor and exempted-trust inspection charges (EPF 0.18% ≥ ₹8,750; EDLI 0.005% ≥ ₹1,250).
- New columns: `payslips.pf_wage_cap_snapshot`, `salary_runs.pf_admin_topup`, `salary_runs.pf_inspection_epf`, `salary_runs.pf_inspection_edli`, `companies.exempted_trust_flag`, `employees.iw_flag`.
- `statutory_slabs` + `StatutorySlab::rateAt(key, period)` for date-ranged lookups; existing `rate(key, fy)` kept for backward-compat.
- `StatutorySlabSeeder` seeds two `epf.wage_cap` rows (pre-cutover 15k, post-cutover 25k).
- `SalaryComponentSeeder` renders formulas from config at seed time.
- New `php artisan hreasy:resync-formulas [--period=YYYY-MM]` — rewrites display formulas on `salary_components` without touching compute logic.
- `payroll:recompute` / `payroll:rebuild` prompt before re-running pre-cutover periods.
- ESS payslip Blade now reads cap from config (sample) / `pf_wage_cap_snapshot` (real slips).
