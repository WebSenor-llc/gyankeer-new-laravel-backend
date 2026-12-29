<?php

namespace Tests\Feature;

use App\Http\Controllers\EmployeeController;
use App\Models\Company;
use App\Models\Employee;
use App\Models\LeaveBalance;
use App\Models\LeaveEncashment;
use App\Models\LeaveType;
use App\Models\SalaryRun;
use App\Services\LeaveYearEndService;
use App\Support\LeaveYear;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * HR rule: at December payroll, PL above 30 is paid at (Basic+DA)/30 per day on
 * a separate slip; 30 carries forward and Jan adds 20. CL/SL lapse to 0.
 * Staff / Sub-Staff only.
 */
class LeaveYearEndTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['company_name' => 'Test Co', 'active_flag' => true]);
        LeaveType::create(['leave_code' => 'PL', 'leave_name' => 'Privilege Leave', 'annual_quota' => 20, 'active_flag' => true]);
        LeaveType::create(['leave_code' => 'CL', 'leave_name' => 'Casual Leave', 'annual_quota' => 10, 'active_flag' => true]);
        LeaveType::create(['leave_code' => 'SL', 'leave_name' => 'Sick Leave', 'annual_quota' => 12, 'active_flag' => true]);
    }

    private function emp(string $type = 'Staff', array $extra = []): Employee
    {
        return Employee::create(array_merge([
            'company_id'    => $this->company->company_id,
            'full_name'     => 'Test Employee',
            'employee_type' => $type,
            'current_basic' => 26000,
            'current_da'    => 4000,
            'active_flag'   => true,
        ], $extra));
    }

    private function bal(Employee $e, string $code, float $opening, float $availed = 0, int $fy = 2026): LeaveBalance
    {
        return LeaveBalance::create([
            'emp_id' => $e->emp_id, 'company_id' => $e->company_id, 'fy' => $fy, 'leave_code' => $code,
            'opening_balance' => (string) $opening, 'accrued_ytd' => '0', 'availed_ytd' => (string) $availed,
            'encashed_ytd' => '0', 'lapsed_ytd' => '0', 'closing_balance' => (string) ($opening - $availed),
            'active_flag' => true,
        ]);
    }

    private function salaryRun(int $month = 12): SalaryRun
    {
        return SalaryRun::create([
            'run_code' => "T-{$month}", 'company_id' => $this->company->company_id,
            'period_year' => 2026, 'period_month' => $month, 'status' => 'Draft',
        ]);
    }

    private function row(Employee $e, string $code, int $fy): ?LeaveBalance
    {
        return LeaveBalance::where('emp_id', $e->emp_id)->where('leave_code', $code)->where('fy', $fy)->first();
    }

    public function test_leave_year_is_calendar_by_default(): void
    {
        $this->assertSame(2026, LeaveYear::forPeriod(2026, 1));
        $this->assertSame(2026, LeaveYear::forPeriod(2026, 12));
        $this->assertSame(12, LeaveYear::endMonth());
        [$from, $to] = LeaveYear::window(2026);
        $this->assertSame('2026-01-01', $from->toDateString());
        $this->assertSame('2026-12-31', $to->toDateString());
    }

    public function test_50_pl_encashes_20_keeps_30_and_opens_next_year_at_50(): void
    {
        $e = $this->emp();
        $this->bal($e, 'PL', 50);
        $this->bal($e, 'CL', 8.5, 8);

        $enc = app(LeaveYearEndService::class)->processEmployee($e, $this->salaryRun());

        $this->assertEquals(20, (float) $enc->encash_days);
        $this->assertEquals(20000.00, (float) $enc->amount);          // 30000/30 × 20
        $this->assertEquals(20000.00, (float) $enc->net_amount);
        $this->assertEquals(30, (float) $this->row($e, 'PL', 2026)->closing_balance);
        $this->assertEquals(20, (float) $this->row($e, 'PL', 2026)->encashed_ytd);
        $this->assertEquals(50, (float) $this->row($e, 'PL', 2027)->opening_balance);

        $this->assertEquals(0.5, (float) $this->row($e, 'CL', 2026)->lapsed_ytd);
        $this->assertEquals(0, (float) $this->row($e, 'CL', 2026)->closing_balance);
        $this->assertEquals(10, (float) $this->row($e, 'CL', 2027)->opening_balance);
    }

    public function test_35_pl_encashes_only_5(): void
    {
        $e = $this->emp('Sub-Staff');
        $this->bal($e, 'PL', 40, 5);

        $enc = app(LeaveYearEndService::class)->processEmployee($e, $this->salaryRun());

        $this->assertEquals(5, (float) $enc->encash_days);
        $this->assertEquals(5000.00, (float) $enc->amount);
        $this->assertEquals(50, (float) $this->row($e, 'PL', 2027)->opening_balance);
    }

    public function test_30_or_less_pays_nothing_and_carries_all(): void
    {
        $e = $this->emp();
        $this->bal($e, 'PL', 12);

        $this->assertNull(app(LeaveYearEndService::class)->processEmployee($e, $this->salaryRun()));
        $this->assertSame(0, LeaveEncashment::count());
        $this->assertEquals(32, (float) $this->row($e, 'PL', 2027)->opening_balance);
    }

    public function test_rerun_is_idempotent(): void
    {
        $e = $this->emp();
        $this->bal($e, 'PL', 50);
        $svc = app(LeaveYearEndService::class);
        $run = $this->salaryRun();

        $svc->processEmployee($e, $run);
        $svc->processEmployee($e, $run);

        $this->assertSame(1, LeaveEncashment::count());
        $this->assertEquals(30, (float) $this->row($e, 'PL', 2026)->closing_balance);
        $this->assertEquals(50, (float) $this->row($e, 'PL', 2027)->opening_balance);
    }

    public function test_hr_entered_tds_survives_recompute_and_reduces_net(): void
    {
        $e = $this->emp();
        $this->bal($e, 'PL', 50);
        $svc = app(LeaveYearEndService::class);
        $run = $this->salaryRun();
        $enc = $svc->processEmployee($e, $run);

        $this->actingAs(\App\Models\UserRole::create([
            'username' => 'hr', 'login_email' => 'hr@test.local', 'password' => bcrypt('secret'),
        ]));
        session(['active_company_id' => $this->company->company_id]);

        $this->post(route('payroll.leave-encashment.tds', $enc->encashment_id), ['tds' => 2000])
            ->assertSessionHasNoErrors();
        $this->post(route('payroll.leave-encashment.tds', $enc->encashment_id), ['tds' => 99999])
            ->assertSessionHasErrors('tds');

        $this->get(route('payroll.leave-encashment.index', ['leave_year' => 2026, 'format' => 'pdf']))
            ->assertOk()->assertSee('PL Encashment Statement')->assertSee('Test Employee')->assertSee('18,000.00');

        $svc->processEmployee($e, $run);   // Dec payroll recomputed
        $enc->refresh();
        $this->assertEquals(2000, (float) $enc->tds);
        $this->assertEquals(18000, (float) $enc->net_amount);
    }

    public function test_statement_and_pdf_are_salary_group_wise_with_filter(): void
    {
        $staff = \App\Models\SalaryGroup::create(['salary_group_name' => 'Staff Group', 'company_id' => $this->company->company_id]);
        $sub   = \App\Models\SalaryGroup::create(['salary_group_name' => 'Sub Staff Group', 'company_id' => $this->company->company_id]);
        $svc = app(LeaveYearEndService::class);
        $run = $this->salaryRun();
        foreach ([[$staff, 'Alpha One', 50], [$staff, 'Alpha Two', 40], [$sub, 'Beta One', 45]] as [$g, $name, $pl]) {
            $e = $this->emp('Staff', ['full_name' => $name, 'salary_group_id' => $g->salary_group_id]);
            $this->bal($e, 'PL', $pl);
            $svc->processEmployee($e, $run);
        }

        $this->actingAs(\App\Models\UserRole::create([
            'username' => 'hr', 'login_email' => 'hr@test.local', 'password' => bcrypt('secret'),
        ]));
        session(['active_company_id' => $this->company->company_id]);

        foreach (['html' => null, 'pdf' => 'pdf'] as $fmt) {
            $this->get(route('payroll.leave-encashment.index', ['leave_year' => 2026, 'format' => $fmt]))
                ->assertOk()
                ->assertSeeInOrder(['Staff Group', 'Alpha One', 'Alpha Two', 'Subtotal — Staff Group', '30,000.00',
                                    'Sub Staff Group', 'Beta One', 'Subtotal — Sub Staff Group', '15,000.00',
                                    'Grand Total', '45,000.00']);
        }

        $this->get(route('payroll.leave-encashment.index', ['leave_year' => 2026, 'format' => 'pdf', 'salary_group_id' => $sub->salary_group_id]))
            ->assertOk()->assertSee('Beta One')->assertDontSee('Alpha One');
    }

    public function test_leave_balances_page_and_csv_show_encashed_and_lapsed(): void
    {
        $e = $this->emp('Staff', ['full_name' => 'Gamma One']);
        $this->bal($e, 'PL', 50, 4);
        $this->bal($e, 'CL', 9, 6.5);
        app(LeaveYearEndService::class)->processEmployee($e, $this->salaryRun());

        $this->actingAs(\App\Models\UserRole::create([
            'username' => 'hr', 'login_email' => 'hr@test.local', 'password' => bcrypt('secret'),
        ]));
        session(['active_company_id' => $this->company->company_id]);

        // CL 9 − 6.5 = 2.5 lapsed → 0; PL 50 − 4 = 46 → 16 encashed → 30
        $this->get(route('leaves.balances', ['fy' => 2026]))
            ->assertOk()->assertSee('Encashed')->assertSee('Lapsed')
            ->assertSeeInOrder(['Gamma One', '9', '6.5', '2.5', '0', '50', '4', '16', '30']);

        $csv = $this->get(route('leaves.balances', ['fy' => 2026, 'format' => 'csv']))->assertOk()->streamedContent();
        $this->assertStringContainsString('"CL Availed","CL Lapsed","CL Closing","PL Opening","PL Availed","PL Encashed","PL Closing"', $csv);
        $this->assertMatchesRegularExpression('/Gamma One.*,9,6\.5,2\.5,0,50,4,16,30,/', $csv);
    }

    public function test_preview_estimates_without_payroll_and_saves_nothing(): void
    {
        $staff  = $this->emp('Staff', ['full_name' => 'Delta One']);
        $this->bal($staff, 'PL', 50, 4);             // 46 ledgered → 16 over 30
        $this->bal($staff, 'CL', 10, 2);
        $low    = $this->emp('Sub-Staff', ['full_name' => 'Delta Low']);
        $this->bal($low, 'PL', 25);                  // ≤30 → not listed
        $worker = $this->emp('Worker', ['full_name' => 'Delta Worker']);
        $this->bal($worker, 'PL', 60);               // not Staff/Sub-Staff

        $row = app(LeaveYearEndService::class)->preview($staff, 2026, \Carbon\Carbon::parse('2026-06-15'));
        $this->assertFalse($row->exists);
        $this->assertEquals(46, (float) $row->balance_days);
        $this->assertEquals(16, (float) $row->encash_days);
        $this->assertEquals(16000.00, (float) $row->amount);      // 30000/30 × 16
        $this->assertEquals(0, (float) $row->tds);

        $this->actingAs(\App\Models\UserRole::create([
            'username' => 'hr', 'login_email' => 'hr@test.local', 'password' => bcrypt('secret'),
        ]));
        session(['active_company_id' => $this->company->company_id]);

        foreach ([null, 'pdf'] as $fmt) {
            $this->get(route('payroll.leave-encashment.index', ['leave_year' => 2026, 'mode' => 'preview', 'format' => $fmt]))
                ->assertOk()->assertSee('ESTIMATE')->assertSee('Delta One')->assertSee('16,000.00')
                ->assertDontSee('Delta Low')->assertDontSee('Delta Worker');
        }
        $this->get(route('payroll.leave-encashment.index', ['leave_year' => 2026]))
            ->assertOk()->assertDontSee('Delta One');               // Final tab: no payroll yet

        $this->assertSame(0, LeaveEncashment::count());
        $pl = $this->row($staff, 'PL', 2026);
        $this->assertEquals(0, (float) $pl->encashed_ytd);
        $this->assertEquals(46, (float) $pl->closing_balance);
        $this->assertEquals(0, (float) $this->row($staff, 'CL', 2026)->lapsed_ytd);
        $this->assertNull($this->row($staff, 'PL', 2027));
    }

    public function test_preview_matches_december_final(): void
    {
        $e = $this->emp();
        $this->bal($e, 'PL', 47.5, 2);
        $svc = app(LeaveYearEndService::class);

        $preview = $svc->preview($e, 2026, \Carbon\Carbon::parse('2026-12-31'));
        $final   = $svc->processEmployee($e, $this->salaryRun());

        foreach (['balance_days', 'encash_days', 'per_day_rate', 'amount'] as $k) {
            $this->assertEquals((float) $final->$k, (float) $preview->$k, $k);
        }
    }

    public function test_worker_non_december_and_relieved_are_skipped(): void
    {
        $svc = app(LeaveYearEndService::class);

        $worker = $this->emp('Worker');
        $this->bal($worker, 'PL', 50);
        $this->assertNull($svc->processEmployee($worker, $this->salaryRun()));

        $staff = $this->emp();
        $this->bal($staff, 'PL', 50);
        $this->assertNull($svc->processEmployee($staff, $this->salaryRun(11)));

        $left = $this->emp('Staff', ['date_of_relieving' => '2026-12-15']);
        $this->bal($left, 'PL', 50);
        $this->assertNull($svc->processEmployee($left, $this->salaryRun()));

        $this->assertSame(0, LeaveEncashment::count());
        $this->assertEquals(50, (float) $this->row($staff, 'PL', 2026)->closing_balance);
    }

    public function test_mid_year_joiner_gets_pro_rata_pl(): void
    {
        $m = new \ReflectionMethod(EmployeeController::class, 'proRataPl');
        $c = app(EmployeeController::class);

        $this->assertEquals(10.0, $m->invoke($c, $this->emp('Staff', ['date_of_joining' => '2026-07-10']), 2026));
        $this->assertEquals(20.0, $m->invoke($c, $this->emp('Staff', ['date_of_joining' => '2025-03-01']), 2026));
        $this->assertEquals(1.5, $m->invoke($c, $this->emp('Staff', ['date_of_joining' => '2026-12-01']), 2026));
    }
}
