<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Hreasy by WebSenor — Model for table: leave_encashments (year-end PL payout)
 */
class LeaveEncashment extends Model
{
    protected $table = 'leave_encashments';
    protected $primaryKey = 'encashment_id';

    protected $guarded = [];

    protected $casts = [
        'balance_days'  => 'decimal:2',
        'retain_days'   => 'decimal:2',
        'encash_days'   => 'decimal:2',
        'monthly_basic' => 'decimal:2',
        'monthly_da'    => 'decimal:2',
        'per_day_rate'  => 'decimal:4',
        'amount'        => 'decimal:2',
        'tds'           => 'decimal:2',
        'net_amount'    => 'decimal:2',
    ];

    public function emp(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'emp_id');
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(SalaryRun::class, 'run_id');
    }
}
