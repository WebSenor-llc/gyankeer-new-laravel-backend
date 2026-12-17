<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Payroll list must drop employees who left before the period. */
class PayableInPeriodTest extends TestCase
{
    use RefreshDatabase;

    public function test_excludes_relieved_before_period_and_exited_without_date(): void
    {
        $c = Company::create(['company_name' => 'Test Co', 'active_flag' => true]);
        $mk = fn (string $name, array $x = []) => Employee::create(array_merge([
            'company_id' => $c->company_id, 'full_name' => $name, 'active_flag' => true, 'employment_status' => 'Active',
        ], $x));

        $mk('Working');
        $mk('No Status', ['employment_status' => null]);
        $mk('Left Mid Month', ['employment_status' => 'Resigned', 'date_of_relieving' => '2026-12-15']);
        $mk('Left Last Month', ['employment_status' => 'Resigned', 'date_of_relieving' => '2026-11-30']);
        $mk('Exited No Date', ['employment_status' => 'Exited']);
        $mk('Inactive', ['active_flag' => false]);

        $names = Employee::payableInPeriod(2026, 12)->orderBy('full_name')->pluck('full_name')->all();

        $this->assertSame(['Left Mid Month', 'No Status', 'Working'], $names);
    }
}
