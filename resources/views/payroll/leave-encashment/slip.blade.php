@php
    $emp = $enc->emp;
    $basicDa = (float) $enc->monthly_basic + (float) $enc->monthly_da;
    $monthName = \DateTime::createFromFormat('!m', $enc->period_month)->format('F');
    $row = fn ($l, $v) => "<tr><td style=\"padding:4px 8px;border:1px solid #000;font-weight:bold;width:55%\">{$l}</td><td style=\"padding:4px 8px;border:1px solid #000;text-align:right\">{$v}</td></tr>";
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>PL Encashment — {{ $emp->full_name ?? $enc->emp_id }} — {{ \App\Support\LeaveYear::label($enc->leave_year) }}</title>
    <style>
        * { box-sizing: border-box }
        body { font-family: Arial, sans-serif; margin: 0; padding: 20px; background: #f1f5f9; }
        .card { background:#fff; max-width:700px; margin:0 auto; border:3px solid #000; }
        .actions { max-width:700px; margin:0 auto 12px; display:flex; gap:8px; justify-content:flex-end }
        .actions button { padding:8px 16px; background:#0EA5E9; color:#fff; border:none; border-radius:4px; cursor:pointer; font-size:13px }
        .actions button.secondary { background:#64748B }
        table { width:100%; border-collapse:collapse; font-size:12px }
        @media print { body { background:#fff; padding:0 } .actions { display:none } }
    </style>
</head>
<body>
    <div class="actions">
        <button onclick="window.print()">🖨 Print / Save as PDF</button>
        <button class="secondary" onclick="window.close()">Close</button>
    </div>

    <div class="card">
        <div style="text-align:center;padding:8px;font-size:18px;font-weight:bold">{{ $company->company_name ?? 'Company Name' }}</div>
        <div style="text-align:center;padding:4px 8px 8px;font-size:13px;font-weight:bold;border-bottom:1px solid #000">
            PL Encashment Slip — Leave Year {{ \App\Support\LeaveYear::label($enc->leave_year) }} (paid with {{ $monthName }} {{ $enc->period_year }})
        </div>

        <table style="margin:0">
            <tr>
                <td style="padding:6px 10px;width:50%;vertical-align:top">
                    <div><b>EMCode:</b> {{ $enc->emp_id }}</div>
                    <div><b>Name:</b> {{ $emp->full_name ?? '' }}</div>
                    <div><b>Designation:</b> {{ $emp->designation->designation_name ?? '' }}</div>
                    <div><b>Department:</b> {{ $emp->department->dept_name ?? '' }}</div>
                </td>
                <td style="padding:6px 10px;vertical-align:top">
                    <div><b>Bank:</b> {{ $emp->bank->bank_name ?? '' }}</div>
                    <div><b>A/c No:</b> {{ $emp->bank_account_no ?? "" }}</div>
                    <div><b>Category:</b> {{ $emp->employee_type ?? '' }}</div>
                </td>
            </tr>
        </table>

        <table>
            {!! $row('PL balance at year end (days)', number_format($enc->balance_days, 2)) !!}
            {!! $row('Retained / carried forward (days)', number_format(min($enc->balance_days, $enc->retain_days), 2)) !!}
            {!! $row('Encashed (days)', number_format($enc->encash_days, 2)) !!}
            {!! $row('Monthly Basic', number_format($enc->monthly_basic, 2)) !!}
            {!! $row('Monthly DA', number_format($enc->monthly_da, 2)) !!}
            {!! $row('Per-day rate = (Basic + DA) ÷ ' . $enc->divisor, number_format($basicDa / max(1, $enc->divisor), 2)) !!}
            {!! $row('Encashment amount', number_format($enc->amount, 2)) !!}
            {!! $row('TDS', number_format($enc->tds, 2)) !!}
            <tr><td style="padding:6px 8px;border:1px solid #000;font-weight:bold;font-size:14px">Net payable</td>
                <td style="padding:6px 8px;border:1px solid #000;text-align:right;font-weight:bold;font-size:14px">&#8377;{{ number_format($enc->net_amount, 2) }}</td></tr>
        </table>

        <div style="padding:8px 10px;font-size:10px;color:#333">
            Leave encashment during service is taxable salary u/s 17(1); not PF/ESI wages. This slip is separate from the {{ $monthName }} salary slip.
        </div>
    </div>
</body>
</html>
