<?php
declare(strict_types=1);

namespace App\Domain\Forecast;

use App\Domain\Correlation\CorrelationService;
use App\Services\Statistics;

/**
 * Prévision mensuelle des cas (pur, sans base ni HTTP).
 *
 * Méthode : régression linéaire multiple régularisée (ridge), « directe » : un modèle par horizon h
 * prédit y(t+h) à partir de ce qui est connu à l'origine t :
 *   - les cas du mois t et du mois t − 1 ;
 *   - si l'historique le permet : le climat aux décalages demandés (t, t − 1) pour chaque variable.
 * Le climat futur n'est jamais supposé connu.
 *
 * Évaluation : backtest chronologique 75 % / 25 % (apprentissage sur le début, test sur la fin),
 * comparé à la prévision naïve « même valeur que le dernier mois ». Le modèle final est ré-ajusté sur tout l'historique.
 * La bande à 95 % vaut ± 1,96 × RMSE du backtest (écart-type des résidus en l'absence de test).
 */
final class ForecastService
{
    public const MIN_SAMPLES = 8;
    public const TRAIN_SHARE = 0.75;
    public const WARN_TRAIN = 24;
    public const MAX_HORIZON = 12;
    private const LAMBDA = 0.05;
    private const SAMPLES_PER_FEATURE = 4;
    private const HISTORY_MONTHS = 36;

    /**
     * @param array<string,float> $health  « AAAA-MM » => cas
     * @param array<string,array<string,float>> $climate  variable => (« AAAA-MM » => valeur) ; mois incomplets absents
     * @param list<int> $climateLags  décalages (mois) du climat par rapport à l'origine
     * @return array{origin:?string, horizon:int, historique:list<array>, previsions:list<array>,
     *   mae:?float, rmse:?float, n_train:int, n_test:int, baseline_mae:?float, baseline_rmse:?float,
     *   par_horizon:list<array>, avertissements:list<string>}
     */
    public static function forecast(array $health, array $climate = [], int $horizon = 6, array $climateLags = [0, 1]): array
    {
        $horizon = max(1, min(self::MAX_HORIZON, $horizon));
        ksort($health);
        $climate = array_filter($climate, fn($series) => $series !== []);
        foreach ($climate as &$series) ksort($series);
        unset($series);

        $result = [
            'origin' => null, 'horizon' => $horizon, 'historique' => [], 'previsions' => [],
            'mae' => null, 'rmse' => null, 'n_train' => 0, 'n_test' => 0,
            'baseline_mae' => null, 'baseline_rmse' => null, 'par_horizon' => [], 'avertissements' => [],
        ];
        $result['historique'] = array_map(fn($m, $v) => ['mois' => $m, 'valeur' => $v],
            array_slice(array_keys($health), -self::HISTORY_MONTHS), array_slice($health, -self::HISTORY_MONTHS));

        $origin = self::findOrigin($health);
        if ($origin === null) {
            $result['avertissements'][] = 'Données insuffisantes : il faut au moins deux mois consécutifs de cas.';
            return $result;
        }
        $result['origin'] = $origin;

        $spec = ['vars' => array_keys($climate), 'lags' => array_values($climateLags)];
        $noClimateReason = false;

        for ($h = 1; $h <= $horizon; $h++) {
            $plan = self::plan($health, $climate, $origin, $h, $spec, $noClimateReason);
            if ($plan === null) {
                if ($h === 1) {
                    $result['avertissements'][] = 'Données insuffisantes : au moins ' . self::MIN_SAMPLES
                        . " mois exploitables sont nécessaires (période continue de cas).";
                } else {
                    $result['avertissements'][] = "Prévision limitée à $h-1 mois : historique insuffisant pour l'horizon $h.";
                }
                break;
            }
            [$samples, $originFeatures, $model] = $plan;

            $n = count($samples);
            $split = (int) floor(self::TRAIN_SHARE * $n);
            $train = array_slice($samples, 0, $split);
            $test = array_slice($samples, $split);

            $fit = self::ridgeFit(array_column($train, 0), array_column($train, 1));
            $actual = $predicted = $naive = [];
            foreach ($test as [$x, $y]) {
                $actual[] = $y;
                $predicted[] = max(0.0, self::ridgePredict($fit, $x));
                $naive[] = $x[0];
            }
            $mae = Statistics::mae($actual, $predicted);
            $rmse = Statistics::rmse($actual, $predicted);

            $final = self::ridgeFit(array_column($samples, 0), array_column($samples, 1));
            $value = max(0.0, self::ridgePredict($final, $originFeatures));
            $sigma = $rmse ?? self::residualSd($final, $samples);
            $half = 1.96 * $sigma;

            $entry = [
                'horizon' => $h, 'mae' => self::r($mae), 'rmse' => self::r($rmse), 'n_train' => count($train), 'n_test' => count($test),
                'baseline_mae' => self::r(Statistics::mae($actual, $naive)), 'baseline_rmse' => self::r(Statistics::rmse($actual, $naive)),
                'modele' => $model,
            ];
            $result['par_horizon'][] = $entry;
            $result['previsions'][] = [
                'mois' => CorrelationService::shiftMonth($origin, $h), 'horizon' => $h,
                'valeur' => round($value, 1), 'bas' => round(max(0.0, $value - $half), 1), 'haut' => round($value + $half, 1),
                'modele' => $model,
            ];
        }

        if ($result['par_horizon']) {
            $first = $result['par_horizon'][0];
            foreach (['mae', 'rmse', 'n_train', 'n_test', 'baseline_mae', 'baseline_rmse'] as $key) $result[$key] = $first[$key];
            if ($first['n_train'] < self::WARN_TRAIN) {
                $result['avertissements'][] = "Peu d'historique ({$first['n_train']} mois d'apprentissage, moins de "
                    . self::WARN_TRAIN . ") : prévision indicative, bande d'incertitude large.";
            }
            if ($first['rmse'] !== null && $first['baseline_rmse'] !== null && $first['rmse'] >= $first['baseline_rmse']) {
                $result['avertissements'][] = "Sur la période de test, le modèle ne fait pas mieux que la prévision naïve (valeur du dernier mois).";
            }
            if ($climate && $noClimateReason) {
                $result['avertissements'][] = "Le climat n'est pas utilisé : historique trop court ou climat indisponible à l'origine.";
            }
        }
        return $result;
    }

