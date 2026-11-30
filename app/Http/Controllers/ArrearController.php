<?php

namespace App\Http\Controllers;

use App\Models\Arrear;
use App\Models\Employee;
use App\Models\SalaryRun;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ArrearController extends CrudController
{
    protected string $modelClass = Arrear::class;
    protected string $title      = 'Arrears';
    protected string $singular   = 'Arrear';
    protected string $routeBase  = 'arrears';

    protected array $listColumns = [
        'employee_name'           => 'Employee',
        'arrear_type'             => 'Type',
        'posting_period_year'     => 'Posting Year',
        'posting_period_month'    => 'Posting Month',
        'total_arrear'            => 'Total (₹)',
        'pf_wage_flag'            => 'PF',
        'esi_wage_flag'           => 'ESI',
        'status'                  => 'Status',
    ];

    protected array $searchable = ['employee_name', 'arrear_type'];
    protected ?string $companyScope = 'company_id';

    /** Employee on the record being edited — kept selectable even if now inactive. */
    protected ?int $editingEmpId = null;

    protected function companyId(): int
    {
        return (int) app('active_company_id');
    }

    protected function fields(): array
    {
        $employees = Employee::where('company_id', $this->companyId())
            ->where(fn ($q) => $q->where('active_flag', true)
                ->when($this->editingEmpId, fn ($w) => $w->orWhere('emp_id', $this->editingEmpId)))
            ->orderBy('full_name')
            ->get(['emp_id', 'full_name'])
            ->mapWithKeys(fn ($e) => [$e->emp_id => "{$e->full_name} ({$e->emp_id})"])
            ->all();

        return [
            ['name' => 'emp_id',                'label' => 'Employee', 'type' => 'select', 'options' => $employees, 'required' => true, 'searchable' => true],
            ['name' => 'arrear_type',           'label' => 'Arrear Type', 'type' => 'select', 'options' => [
                'Salary Revision' => 'Salary Revision',
                'Promotion'       => 'Promotion',
                'DA Revision'     => 'DA Revision',
                'Wage Settlement' => 'Wage Settlement',
                'Bonus Arrear'    => 'Bonus Arrear',
                'Other'           => 'Other',
            ]],
            ['name' => 'total_arrear',          'label' => 'Total Arrear (₹)', 'type' => 'number', 'step' => '0.01', 'required' => true,
             'help' => 'Paid in full — not prorated by attendance.'],
            ['name' => 'posting_period_year',   'label' => 'Posting Year',  'type' => 'number', 'required' => true],
            ['name' => 'posting_period_month',  'label' => 'Posting Month', 'type' => 'number', 'required' => true,
             'help' => '1-12. Salary month in which the arrear is PAID.'],
            ['name' => 'from_period_year',      'label' => 'From Year',  'type' => 'number', 'help' => 'Pending period (reference)'],
            ['name' => 'from_period_month',     'label' => 'From Month', 'type' => 'number', 'help' => '1-12'],
            ['name' => 'to_period_year',        'label' => 'To Year',    'type' => 'number'],
            ['name' => 'to_period_month',       'label' => 'To Month',   'type' => 'number', 'help' => '1-12'],
            ['name' => 'months',                'label' => 'Total Months', 'type' => 'number'],
            ['name' => 'old_gross',             'label' => 'Old Gross (₹)', 'type' => 'number', 'step' => '0.01', 'help' => 'Reference only'],
            ['name' => 'new_gross',             'label' => 'New Gross (₹)', 'type' => 'number', 'step' => '0.01', 'help' => 'Reference only'],
            ['name' => 'pf_wage_flag',          'label' => 'Deduct PF on this arrear', 'type' => 'boolean',
             'help' => 'Untick if PF was already paid on it, or it is not wages.'],
            ['name' => 'esi_wage_flag',         'label' => 'Deduct ESI on this arrear', 'type' => 'boolean',
             'help' => 'Untick if ESI was already paid on it, or it is not wages.'],
            ['name' => 'status',                'label' => 'Status', 'type' => 'select', 'required' => true, 'options' => [
                'Pending'   => 'Pending (pay in posting month)',
                'Cancelled' => 'Cancelled (do not pay)',
            ]],
            ['name' => 'remarks',               'label' => 'Remarks', 'type' => 'textarea', 'col' => 2],
        ];
    }

    public function edit($id)
    {
        $this->editingEmpId = (int) $this->findScoped($id)->emp_id;
        return parent::edit($id);
    }

    public function store(Request $req)
    {
        $data = $this->validated($req);
        $this->assertNotPosted($data['posting_period_year'], $data['posting_period_month']);

        DB::transaction(function () use ($data) {
            $this->assertPayable($data);
            Arrear::create($data + ['company_id' => $this->companyId()]);
        });

        return $this->done('created', [[$data['posting_period_year'], $data['posting_period_month']]]);
    }

    public function update(Request $req, $id)
    {
        $rec  = $this->findScoped($id);
        $data = $this->validated($req);
        $old  = [$rec->posting_period_year, $rec->posting_period_month];
        $new  = [$data['posting_period_year'], $data['posting_period_month']];

        // Both the old and the new posting month must still be open.
        $this->assertNotPosted(...$old);
        $this->assertNotPosted(...$new);

        DB::transaction(function () use ($rec, $data) {
            $this->assertPayable($data, $rec->arrear_id);
            $rec->update($data);
        });

        return $this->done('updated', [$old, $new]);
    }

    public function destroy($id)
    {
        $rec = $this->findScoped($id);
        $old = [$rec->posting_period_year, $rec->posting_period_month];

        if ($this->postedRunExists(...$old)) {
            return redirect()->route('arrears.index')->with('status', $this->postedMessage(...$old));
        }
        $rec->delete();

        return $this->done('deleted', [$old]);
    }

    protected function findScoped($id): Arrear
    {
        return Arrear::where('company_id', $this->companyId())->findOrFail($id);
    }

    protected function validated(Request $req): array
    {
        $month = ['nullable', 'integer', 'between:1,12'];
        $year  = ['nullable', 'integer', 'between:2000,2100'];

        $req->validate([
            'emp_id'               => ['required', Rule::exists('employees', 'emp_id')
                ->where('company_id', $this->companyId())->whereNull('deleted_at')],
            'total_arrear'         => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'posting_period_year'  => ['required', 'integer', 'between:2000,2100'],
            'posting_period_month' => ['required', 'integer', 'between:1,12'],
            'from_period_year'     => $year,
            'from_period_month'    => $month,
            'to_period_year'       => $year,
            'to_period_month'      => $month,
            'months'               => ['nullable', 'integer', 'min:0'],
            'old_gross'            => ['nullable', 'numeric', 'min:0'],
            'new_gross'            => ['nullable', 'numeric', 'min:0'],
            'status'               => ['required', Rule::in(['Pending', 'Cancelled'])],
        ]);

        $data = $this->normalizeFormData($req);
        $data['posting_period_year']  = (int) $data['posting_period_year'];
        $data['posting_period_month'] = (int) $data['posting_period_month'];
        foreach (['from_period_year', 'from_period_month', 'to_period_year', 'to_period_month'] as $k) {
            $data[$k] = $data[$k] === null ? null : (int) $data[$k];   // "07" and "7" must match
        }
        $data['old_gross'] ??= 0;   // NOT NULL columns
        $data['new_gross'] ??= 0;
        $data['employee_name'] = Employee::findOrFail($data['emp_id'])->full_name;

        return $data;
    }

    /**
     * A Pending arrear must reach a payslip exactly once. Call inside a
     * transaction: the employee row lock serialises double-clicked submits.
     */
    protected function assertPayable(array $data, ?int $ignoreId = null): void
    {
        $emp = Employee::whereKey($data['emp_id'])->lockForUpdate()->firstOrFail();

        if ($data['status'] === 'Cancelled') return;

        // Same conditions under which payroll skips an employee.
        $postingStart = Carbon::create($data['posting_period_year'], $data['posting_period_month'], 1)->startOfDay();
        $reason = match (true) {
            $emp->date_of_relieving && Carbon::parse($emp->date_of_relieving)->lt($postingStart)
                => 'was relieved on ' . Carbon::parse($emp->date_of_relieving)->format('d-m-Y') . ', before the posting month',
            !$emp->active_flag => 'is inactive',
            !$emp->current_gross && !$emp->current_basic => 'has no salary configured',
            default => null,
        };
        if ($reason) {
            throw ValidationException::withMessages([
                'emp_id' => "{$emp->full_name} {$reason} — no salary slip will be generated, so this arrear would never be paid.",
            ]);
        }

        $same = collect($data)->only([
            'emp_id', 'arrear_type', 'total_arrear',
            'from_period_year', 'from_period_month', 'to_period_year', 'to_period_month',
            'posting_period_year', 'posting_period_month',
        ])->map(fn ($v, $k) => str_contains($k, 'period') && $v !== null ? (string) $v : $v)->all();

        $duplicate = Arrear::where($same)
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'Cancelled'))
            ->when($ignoreId, fn ($q) => $q->where('arrear_id', '!=', $ignoreId))
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'total_arrear' => "The same arrear is already entered for {$emp->full_name} — saving it again would pay it twice.",
            ]);
        }
    }

    protected function postedRunExists(?int $year, ?int $month): bool
    {
        return $this->runs($year, $month)->where('status', 'Posted')->exists();
    }

    protected function runs(?int $year, ?int $month)
    {
        return SalaryRun::where('company_id', $this->companyId())
            ->where('period_year', $year)
            ->where('period_month', $month);
    }

    protected function postedMessage(?int $year, ?int $month): string
    {
        return "Salary for {$month}/{$year} is already Posted — arrears for that month are locked.";
    }

    protected function assertNotPosted(?int $year, ?int $month): void
    {
        if ($this->postedRunExists($year, $month)) {
            throw ValidationException::withMessages([
                'posting_period_month' => $this->postedMessage($year, $month),
            ]);
        }
    }

    /** @param array<int, array{0:?int,1:?int}> $periods posting periods touched */
    protected function done(string $verb, array $periods)
    {
        $msg = "Arrear {$verb}.";
        foreach (array_unique($periods, SORT_REGULAR) as [$y, $m]) {
            if ($this->runs($y, $m)->exists()) {
                $msg .= " Salary for {$m}/{$y} already generated — regenerate it to apply this change.";
            }
        }
        return redirect()->route('arrears.index')->with('status', $msg);
    }
}
