<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\Employee;
use App\Services\LeaveYearEndService;
use App\Models\LeaveEncashment;
use App\Models\SalaryGroup;
use App\Support\LeaveYear;
use Illuminate\Http\Request;

/**
 * Year-end PL encashment — statement (register) and per-employee slip.
 * Rows are produced by LeaveYearEndService during the year-end payroll; this
 * is read-only. Kept apart from salary payslips by design.
 */
class LeaveEncashmentController extends Controller
{
    public function index(Request $req)
    {
        $companyId     = (int) session('active_company_id');
        $leaveYear     = (int) $req->input('leave_year', LeaveYear::current());
        $salaryGroupId = $req->integer('salary_group_id') ?: null;
        $preview       = $req->input('mode') === 'preview';

        $rows = ($preview
                ? $this->previewRows($companyId, $leaveYear, $salaryGroupId)
                : LeaveEncashment::with('emp.department', 'emp.designation', 'emp.salary_group')
                    ->where('company_id', $companyId)
                    ->where('leave_year', $leaveYear)
                    ->when($salaryGroupId, fn ($q) => $q->whereHas('emp', fn ($e) => $e->where('salary_group_id', $salaryGroupId)))
                    ->get())
            ->sortBy(fn ($r) => [self::groupName($r), $r->emp_id])
            ->values();

        // Salary-group wise: [group name => rows], each group gets a subtotal
        $grouped = $rows->groupBy(fn ($r) => self::groupName($r));

        if ($req->input('format') === 'csv') {
            return $this->csv($rows, $leaveYear, $preview);
        }

        $company      = Company::find($companyId);
        $salaryGroups = SalaryGroup::where('company_id', $companyId)->orderBy('salary_group_name')
            ->pluck('salary_group_name', 'salary_group_id');
        $groupLabel   = $salaryGroupId ? ($salaryGroups[$salaryGroupId] ?? null) : null;

        $view = $req->input('format') === 'pdf' ? 'payroll.leave-encashment.pdf' : 'payroll.leave-encashment.index';

        return view($view, compact('rows', 'grouped', 'leaveYear', 'company', 'salaryGroups', 'salaryGroupId', 'groupLabel', 'preview'));
    }

    /**
     * Estimate for every eligible employee, without payroll and without
     * writing anything (LeaveYearEndService::preview).
     */
    protected function previewRows(int $companyId, int $leaveYear, ?int $salaryGroupId)
    {
        $svc = app(LeaveYearEndService::class);

        return Employee::with('department', 'designation', 'salary_group')
            ->where('company_id', $companyId)
            ->where('active_flag', true)
            ->whereIn('employee_type', (array) config('hreasy.leave.employee_types', []))
            ->when($salaryGroupId, fn ($q) => $q->where('salary_group_id', $salaryGroupId))
            ->get()
            ->map(fn (Employee $e) => $svc->preview($e, $leaveYear))
            ->filter()
            ->values();
    }

    public static function groupName(LeaveEncashment $r): string
    {
        return (string) ($r->emp->salary_group->salary_group_name ?? 'No Salary Group');
    }

    public function slip(int $id)
    {
        $enc = LeaveEncashment::with('emp.department', 'emp.designation', 'emp.bank')
            ->where('company_id', (int) session('active_company_id'))
            ->findOrFail($id);
        $company = Company::find($enc->company_id);

        return view('payroll.leave-encashment.slip', compact('enc', 'company'));
    }

    /** HR enters TDS per employee; net = amount − TDS. */
    public function updateTds(Request $req, int $id)
    {
        $enc = LeaveEncashment::where('company_id', (int) session('active_company_id'))->findOrFail($id);
        $data = $req->validate(['tds' => ['required', 'numeric', 'min:0', 'max:' . $enc->amount]]);

        $tds = round((float) $data['tds'], 2);
        $enc->update(['tds' => $tds, 'net_amount' => round((float) $enc->amount - $tds, 2)]);

        return back()->with('status', "TDS saved for emp {$enc->emp_id}: ₹" . number_format($tds, 2));
    }

    protected function csv($rows, int $leaveYear, bool $preview = false)
    {
        $headers = ['Salary Group', 'Emp ID', 'Name', 'Department', 'PL Balance', 'Retained', 'Encashed Days',
            'Monthly Basic', 'Monthly DA', 'Divisor', 'Per Day', 'Amount', 'TDS', 'Net'];

        return response()->streamDownload(function () use ($rows, $headers) {
            $h = fopen('php://output', 'w');
            fwrite($h, "\xEF\xBB\xBF");
            fputcsv($h, $headers);
            foreach ($rows as $r) {
                fputcsv($h, [
                    self::groupName($r), $r->emp_id, $r->emp->full_name ?? '', $r->emp->department->dept_name ?? '',
                    $r->balance_days, $r->retain_days, $r->encash_days,
                    $r->monthly_basic, $r->monthly_da, $r->divisor, $r->per_day_rate,
                    $r->amount, $r->tds, $r->net_amount,
                ]);
            }
            fclose($h);
        }, 'pl-encashment-' . ($preview ? 'preview-' : '') . "{$leaveYear}.csv", ['Content-Type' => 'text/csv']);
    }
}
