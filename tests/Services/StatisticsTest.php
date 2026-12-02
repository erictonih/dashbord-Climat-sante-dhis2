<?php
declare(strict_types=1);

use App\Services\Statistics;

final class StatisticsTest extends TestCase
{
    private function near(?float $expected, ?float $actual, float $tol = 1e-5): void
    {
        $this->assertTrue($actual !== null && abs($expected - $actual) <= $tol, "attendu $expected, obtenu " . var_export($actual, true));
    }

    public function testPValueContreValeursDeReference(): void
    {
        // Valeurs de référence calculées avec scipy.stats (t de Student bilatéral).
        $this->near(0.141113, Statistics::pValue(0.5, 10));
        $this->near(0.005456, Statistics::pValue(0.8, 10));
        $this->near(0.107246, Statistics::pValue(-0.3, 30));
        $this->near(0.037386, Statistics::pValue(0.9, 5));
        $this->assertSame(0.0, Statistics::pValue(1.0, 10));
        $this->assertSame(null, Statistics::pValue(0.5, 2));
        $this->assertSame(null, Statistics::pValue(null, 10));
    }

    public function testNormaleBilaterale(): void
    {
        $this->near(0.617075, Statistics::normalTwoSidedP(0.5), 1e-6);
        $this->near(0.049996, Statistics::normalTwoSidedP(-1.96), 1e-6);
    }

    public function testZScore(): void
    {
        $this->near(2.0, Statistics::zScore(14.0, 10.0, 2.0));
        $this->assertSame(null, Statistics::zScore(14.0, 10.0, 0.0));
        $this->assertSame(null, Statistics::zScore(14.0, 10.0, null));
        $this->near(1.5811, Statistics::stdDev([1, 2, 3, 4, 5]), 1e-4);
    }

    public function testMaeEtRmse(): void
    {
        $this->near(1.0, Statistics::mae([1, 2, 3], [2, 3, 4]));
        $this->near(sqrt((1 + 1 + 4) / 3), Statistics::rmse([1, 2, 3], [2, 3, 5]));
        $this->assertSame(null, Statistics::mae([], []));
        $this->assertSame(null, Statistics::rmse([1], [1, 2]));
    }
}
