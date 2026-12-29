@php
    $label = \App\Support\LeaveYear::label($leaveYear);
    $endMonth = \DateTime::createFromFormat('!m', \App\Support\LeaveYear::endMonth())->format('F');
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>PL Encashment {{ $preview ? 'Preview (Estimate)' : 'Statement' }} — {{ $company->company_name ?? '' }} — {{ $label }}</title>
    <style>
        @page { size: A4 landscape; margin: 8mm; }
        * { box-sizing: border-box; }
        body { font-family: Arial, sans-serif; font-size: 11px; margin: 0; padding: 8px; background: #f1f5f9; color: #000; }
        .actions { max-width: 1100px; margin: 0 auto 8px; display: flex; gap: 8px; justify-content: flex-end }
        .actions button { padding: 6px 14px; background: #DC2626; color: #fff; border: none; border-radius: 3px; cursor: pointer; font-size: 13px }
        .actions button.secondary { background: #64748B }
        .sheet { background: #fff; max-width: 1100px; margin: 0 auto; padding: 8mm; border: 1px solid #ccc; }
        .company { font-size: 18px; font-weight: bold; text-align: center; }
        .title { font-size: 14px; font-weight: bold; text-align: center; margin-top: 4px; }
        .meta { font-size: 11px; text-align: center; margin: 4px 0 10px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #000; padding: 4px 5px; }
        thead th { background: #f3f4f6; font-size: 10px; }
        tbody tr { page-break-inside: avoid; }
        thead { display: table-header-group; }
        .r { text-align: right; }
        tr.grp td { background: #DBEAFE; font-weight: bold; font-size: 12px; }
        tr.sub td { background: #f8fafc; font-weight: bold; }
        tfoot td { font-weight: bold; background: #f3f4f6; }
        .footer { display: flex; justify-content: space-between; margin-top: 40px; font-size: 12px; }
        @media print { body { background: #fff; padding: 0 } .actions { display: none } .sheet { border: none; max-width: 100%; padding: 0 } }
    </style>
</head>
<body>
<div class="actions">
    <button onclick="window.print()">🖨 Print / Save as PDF</button>
    <button class="secondary" onclick="window.close()">Close</button>
</div>

<div class="sheet">
    <div class="company">{{ $company->company_name ?? 'Company Name' }}</div>
    <div class="title">PL Encashment {{ $preview ? 'Preview' : 'Statement' }} — Leave Year {{ $label }}{{ $groupLabel ? ' — ' . $groupLabel : '' }}</div>
    @if($preview)
        <div style="text-align:center;margin:6px 0;padding:6px;border:2px solid #B45309;color:#B45309;font-weight:bold;font-size:13px">
            ESTIMATE — payroll not generated. Leave counted up to the last payrolled month; Basic + DA as on {{ now()->format('j-M-Y') }}; TDS 0.
        </div>
    @endif
    <div class="meta">
        Paid with {{ $endMonth }} payroll, separate from salary &nbsp;•&nbsp;
        PL above {{ config('hreasy.leave.encash.retain_days') }} days &nbsp;•&nbsp;
        Rate = (Basic + DA) ÷ {{ config('hreasy.leave.encash.divisor') }} per day
    </div>

    <table>
        <thead>
            <tr>
                <th>#</th><th>Emp ID</th><th>Name</th><th>Department</th><th>Designation</th>
                <th class="r">PL Balance</th><th class="r">Retained</th><th class="r">Encashed</th>
                <th class="r">Basic + DA</th><th class="r">Per Day</th><th class="r">Amount</th>
                <th class="r">TDS</th><th class="r">Net</th><th>Signature</th>
            </tr>
        </thead>
        <tbody>
            @forelse($grouped as $gname => $grows)
                <tr class="grp"><td colspan="14">{{ $gname }} ({{ $grows->count() }} employees)</td></tr>
                @foreach($grows as $i => $r)
                    <tr>
                        <td>{{ $i + 1 }}</td>
                        <td>{{ $r->emp_id }}</td>
                        <td>{{ $r->emp->full_name ?? '' }}</td>
                        <td>{{ $r->emp->department->dept_name ?? '' }}</td>
                        <td>{{ $r->emp->designation->designation_name ?? '' }}</td>
                        <td class="r">{{ number_format($r->balance_days, 2) }}</td>
                        <td class="r">{{ number_format(min($r->balance_days, $r->retain_days), 2) }}</td>
                        <td class="r">{{ number_format($r->encash_days, 2) }}</td>
                        <td class="r">{{ number_format($r->monthly_basic + $r->monthly_da, 2) }}</td>
                        <td class="r">{{ number_format($r->per_day_rate, 2) }}</td>
                        <td class="r">{{ number_format($r->amount, 2) }}</td>
                        <td class="r">{{ number_format($r->tds, 2) }}</td>
                        <td class="r">{{ number_format($r->net_amount, 2) }}</td>
                        <td style="width:80px"></td>
                    </tr>
                @endforeach
                <tr class="sub">
                    <td colspan="7">Subtotal — {{ $gname }}</td>
                    <td class="r">{{ number_format($grows->sum('encash_days'), 2) }}</td>
                    <td colspan="2"></td>
                    <td class="r">{{ number_format($grows->sum('amount'), 2) }}</td>
                    <td class="r">{{ number_format($grows->sum('tds'), 2) }}</td>
                    <td class="r">{{ number_format($grows->sum('net_amount'), 2) }}</td>
                    <td></td>
                </tr>
            @empty
                <tr><td colspan="14" style="text-align:center;padding:16px">No encashment for leave year {{ $label }}{{ $groupLabel ? ' in ' . $groupLabel : '' }}.</td></tr>
            @endforelse
        </tbody>
        @if($rows->isNotEmpty())
            <tfoot>
                <tr>
                    <td colspan="7">Grand Total ({{ $rows->count() }} employees, {{ $grouped->count() }} groups)</td>
                    <td class="r">{{ number_format($rows->sum('encash_days'), 2) }}</td>
                    <td colspan="2"></td>
                    <td class="r">{{ number_format($rows->sum('amount'), 2) }}</td>
                    <td class="r">{{ number_format($rows->sum('tds'), 2) }}</td>
                    <td class="r">{{ number_format($rows->sum('net_amount'), 2) }}</td>
                    <td></td>
                </tr>
            </tfoot>
        @endif
    </table>

    <div class="footer">
        <div>Prepared By: ____________________</div>
        <div>Checked By: ____________________</div>
        <div>Authorized Signatory: ____________________</div>
    </div>
</div>

<script>
    window.addEventListener('load', () => setTimeout(() => window.print(), 500));
</script>
</body>
</html>
