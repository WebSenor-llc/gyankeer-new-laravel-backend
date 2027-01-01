<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Employee;
use App\Models\LeaveApplication;
use App\Models\LeaveBalance;
use App\Models\LeaveType;
use App\Models\UserRole;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * On 1-Jan the current leave year is the new one, but December leave must be
 * checked against December's year, and January leave must not show 0 just
 * because December payroll (which opens the new year) hasn't run yet.
 */
class LeaveBalanceByDateTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private LeaveType $cl;
    private LeaveType $pl;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2027-01-01 10:00:00');

        $this->company = Company::create(['company_name' => 'Test Co', 'active_flag' => true]);
        $this->cl = LeaveType::create(['leave_code' => 'CL', 'leave_name' => 'Casual Leave', 'annual_quota' => 10, 'active_flag' => true]);
        $this->pl = LeaveType::create(['leave_code' => 'PL', 'leave_name' => 'Privilege Leave', 'annual_quota' => 20, 'active_flag' => true]);

        $this->actingAs(UserRole::create(['username' => 'hr', 'login_email' => 'hr@test.local', 'password' => bcrypt('secret')]));
        session(['active_company_id' => $this->company->company_id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function emp(string $type = 'Sub-Staff'): Employee
    {
        $e = Employee::create([
            'company_id' => $this->company->company_id, 'full_name' => 'Bheru Test',
            'employee_type' => $type, 'active_flag' => true,
        ]);
        foreach (['CL' => [4, 0], 'PL' => [50, 3]] as $code => [$open, $used]) {
            LeaveBalance::create([
                'emp_id' => $e->emp_id, 'company_id' => $e->company_id, 'fy' => 2026, 'leave_code' => $code,
                'opening_balance' => (string) $open, 'accrued_ytd' => '0', 'availed_ytd' => (string) $used,
                'encashed_ytd' => '0', 'lapsed_ytd' => '0', 'closing_balance' => (string) ($open - $used),
                'active_flag' => true,
            ]);
        }

        return $e;
    }

    private function balances(Employee $e, string $date): array
    {
        $json = $this->getJson(route('leave.balance.json', ['empId' => $e->emp_id, 'date' => $date]))->assertOk()->json();

        return [$json['label'], collect($json['balances'])->keyBy('leave_code')];
    }

    public function test_december_date_shows_december_balance(): void
    {
        [$label, $b] = $this->balances($this->emp(), '2026-12-20');

        $this->assertSame('2026', $label);
        $this->assertEquals(4, $b['CL']['available']);
        $this->assertEquals(47, $b['PL']['available']);
        $this->assertFalse($b['CL']['projected']);
    }

    public function test_january_date_before_december_payroll_shows_projected_opening(): void
    {
        [$label, $b] = $this->balances($this->emp(), '2027-01-05');

        $this->assertSame('2027', $label);
        $this->assertEquals(10, $b['CL']['available']);   // yearly quota
        $this->assertEquals(50, $b['PL']['available']);   // min(47, 30) + 20
        $this->assertTrue($b['PL']['projected']);
        $this->assertSame(0, LeaveBalance::where('fy', 2027)->count());   // nothing written
    }

    public function test_december_and_january_leave_can_be_applied_on_1_january(): void
    {
        $e = $this->emp();

        $this->post('/leave/apply', ['emp_id' => $e->emp_id, 'leave_type_id' => $this->cl->leave_type_id,
            'from_date' => '2026-12-21', 'to_date' => '2026-12-22'])->assertSessionHasNoErrors();
        $this->post('/leave/apply', ['emp_id' => $e->emp_id, 'leave_type_id' => $this->pl->leave_type_id,
            'from_date' => '2027-01-05', 'to_date' => '2027-01-06'])->assertSessionHasNoErrors();

        $this->assertSame(2, LeaveApplication::count());
    }

    public function test_december_leave_beyond_december_balance_is_refused(): void
    {
        $e = $this->emp();

        $this->post('/leave/apply', ['emp_id' => $e->emp_id, 'leave_type_id' => $this->cl->leave_type_id,
            'from_date' => '2026-12-21', 'to_date' => '2026-12-25'])->assertSessionHasErrors('leave_type_id');   // 5 > 4
    }

    public function test_december_leave_after_december_payroll_uses_balance_before_lapse_and_encash(): void
    {
        $e = $this->emp();
        $run = \App\Models\SalaryRun::create(['run_code' => 'T-12', 'company_id' => $this->company->company_id,
            'period_year' => 2026, 'period_month' => 12, 'status' => 'Draft']);
        app(\App\Services\LeaveYearEndService::class)->processEmployee($e, $run);   // CL 4 lapsed, PL 17 encashed

        [, $b] = $this->balances($e, '2026-12-28');
        $this->assertEquals(4, $b['CL']['available']);
        $this->assertEquals(47, $b['PL']['available']);

        $this->post('/leave/apply', ['emp_id' => $e->emp_id, 'leave_type_id' => $this->cl->leave_type_id,
            'from_date' => '2026-12-28', 'to_date' => '2026-12-29'])->assertSessionHasNoErrors();
    }

    public function test_worker_gets_no_projected_year(): void
    {
        [, $b] = $this->balances($this->emp('Worker'), '2027-01-05');

        $this->assertEquals(0, $b['CL']['available'] ?? 0);
        $this->assertEquals(0, $b['PL']['available'] ?? 0);
    }
}