    /** Dernier mois dont le mois précédent existe aussi (les deux sont des variables explicatives). */
    private static function findOrigin(array $health): ?string
    {
        foreach (array_reverse(array_keys($health)) as $month) {
            if (isset($health[CorrelationService::shiftMonth((string) $month, -1)])) return (string) $month;
        }
        return null;
    }

    /**
     * Choisit le modèle (avec ou sans climat) pour un horizon. Null si trop peu d'échantillons.
     * @return array{0:list<array>,1:list<float>,2:string}|null [échantillons [x, y], variables à l'origine, nom du modèle]
     */
    private static function plan(array $health, array $climate, string $origin, int $h, array $spec, bool &$noClimateReason): ?array
    {
        if ($spec['vars'] && $spec['lags']) {
            $p = 2 + count($spec['vars']) * count($spec['lags']);
            $atOrigin = self::features($health, $climate, $origin, $spec);
            $samples = $atOrigin === null ? [] : self::samples($health, $climate, $h, $spec);
            if (count($samples) >= self::MIN_SAMPLES
                && (int) floor(self::TRAIN_SHARE * count($samples)) >= self::SAMPLES_PER_FEATURE * $p) {
                return [$samples, $atOrigin, 'ar+climat'];
            }
            $noClimateReason = true;
        }
        $none = ['vars' => [], 'lags' => []];
        $samples = self::samples($health, $climate, $h, $none);
        if (count($samples) < self::MIN_SAMPLES) return null;
        return [$samples, self::features($health, $climate, $origin, $none), 'ar'];
    }

    /** Variables explicatives à l'origine : [y(t), y(t−1), climat…] ou null si l'une manque. @return list<float>|null */
    private static function features(array $health, array $climate, string $origin, array $spec): ?array
    {
        $prev = CorrelationService::shiftMonth($origin, -1);
        if (!isset($health[$origin], $health[$prev])) return null;
        $x = [(float) $health[$origin], (float) $health[$prev]];
        foreach ($spec['vars'] as $variable) {
            foreach ($spec['lags'] as $lag) {
                $month = CorrelationService::shiftMonth($origin, -$lag);
                if (!isset($climate[$variable][$month])) return null;
                $x[] = (float) $climate[$variable][$month];
            }
        }
        return $x;
    }

