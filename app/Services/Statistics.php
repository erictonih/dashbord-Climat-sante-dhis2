<?php
declare(strict_types=1);

namespace App\Services;

final class Statistics
{
    /** Coefficient de Pearson, ou null s'il n'est pas calculable (moins de 3 points, série constante). */
    public static function pearson(array $x, array $y): ?float
    {
        $n = count($x);
        if ($n < 3 || $n !== count($y)) return null;
        $mx = array_sum($x) / $n;
        $my = array_sum($y) / $n;
        $sxy = $sxx = $syy = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $dx = $x[$i] - $mx;
            $dy = $y[$i] - $my;
            $sxy += $dx * $dy;
            $sxx += $dx * $dx;
            $syy += $dy * $dy;
        }
        if ($sxx <= 1e-12 || $syy <= 1e-12) return null;
        return round($sxy / sqrt($sxx * $syy), 4);
    }

    /** p-value bilatérale du test de Pearson (H0 : ρ = 0), loi de Student à n − 2 degrés de liberté. Null si n < 3. */
    public static function pValue(?float $r, int $n): ?float
    {
        if ($r === null || $n < 3) return null;
        $r = max(-1.0, min(1.0, $r));
        if (abs($r) >= 1.0) return 0.0;
        $df = $n - 2;
        $t2 = $r * $r * $df / (1 - $r * $r);
        return round(self::incompleteBeta($df / 2, 0.5, $df / ($df + $t2)), 6);
    }

    /** p-value bilatérale d'une statistique normale centrée réduite (précision ≈ 1e-7). */
    public static function normalTwoSidedP(float $z): float
    {
        $x = abs($z) / M_SQRT2;
        $t = 1 / (1 + 0.5 * $x);
        $erfc = $t * exp(-$x * $x - 1.26551223 + $t * (1.00002368 + $t * (0.37409196 + $t * (0.09678418
            + $t * (-0.18628806 + $t * (0.27886807 + $t * (-1.13520398 + $t * (1.48851587
            + $t * (-0.82215223 + $t * 0.17087277)))))))));
        return round(min(1.0, $erfc), 6);
    }

    /** Écart réduit ; null si l'écart-type est nul ou absent. */
    public static function zScore(float $value, float $mean, ?float $sd): ?float
    {
        return ($sd === null || $sd <= 1e-12) ? null : ($value - $mean) / $sd;
    }

    /** Erreur absolue moyenne ; null si les séries sont vides ou de longueurs différentes. */
    public static function mae(array $actual, array $predicted): ?float
    {
        $n = count($actual);
        if ($n === 0 || $n !== count($predicted)) return null;
        $sum = 0.0;
        foreach (array_values($actual) as $i => $a) $sum += abs($a - array_values($predicted)[$i]);
        return $sum / $n;
    }

    /** Racine de l'erreur quadratique moyenne ; null si les séries sont vides ou de longueurs différentes. */
    public static function rmse(array $actual, array $predicted): ?float
    {
        $n = count($actual);
        if ($n === 0 || $n !== count($predicted)) return null;
        $predicted = array_values($predicted);
        $sum = 0.0;
        foreach (array_values($actual) as $i => $a) $sum += ($a - $predicted[$i]) ** 2;
        return sqrt($sum / $n);
    }

    /** Écart-type d'échantillon (n − 1) ; null si moins de 2 valeurs. */
    public static function stdDev(array $values): ?float
    {
        $n = count($values);
        if ($n < 2) return null;
        $mean = array_sum($values) / $n;
        $ss = 0.0;
        foreach ($values as $v) $ss += ($v - $mean) ** 2;
        return sqrt($ss / ($n - 1));
    }

    // --- Fonctions spéciales (Numerical Recipes) ---

    private static function logGamma(float $x): float
    {
        static $c = [76.18009172947146, -86.50532032941677, 24.01409824083091,
            -1.231739572450155, 0.1208650973866179e-2, -0.5395239384953e-5];
        $y = $x;
        $tmp = $x + 5.5;
        $tmp -= ($x + 0.5) * log($tmp);
        $ser = 1.000000000190015;
        foreach ($c as $coef) $ser += $coef / ++$y;
        return -$tmp + log(2.5066282746310005 * $ser / $x);
    }

    /** Fonction bêta incomplète régularisée I_x(a, b). */
    private static function incompleteBeta(float $a, float $b, float $x): float
    {
        if ($x <= 0) return 0.0;
        if ($x >= 1) return 1.0;
        $front = exp(self::logGamma($a + $b) - self::logGamma($a) - self::logGamma($b)
            + $a * log($x) + $b * log(1 - $x));
        return $x < ($a + 1) / ($a + $b + 2)
            ? $front * self::betaContinuedFraction($a, $b, $x) / $a
            : 1 - $front * self::betaContinuedFraction($b, $a, 1 - $x) / $b;
    }

    private static function betaContinuedFraction(float $a, float $b, float $x): float
    {
        $tiny = 1e-300;
        $qab = $a + $b; $qap = $a + 1; $qam = $a - 1;
        $c = 1.0;
        $d = 1 - $qab * $x / $qap;
        if (abs($d) < $tiny) $d = $tiny;
        $d = 1 / $d;
        $h = $d;
        for ($m = 1; $m <= 300; $m++) {
            $m2 = 2 * $m;
            $aa = $m * ($b - $m) * $x / (($qam + $m2) * ($a + $m2));
            $d = 1 + $aa * $d; if (abs($d) < $tiny) $d = $tiny;
            $c = 1 + $aa / $c; if (abs($c) < $tiny) $c = $tiny;
            $d = 1 / $d; $h *= $d * $c;
            $aa = -($a + $m) * ($qab + $m) * $x / (($a + $m2) * ($qap + $m2));
            $d = 1 + $aa * $d; if (abs($d) < $tiny) $d = $tiny;
            $c = 1 + $aa / $c; if (abs($c) < $tiny) $c = $tiny;
            $d = 1 / $d;
            $delta = $d * $c;
            $h *= $delta;
            if (abs($delta - 1) < 3e-14) break;
        }
        return $h;
    }

    public static function describe(?float $r): string
    {
        if ($r === null) return 'Non calculable (données insuffisantes)';
        $abs = abs($r);
        $strength = match (true) {
            $abs < 0.2 => 'très faible', $abs < 0.4 => 'faible', $abs < 0.6 => 'modérée',
            $abs < 0.8 => 'forte', default => 'très forte',
        };
        return 'Corrélation ' . ($r >= 0 ? 'positive' : 'négative') . ' ' . $strength;
    }

    /** Niveau de risque à partir d'un indice 0-100 (seuils : 33 et 66). */
    public static function riskLevel(float $index): string
    {
        return $index < 33 ? 'faible' : ($index < 66 ? 'moyen' : 'eleve');
    }
}
