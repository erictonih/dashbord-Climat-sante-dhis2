<?php
declare(strict_types=1);

use App\Domain\Correlation\CorrelationService;

final class CorrelationServiceTest extends TestCase
{
    private function near(?float $expected, ?float $actual, float $tol = 1e-4): void
    {
        $this->assertTrue($actual !== null && abs($expected - $actual) <= $tol, "attendu $expected, obtenu " . var_export($actual, true));
    }

    public function testCorrelationParfaite(): void
    {
        $climate = $health = [];
        foreach (range(1, 8) as $i) {
            $month = sprintf('2025-%02d', $i);
            $climate[$month] = 10.0 + $i;
            $health[$month] = 3.0 * $i + 5; // relation linéaire croissante
        }
        $r = CorrelationService::correlate($climate, $health, 0);
        $this->near(1.0, $r['r']);
        $this->assertSame(8, $r['n']);
        $this->near(0.0, $r['p']);
        $this->assertTrue(CorrelationService::isSignificant($r['p']));
    }

    public function testDecalageRetrouveLeRetardEtChangeLeMois(): void
    {
        // La santé suit le climat avec 2 mois de retard (franchissement d'année inclus).
        $values = [5.0, 9.0, 2.0, 8.0, 1.0, 7.0, 3.0, 10.0];
        $months = ['2025-09', '2025-10', '2025-11', '2025-12', '2026-01', '2026-02', '2026-03', '2026-04'];
        $climate = $health = [];
        foreach ($months as $i => $m) {
            $climate[$m] = $values[$i];
            $health[CorrelationService::shiftMonth($m, 2)] = 4 * $values[$i] + 1;
        }
        $this->assertSame('2026-01', CorrelationService::shiftMonth('2025-11', 2));
        $this->assertSame('2025-12', CorrelationService::shiftMonth('2026-02', -2));

        $lags = CorrelationService::lags($climate, $health, 3);
        $this->assertSame(4, count($lags));
        $this->near(1.0, $lags[2]['r']);
        $this->assertSame(8, $lags[2]['n']);
        $this->assertTrue(abs($lags[0]['r'] ?? 0) < 0.9, 'le lag 0 ne doit pas retrouver la relation');
        $pairs = CorrelationService::alignWithLag($climate, $health, 2);
        $this->assertSame(8, count($pairs['x']));
    }

    public function testDonneesInsuffisantes(): void
    {
        $r = CorrelationService::correlate(['2025-01' => 1.0, '2025-02' => 2.0], ['2025-01' => 3.0, '2025-02' => 4.0]);
        $this->assertSame(null, $r['r']);
        $this->assertSame(null, $r['p']);
        $this->assertSame(2, $r['n']);
        // Série constante : non calculable.
        $c = CorrelationService::correlate(['2025-01' => 1.0, '2025-02' => 1.0, '2025-03' => 1.0], ['2025-01' => 1.0, '2025-02' => 2.0, '2025-03' => 3.0]);
        $this->assertSame(null, $c['r']);
        // Aucun mois commun.
        $this->assertSame(0, CorrelationService::correlate(['2025-01' => 1.0], ['2026-01' => 1.0])['n']);
    }

    public function testCombinePondereParNEtIgnoreLesCommunesNonCalculables(): void
    {
        $combined = CorrelationService::combine([
            ['r' => 0.9, 'n' => 30], ['r' => 0.3, 'n' => 10], ['r' => null, 'n' => 2],
        ]);
        $this->near(0.75, $combined['r']);
        $this->assertSame(40, $combined['n']);
        $this->assertSame(2, $combined['communes']);
        $this->assertTrue($combined['p'] !== null && $combined['p'] < 0.001);
        $this->assertSame(['r' => null, 'p' => null, 'n' => 0, 'communes' => 0], CorrelationService::combine([['r' => null, 'n' => 1]]));
    }

    public function testLagNegatifRefuse(): void
    {
        $this->assertThrows(InvalidArgumentException::class, fn() => CorrelationService::alignWithLag([], [], -1));
    }
}
