<?php
declare(strict_types=1);

namespace App\Domain\Correlation;

use App\Services\Statistics;

/**
 * Corrélation climat → santé, sans accès base ni HTTP (pur, testable).
 * Les séries sont des tableaux « AAAA-MM » => valeur. Un décalage (lag) de k mois associe
 * le climat du mois m à la santé du mois m + k : le climat précède la maladie.
 */
final class CorrelationService
{
    public const MIN_OBSERVATIONS = 3;
    public const MAX_LAG = 3;

    /** Décale un mois « AAAA-MM » de $months mois. */
    public static function shiftMonth(string $month, int $months): string
    {
        [$year, $m] = array_map('intval', explode('-', $month));
        $index = $year * 12 + ($m - 1) + $months;
        return sprintf('%04d-%02d', intdiv($index, 12), $index % 12 + 1);
    }

    /**
     * Apparie les mois présents des deux côtés : climat[m] avec santé[m + lag].
     * @param array<string,float> $climate
     * @param array<string,float> $health
     * @return array{x:list<float>, y:list<float>, months:list<string>}
     */
    public static function alignWithLag(array $climate, array $health, int $lag = 0): array
    {
        if ($lag < 0) throw new \InvalidArgumentException('Le décalage ne peut pas être négatif.');
        ksort($climate);
        $x = $y = $months = [];
        foreach ($climate as $month => $value) {
            $target = self::shiftMonth((string) $month, $lag);
            if (isset($health[$target])) {
                $x[] = (float) $value;
                $y[] = (float) $health[$target];
                $months[] = (string) $month;
            }
        }
        return ['x' => $x, 'y' => $y, 'months' => $months];
    }

    /**
     * @return array{r:?float, p:?float, n:int, lag:int}
     *   r et p sont null si moins de 3 observations ou série constante.
     */
    public static function correlate(array $climate, array $health, int $lag = 0): array
    {
        $pairs = self::alignWithLag($climate, $health, $lag);
        $n = count($pairs['x']);
        $r = Statistics::pearson($pairs['x'], $pairs['y']);
        return ['r' => $r, 'p' => Statistics::pValue($r, $n), 'n' => $n, 'lag' => $lag];
    }

    /** Résultat pour chaque décalage de 0 à $maxLag. @return list<array{r:?float,p:?float,n:int,lag:int}> */
    public static function lags(array $climate, array $health, int $maxLag = self::MAX_LAG): array
    {
        $maxLag = max(0, min(self::MAX_LAG, $maxLag));
        return array_map(fn(int $lag) => self::correlate($climate, $health, $lag), range(0, $maxLag));
    }

    /**
     * Agrège des résultats par commune : r = moyenne pondérée par n ; n = total des observations utilisées ;
     * p = méta-analyse (transformation de Fisher, poids n − 3), la plus rigoureuse pour combiner des r.
     * Seuls les résultats avec un r calculable sont retenus.
     * @param list<array{r:?float,n:int}> $results
     * @return array{r:?float, p:?float, n:int, communes:int}
     */
    public static function combine(array $results): array
    {
        $used = array_values(array_filter($results, fn($x) => $x['r'] !== null && $x['n'] >= self::MIN_OBSERVATIONS));
        if (!$used) return ['r' => null, 'p' => null, 'n' => 0, 'communes' => 0];

        $n = array_sum(array_column($used, 'n'));
        $r = array_sum(array_map(fn($x) => $x['r'] * $x['n'], $used)) / $n;

        $weight = $weighted = 0.0;
        foreach ($used as $x) {
            if ($x['n'] <= 3) continue;
            $z = atanh(max(-0.999999, min(0.999999, $x['r'])));
            $weight += $x['n'] - 3;
            $weighted += ($x['n'] - 3) * $z;
        }
        $p = $weight > 0 ? Statistics::normalTwoSidedP($weighted / sqrt($weight)) : null;

        return ['r' => round($r, 4), 'p' => $p, 'n' => (int) $n, 'communes' => count($used)];
    }

    /** « significatif » au seuil de 5 %. */
    public static function isSignificant(?float $p): bool
    {
        return $p !== null && $p < 0.05;
    }
}