    /** @return list<array{0:list<float>,1:float}> couples (variables, cible), en ordre chronologique */
    private static function samples(array $health, array $climate, int $h, array $spec): array
    {
        $out = [];
        foreach ($health as $target => $y) {
            $x = self::features($health, $climate, CorrelationService::shiftMonth((string) $target, -$h), $spec);
            if ($x !== null) $out[] = [$x, (float) $y];
        }
        return $out;
    }

    // --- Régression ridge (variables centrées-réduites, ordonnée à l'origine non pénalisée) ---

    /**
     * @param list<list<float>> $X
     * @param list<float> $y
     * @return array{mean:list<float>, sd:list<float>, w:list<float>, y:float}
     */
    public static function ridgeFit(array $X, array $y, float $lambda = self::LAMBDA): array
    {
        $n = count($X);
        $p = count($X[0] ?? []);
        $ym = $n ? array_sum($y) / $n : 0.0;
        $mean = $sd = [];
        for ($j = 0; $j < $p; $j++) {
            $col = array_column($X, $j);
            $m = array_sum($col) / $n;
            $ss = 0.0;
            foreach ($col as $v) $ss += ($v - $m) ** 2;
            $mean[$j] = $m;
            $sd[$j] = sqrt($ss / $n);
        }
        $A = array_fill(0, $p, array_fill(0, $p, 0.0));
        $b = array_fill(0, $p, 0.0);
        foreach ($X as $i => $row) {
            $z = [];
            for ($j = 0; $j < $p; $j++) $z[$j] = $sd[$j] > 1e-12 ? ($row[$j] - $mean[$j]) / $sd[$j] : 0.0;
            for ($j = 0; $j < $p; $j++) {
                $b[$j] += $z[$j] * ($y[$i] - $ym);
                for ($k = 0; $k < $p; $k++) $A[$j][$k] += $z[$j] * $z[$k];
            }
        }
        for ($j = 0; $j < $p; $j++) {
            for ($k = 0; $k < $p; $k++) $A[$j][$k] /= $n;
            $A[$j][$j] += $lambda;
            $b[$j] /= $n;
        }
        $w = self::solve($A, $b) ?? array_fill(0, $p, 0.0);
        return ['mean' => $mean, 'sd' => $sd, 'w' => $w, 'y' => $ym];
    }

    /** @param array{mean:list<float>, sd:list<float>, w:list<float>, y:float} $fit @param list<float> $x */
    public static function ridgePredict(array $fit, array $x): float
    {
        $value = $fit['y'];
        foreach ($fit['w'] as $j => $w) {
            if ($fit['sd'][$j] > 1e-12) $value += $w * ($x[$j] - $fit['mean'][$j]) / $fit['sd'][$j];
        }
        return $value;
    }

    /** Élimination de Gauss avec pivot partiel ; null si la matrice est singulière. */
    private static function solve(array $A, array $b): ?array
    {
        $n = count($b);
        for ($c = 0; $c < $n; $c++) {
            $pivot = $c;
            for ($r = $c + 1; $r < $n; $r++) if (abs($A[$r][$c]) > abs($A[$pivot][$c])) $pivot = $r;
            if (abs($A[$pivot][$c]) < 1e-12) return null;
            [$A[$c], $A[$pivot]] = [$A[$pivot], $A[$c]];
            [$b[$c], $b[$pivot]] = [$b[$pivot], $b[$c]];
            for ($r = $c + 1; $r < $n; $r++) {
                $f = $A[$r][$c] / $A[$c][$c];
                for ($k = $c; $k < $n; $k++) $A[$r][$k] -= $f * $A[$c][$k];
                $b[$r] -= $f * $b[$c];
            }
        }
        $x = array_fill(0, $n, 0.0);
        for ($r = $n - 1; $r >= 0; $r--) {
            $s = $b[$r];
            for ($k = $r + 1; $k < $n; $k++) $s -= $A[$r][$k] * $x[$k];
            $x[$r] = $s / $A[$r][$r];
        }
        return $x;
    }

    private static function residualSd(array $fit, array $samples): float
    {
        $sse = 0.0;
        foreach ($samples as [$x, $y]) $sse += ($y - self::ridgePredict($fit, $x)) ** 2;
        return sqrt($sse / max(1, count($samples) - count($fit['w']) - 1));
    }

    private static function r(?float $v): ?float
    {
        return $v === null ? null : round($v, 3);
    }
}
