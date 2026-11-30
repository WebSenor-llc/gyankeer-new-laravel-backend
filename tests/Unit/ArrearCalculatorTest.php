<?php

namespace Tests\Unit;

use App\Services\ESICalculator;
use App\Services\PFCalculator;
use Tests\TestCase;

class ArrearCalculatorTest extends TestCase
{
    /** PF calculator with a fixed 25k ceiling (no statutory_slabs lookup). */
    private function pf(): PFCalculator
    {
        return new class extends PFCalculator {
            public function ceiling(?string $period = null, int $workedDays = 0, int $monthDays = 0): float
            {
                return 25000.0;
            }
        };
    }

    public function test_pf_is_charged_on_arrear_below_ceiling(): void
    {
        $c = ['basic' => 12000];
        $this->assertSame(1440, $this->pf()->compute($c)['employee']);
        $this->assertSame(1680, $this->pf()->compute($c + ['arrear' => 2000])['employee']);
    }

    public function test_pf_arrear_stays_within_ceiling(): void
    {
        $this->assertSame(25000.0, $this->pf()->compute(['basic' => 24000, 'arrear' => 2000])['wage']);
    }

    public function test_esi_is_charged_on_arrear(): void
    {
        $esi = (new ESICalculator)->compute(['basic' => 12000, 'arrear' => 2000]);
        $this->assertSame(105.0, $esi['employee']);
    }

    public function test_arrear_does_not_remove_esi_eligibility(): void
    {
        $esi = (new ESICalculator)->compute(['basic' => 20500, 'arrear' => 2000]);
        $this->assertTrue($esi['eligible']);
        $this->assertSame(22500.0, $esi['wage']);
    }

    public function test_arrear_does_not_grant_esi_to_ineligible(): void
    {
        $this->assertSame(0, (new ESICalculator)->compute(['basic' => 21500, 'arrear' => 2000])['employee']);
    }
}
