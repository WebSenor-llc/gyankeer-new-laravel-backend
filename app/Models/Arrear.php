<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Hreasy by WebSenor — Model for table: arrears
 */
class Arrear extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'arrears';
    protected $primaryKey = 'arrear_id';
    public $incrementing = true;
    protected $keyType = 'int';

    protected $guarded = [];

    protected $casts = [
        'created_at'           => 'datetime',
        'posting_period_year'  => 'integer',
        'posting_period_month' => 'integer',
        'total_arrear'         => 'decimal:2',
        'old_gross'            => 'decimal:2',
        'new_gross'            => 'decimal:2',
        'pf_wage_flag'         => 'boolean',
        'esi_wage_flag'        => 'boolean',
    ];

    protected $attributes = [
        'pf_wage_flag'  => true,
        'esi_wage_flag' => true,
        'status'        => 'Pending',
    ];

    /** Payable arrears of an employee posted to a salary period. */
    public function scopeForPosting($query, int $empId, int $year, int $month)
    {
        return $query->where('emp_id', $empId)
            ->where('posting_period_year', (string) $year)
            ->where('posting_period_month', (string) $month)
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'Cancelled'));
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function emp(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'emp_id');
    }

    public function approver_emp(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'approver_emp_id');
    }
}
