@extends('layouts.app')
@section('title', 'PL Encashment')

@section('content')
<div class="p-4">
    <div class="text-xs text-slate-500 mb-2">Payroll / <span class="text-slate-900 font-semibold">PL Encashment</span></div>

    <div class="flex items-center justify-between mb-3 flex-wrap gap-2">
        <div>
            <h1 class="text-xl font-bold">PL Encashment Statement <span class="text-sm font-normal text-slate-500">— Leave Year {{ \App\Support\LeaveYear::label($leaveYear) }}</span></h1>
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
                <button class="tb-btn">Show</button>
            </form>
            <a href="{{ route('payroll.leave-encashment.index', ['leave_year' => $leaveYear, 'salary_group_id' => $salaryGroupId, 'format' => 'csv']) }}" class="tb-btn primary" style="background:#16A34A;border-color:#15803D">⬇ CSV</a>
            <a href="{{ route('payroll.leave-encashment.index', ['leave_year' => $leaveYear, 'salary_group_id' => $salaryGroupId, 'format' => 'pdf']) }}" target="_blank" class="tb-btn primary" style="background:#DC2626;border-color:#B91C1C">⬇ Export PDF</a>
        </div>
    </div>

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
                        <td class="p-2 text-right">
                            <form method="POST" action="{{ route('payroll.leave-encashment.tds', $r->encashment_id) }}" class="flex gap-1 justify-end">
                                @csrf
                                <input type="number" name="tds" step="0.01" min="0" max="{{ $r->amount }}" value="{{ $r->tds }}"
                                       class="border border-[var(--line)] rounded px-1 py-0.5 text-right text-sm" style="width:90px">
                                <button class="tb-btn" title="Save TDS">✓</button>
                            </form>
                        </td>
                        <td class="p-2 text-right font-semibold">{{ number_format($r->net_amount, 2) }}</td>
                        <td class="p-2"><a href="{{ route('payroll.leave-encashment.slip', $r->encashment_id) }}" target="_blank" class="text-[var(--brand)] hover:underline">Slip</a></td>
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
                        No encashment for leave year {{ \App\Support\LeaveYear::label($leaveYear) }}{{ $groupLabel ? ' in ' . $groupLabel : '' }}.
                        It is generated when the {{ \DateTime::createFromFormat('!m', \App\Support\LeaveYear::endMonth())->format('F') }} payroll runs.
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
