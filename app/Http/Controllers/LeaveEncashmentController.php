<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\LeaveEncashment;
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
        $companyId = (int) session('active_company_id');
        $leaveYear = (int) $req->input('leave_year', LeaveYear::current());

        $rows = LeaveEncashment::with('emp.department', 'emp.designation')
            ->where('company_id', $companyId)
            ->where('leave_year', $leaveYear)
            ->orderBy('emp_id')
            ->get();

        if ($req->input('format') === 'csv') {
            return $this->csv($rows, $leaveYear);
        }

        $company = Company::find($companyId);

        if ($req->input('format') === 'pdf') {
            return view('payroll.leave-encashment.pdf', compact('rows', 'leaveYear', 'company'));
        }

        return view('payroll.leave-encashment.index', compact('rows', 'leaveYear', 'company'));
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

    protected function csv($rows, int $leaveYear)
    {
        $headers = ['Emp ID', 'Name', 'Department', 'PL Balance', 'Retained', 'Encashed Days',
            'Monthly Basic', 'Monthly DA', 'Divisor', 'Per Day', 'Amount', 'TDS', 'Net'];

        return response()->streamDownload(function () use ($rows, $headers) {
            $h = fopen('php://output', 'w');
            fwrite($h, "\xEF\xBB\xBF");
            fputcsv($h, $headers);
            foreach ($rows as $r) {
                fputcsv($h, [
                    $r->emp_id, $r->emp->full_name ?? '', $r->emp->department->dept_name ?? '',
                    $r->balance_days, $r->retain_days, $r->encash_days,
                    $r->monthly_basic, $r->monthly_da, $r->divisor, $r->per_day_rate,
                    $r->amount, $r->tds, $r->net_amount,
                ]);
            }
            fclose($h);
        }, "pl-encashment-{$leaveYear}.csv", ['Content-Type' => 'text/csv']);
    }
}
