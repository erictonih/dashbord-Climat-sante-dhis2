<?php
declare(strict_types=1);

use App\Domain\Correlation\CorrelationService;
use App\Domain\Forecast\ForecastService;

final class ForecastServiceTest extends TestCase
{
    /** @return array{0:array<string,float>,1:array<string,array<string,float>>} cas pilotés par le climat du mois précédent */
    private function synthetic(int $months): array
    {
        $health = $temp = $rain = [];
        for ($i = 0; $i < $months; $i++) {
            $m = CorrelationService::shiftMonth('2020-01', $i);
            $temp[$m] = 22.0 + 4.0 * sin($i * 0.9) + ($i % 3);
            $rain[$m] = 100.0 + 60.0 * cos($i * 0.5) + ($i % 5) * 7;
        }
        $keys = array_keys($temp);
        foreach ($keys as $i => $m) {
            if ($i === 0) continue;
            $prev = $keys[$i - 1];
            $health[$m] = 40.0 + 6.0 * $temp[$prev] + 0.2 * $rain[$prev]; // exactement déterminé par le climat à t − 1
        }
        return [$health, ['temperature' => $temp, 'precipitation' => $rain]];
    }

    private function assertKeys(array $r): void
    {
        foreach (['mae', 'rmse', 'n_train', 'n_test', 'previsions', 'avertissements', 'baseline_mae', 'baseline_rmse', 'par_horizon'] as $k) {
            $this->assertTrue(array_key_exists($k, $r), "clé manquante : $k");
        }
    }

    public function testMetriquesToujoursPresentesEtClimatUtilise(): void
    {
        [$health, $climate] = $this->synthetic(60);
        $r = ForecastService::forecast($health, $climate, 6);
        $this->assertKeys($r);
        $this->assertSame(6, count($r['previsions']));
        $this->assertSame('ar+climat', $r['previsions'][0]['modele']);
        // 59 mois de cas ; il faut y(t) et y(t−1) à l'origine : 57 échantillons, découpés 75 % / 25 %.
        $this->assertSame(57, $r['n_train'] + $r['n_test']);
        $this->assertSame(42, $r['n_train']);
        $this->assertTrue($r['n_train'] >= 24 && $r['n_test'] >= 10);
        $this->assertTrue($r['mae'] !== null && $r['rmse'] !== null && $r['rmse'] >= $r['mae']);
        // Relation déterministe : le modèle doit être très proche, et meilleur que la prévision naïve.
        $this->assertTrue($r['mae'] < 0.25 * $r['baseline_mae'], "mae {$r['mae']} vs naïf {$r['baseline_mae']}");
        $this->assertSame([], array_values(array_filter($r['avertissements'], fn($w) => str_contains($w, 'Peu d'))));
    }

    public function testPrevisionsCoherentes(): void
    {
        [$health, $climate] = $this->synthetic(60);
        $r = ForecastService::forecast($health, $climate, 4);
        $last = array_key_last($health);
        $this->assertSame($last, $r['origin']);
        foreach ($r['previsions'] as $i => $f) {
            $this->assertSame(CorrelationService::shiftMonth($last, $i + 1), $f['mois']);
            $this->assertTrue($f['bas'] <= $f['valeur'] && $f['valeur'] <= $f['haut'], 'bande autour de la valeur');
            $this->assertTrue($f['bas'] >= 0.0, 'pas de cas négatifs');
        }
        $this->assertSame(36, count($r['historique']));
    }

    public function testDonneesInsuffisantes(): void
    {
        $r = ForecastService::forecast(['2025-01' => 5.0, '2025-02' => 7.0, '2025-03' => 6.0], [], 6);
        $this->assertKeys($r);
        $this->assertSame([], $r['previsions']);
        $this->assertSame(null, $r['mae']);
        $this->assertSame(0, $r['n_train']);
        $this->assertTrue(count($r['avertissements']) === 1 && str_contains($r['avertissements'][0], 'insuffisantes'));
        $vide = ForecastService::forecast([], [], 6);
        $this->assertSame(null, $vide['origin']);
        $this->assertSame([], $vide['previsions']);
        // Mois non consécutifs : aucune paire (t, t−1).
        $this->assertSame(null, ForecastService::forecast(['2025-01' => 1.0, '2025-03' => 2.0], [])['origin']);
    }

    public function testAvertissementSiPeuDHistorique(): void
    {
        [$health] = $this->synthetic(22);
        $r = ForecastService::forecast($health, [], 3);
        $this->assertKeys($r);
        $this->assertSame(3, count($r['previsions']));
        $this->assertSame('ar', $r['previsions'][0]['modele']);
        $this->assertTrue($r['n_train'] < ForecastService::WARN_TRAIN);
        $this->assertTrue(count(array_filter($r['avertissements'], fn($w) => str_contains($w, 'Peu d'))) === 1);
    }

    public function testClimatIgnoreSiHistoriqueTropCourt(): void
    {
        [$health, $climate] = $this->synthetic(20);
        $r = ForecastService::forecast($health, $climate, 2);
        $this->assertSame('ar', $r['previsions'][0]['modele']);
        $this->assertTrue(count(array_filter($r['avertissements'], fn($w) => str_contains($w, "climat n'est pas utilisé"))) === 1);
    }

    public function testHorizonLimiteParLHistorique(): void
    {
        [$health] = $this->synthetic(12);
        $r = ForecastService::forecast($health, [], 12);
        $this->assertTrue(count($r['previsions']) >= 1 && count($r['previsions']) < 12);
        $this->assertTrue(count(array_filter($r['avertissements'], fn($w) => str_contains($w, 'limitée'))) === 1);
    }

    public function testTrou_DansLesCasNEstPasComptéCommeZero(): void
    {
        [$health] = $this->synthetic(40);
        unset($health['2021-06']);
        $r = ForecastService::forecast($health, [], 3);
        $this->assertSame(3, count($r['previsions']));
        $this->assertTrue($r['n_train'] + $r['n_test'] <= 36, 'les échantillons touchant le mois manquant sont écartés');
    }

    public function testRidgeRetrouveUneRelationLineaire(): void
    {
        $X = $y = [];
        for ($i = 0; $i < 30; $i++) { $a = $i * 0.7 + sin($i); $b = cos($i * 1.3) * 5; $X[] = [$a, $b]; $y[] = 3 + 2 * $a - 1.5 * $b; }
        $fit = ForecastService::ridgeFit($X, $y, 1e-8);
        $this->assertTrue(abs(ForecastService::ridgePredict($fit, [10.0, 2.0]) - (3 + 20 - 3)) < 0.01);
    }

    public function testHorizonBorne(): void
    {
        [$health] = $this->synthetic(60);
        $this->assertSame(12, ForecastService::forecast($health, [], 99)['horizon']);
        $this->assertSame(1, ForecastService::forecast($health, [], 0)['horizon']);
    }
}
