@extends('layouts.app')
@section('title', 'PL Encashment')

@section('content')
<div class="p-4">
    <div class="text-xs text-slate-500 mb-2">Payroll / <span class="text-slate-900 font-semibold">PL Encashment</span></div>

    <div class="flex items-center justify-between mb-3 flex-wrap gap-2">
        <div>
            <h1 class="text-xl font-bold">PL Encashment {{ $preview ? 'Preview' : 'Statement' }} <span class="text-sm font-normal text-slate-500">— Leave Year {{ \App\Support\LeaveYear::label($leaveYear) }}</span></h1>
            <div class="text-xs text-slate-500 mt-1">
                PL above {{ config('hreasy.leave.encash.retain_days') }} days is paid at (monthly Basic + DA) ÷ {{ config('hreasy.leave.encash.divisor') }} per day.
                Generated with the {{ \DateTime::createFromFormat('!m', \App\Support\LeaveYear::endMonth())->format('F') }} payroll; paid separately from salary.
            </div>
        </div>
        <div class="flex gap-2 items-end">
            <form method="GET" class="flex gap-2 items-end">
                <select name="leave_year" class="border border-[var(--line)] rounded p-2 text-sm">
                    @foreach(range(\App\Support\LeaveYear::current() - 2, \App\Support\LeaveYear::current()) as $y)
                        <option value="{{ $y }}" @selected($y == $leaveYear)>{{ \App\Support\LeaveYear::label($y) }}</option>
                    @endforeach
                </select>
                <select name="salary_group_id" class="border border-[var(--line)] rounded p-2 text-sm" style="min-width:200px">
                    <option value="">All Salary Groups</option>
                    @foreach($salaryGroups as $gid => $gname)
                        <option value="{{ $gid }}" @selected($gid == $salaryGroupId)>{{ $gname }}</option>
                    @endforeach
                </select>
                <input type="hidden" name="mode" value="{{ $preview ? 'preview' : 'final' }}">
                <button class="tb-btn">Show</button>
            </form>
            <a href="{{ route('payroll.leave-encashment.index', ['leave_year' => $leaveYear, 'salary_group_id' => $salaryGroupId, 'mode' => $preview ? 'preview' : null, 'format' => 'csv']) }}" class="tb-btn primary" style="background:#16A34A;border-color:#15803D">⬇ CSV</a>
            <a href="{{ route('payroll.leave-encashment.index', ['leave_year' => $leaveYear, 'salary_group_id' => $salaryGroupId, 'mode' => $preview ? 'preview' : null, 'format' => 'pdf']) }}" target="_blank" class="tb-btn primary" style="background:#DC2626;border-color:#B91C1C">⬇ Export PDF</a>
        </div>
    </div>

    {{-- Final = rows made by the year-end payroll. Preview = estimate now, nothing saved. --}}
    <div class="flex gap-1 mb-3 text-sm">
        <a href="{{ route('payroll.leave-encashment.index', ['leave_year' => $leaveYear, 'salary_group_id' => $salaryGroupId]) }}"
           class="px-3 py-1.5 rounded border {{ $preview ? 'border-[var(--line)] text-slate-600' : 'bg-[var(--brand)] text-white border-[var(--brand)]' }}">Final (from payroll)</a>
        <a href="{{ route('payroll.leave-encashment.index', ['leave_year' => $leaveYear, 'salary_group_id' => $salaryGroupId, 'mode' => 'preview']) }}"
           class="px-3 py-1.5 rounded border {{ $preview ? 'bg-amber-500 text-white border-amber-500' : 'border-[var(--line)] text-slate-600' }}">Preview (estimate, no payroll)</a>
    </div>

    @if($preview)
        <div class="mb-3 rounded-lg bg-amber-50 border border-amber-300 px-3 py-2 text-sm text-amber-900">
            <strong>ESTIMATE — payroll not generated.</strong> Nothing is saved.
            PL balance counts only leave of months already payrolled; Basic + DA as on {{ now()->format('j-M-Y') }}; TDS shown as 0.
            Final amounts come from the {{ \DateTime::createFromFormat('!m', \App\Support\LeaveYear::endMonth())->format('F') }} payroll.
        </div>
    @endif

    @if(session('status'))
        <div class="mb-3 rounded-lg bg-green-50 border border-green-200 px-3 py-2 text-sm text-green-800">{{ session('status') }}</div>
    @endif
    @if($errors->any())
        <div class="mb-3 rounded-lg bg-red-50 border border-red-200 px-3 py-2 text-sm text-red-800">{{ $errors->first() }}</div>
    @endif

    <div class="card p-0 overflow-x-auto">
        <table class="w-full text-sm">
            <thead class="bg-slate-50 text-[11px] uppercase text-slate-500">
                <tr>
                    <th class="text-left p-2">Emp ID</th>
                    <th class="text-left p-2">Name</th>
                    <th class="text-left p-2">Department</th>
                    <th class="text-right p-2">PL Balance</th>
                    <th class="text-right p-2">Retained</th>
                    <th class="text-right p-2">Encashed</th>
                    <th class="text-right p-2">Basic + DA</th>
                    <th class="text-right p-2">Per Day</th>
                    <th class="text-right p-2">Amount</th>
                    <th class="text-right p-2">TDS</th>
                    <th class="text-right p-2">Net</th>
                    <th class="p-2"></th>
                </tr>
            </thead>
            <tbody>
                @forelse($grouped as $gname => $grows)
                    <tr class="border-t border-[var(--line)] bg-blue-50">
                        <td class="p-2 font-bold text-blue-900" colspan="12">{{ $gname }} <span class="font-normal text-xs text-slate-500">({{ $grows->count() }} employees)</span></td>
                    </tr>
                    @foreach($grows as $r)
                    <tr class="border-t border-[var(--line)]">
                        <td class="p-2">{{ $r->emp_id }}</td>
                        <td class="p-2">{{ $r->emp->full_name ?? '' }}</td>
                        <td class="p-2">{{ $r->emp->department->dept_name ?? '' }}</td>
                        <td class="p-2 text-right">{{ number_format($r->balance_days, 2) }}</td>
                        <td class="p-2 text-right">{{ number_format(min($r->balance_days, $r->retain_days), 2) }}</td>
                        <td class="p-2 text-right font-semibold">{{ number_format($r->encash_days, 2) }}</td>
                        <td class="p-2 text-right">{{ number_format($r->monthly_basic + $r->monthly_da, 2) }}</td>
                        <td class="p-2 text-right">{{ number_format($r->per_day_rate, 2) }}</td>
                        <td class="p-2 text-right">{{ number_format($r->amount, 2) }}</td>
                        @if($preview)
                        <td class="p-2 text-right text-slate-400">0.00</td>
                        @else
                        <td class="p-2 text-right">
                            <form method="POST" action="{{ route('payroll.leave-encashment.tds', $r->encashment_id) }}" class="flex gap-1 justify-end">
                                @csrf
                                <input type="number" name="tds" step="0.01" min="0" max="{{ $r->amount }}" value="{{ $r->tds }}"
                                       class="border border-[var(--line)] rounded px-1 py-0.5 text-right text-sm" style="width:90px">
                                <button class="tb-btn" title="Save TDS">✓</button>
                            </form>
                        </td>
                        @endif
                        <td class="p-2 text-right font-semibold">{{ number_format($r->net_amount, 2) }}</td>
                        <td class="p-2">@unless($preview)<a href="{{ route('payroll.leave-encashment.slip', $r->encashment_id) }}" target="_blank" class="text-[var(--brand)] hover:underline">Slip</a>@endunless</td>
                    </tr>
                    @endforeach
                    <tr class="border-t border-[var(--line)] bg-slate-50 font-semibold text-slate-700">
                        <td class="p-2" colspan="5">Subtotal — {{ $gname }}</td>
                        <td class="p-2 text-right">{{ number_format($grows->sum('encash_days'), 2) }}</td>
                        <td class="p-2" colspan="2"></td>
                        <td class="p-2 text-right">{{ number_format($grows->sum('amount'), 2) }}</td>
                        <td class="p-2 text-right">{{ number_format($grows->sum('tds'), 2) }}</td>
                        <td class="p-2 text-right">{{ number_format($grows->sum('net_amount'), 2) }}</td>
                        <td></td>
                    </tr>
                @empty
                    <tr><td colspan="12" class="p-6 text-center text-slate-500">
                        @if($preview)
                        No employee has PL above {{ config('hreasy.leave.encash.retain_days') }} days in leave year {{ \App\Support\LeaveYear::label($leaveYear) }}{{ $groupLabel ? ' in ' . $groupLabel : '' }}.
                        @else
                        No encashment for leave year {{ \App\Support\LeaveYear::label($leaveYear) }}{{ $groupLabel ? ' in ' . $groupLabel : '' }}.
                        Use <em>Preview</em> to see an estimate before payroll. It is generated when the {{ \DateTime::createFromFormat('!m', \App\Support\LeaveYear::endMonth())->format('F') }} payroll runs.
                        @endif
                    </td></tr>
                @endforelse
            </tbody>
            @if($rows->isNotEmpty())
                <tfoot class="bg-slate-50 font-semibold">
                    <tr class="border-t border-[var(--line)]">
                        <td class="p-2" colspan="5">Grand Total ({{ $rows->count() }} employees, {{ $grouped->count() }} groups)</td>
                        <td class="p-2 text-right">{{ number_format($rows->sum('encash_days'), 2) }}</td>
                        <td class="p-2" colspan="2"></td>
                        <td class="p-2 text-right">{{ number_format($rows->sum('amount'), 2) }}</td>
                        <td class="p-2 text-right">{{ number_format($rows->sum('tds'), 2) }}</td>
                        <td class="p-2 text-right">{{ number_format($rows->sum('net_amount'), 2) }}</td>
                        <td></td>
                    </tr>
                </tfoot>
            @endif
        </table>
    </div>
</div>
@endsection
