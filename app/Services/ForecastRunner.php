<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Logger;
use App\Core\HttpError;
use App\Domain\Forecast\ForecastService;

/** Orchestre : lecture du cache des séries → prévision → enregistrement dans forecast_results. */
final class ForecastRunner
{
    /** Variables climatiques utilisées comme explicatives. */
    private const CLIMATE = ['temperature', 'precipitation'];

    private SeriesCacheService $cache;

    public function __construct(?SeriesCacheService $cache = null)
    {
        $this->cache = $cache ?? new SeriesCacheService();
    }

    /** @return array<string,mixed> résultat de ForecastService + commune et maladie */
    public function run(?string $commune, string $disease, int $horizon = 6): array
    {
        $communeId = null;
        if ($commune !== null) {
            $communeId = $this->cache->communeId($commune)
                ?? throw new HttpError(404, 'unknown_commune', "La commune « $commune » n'existe pas.");
        }

        // Toutes communes : cas additionnés, climat moyenné par mois (communes disposant d'au moins 20 jours de mesures).
        $health = self::merge($this->cache->getBulk('sante', $disease, $communeId), true);
        $climate = [];
        foreach (self::CLIMATE as $variable) {
            $climate[$variable] = self::merge($this->cache->getBulk('climat', $variable, $communeId, 20), false);
        }

        $result = ForecastService::forecast($health, $climate, $horizon);
        $result = ['commune' => $commune, 'maladie' => $disease] + $result;
        if ($result['previsions']) $this->persist($communeId ?? 0, $disease, $result);
        return $result;
    }

    /** @param array<int,array{series:array<string,float>}> $bulk @return array<string,float> */
    private static function merge(array $bulk, bool $sum): array
    {
        $total = $count = [];
        foreach ($bulk as $entry) {
            foreach ($entry['series'] as $month => $value) {
                $total[$month] = ($total[$month] ?? 0.0) + $value;
                $count[$month] = ($count[$month] ?? 0) + 1;
            }
        }
        ksort($total);
        if (!$sum) {
            foreach ($total as $month => $value) $total[$month] = $value / $count[$month];
        }
        return $total;
    }

    private function persist(int $communeId, string $disease, array $result): void
    {
        try {
            $pdo = Database::pdo();
            $byHorizon = array_column($result['par_horizon'], null, 'horizon');
            $pdo->beginTransaction();
            $pdo->prepare('DELETE FROM forecast_results WHERE commune_id = ? AND maladie = ?')->execute([$communeId, $disease]);
            $insert = $pdo->prepare('INSERT INTO forecast_results
                (commune_id, maladie, `month`, origin, horizon, `value`, lower, upper, model, mae, rmse, n_train, n_test)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            foreach ($result['previsions'] as $f) {
                $m = $byHorizon[$f['horizon']];
                $insert->execute([$communeId, $disease, $f['mois'], $result['origin'], $f['horizon'], $f['valeur'], $f['bas'], $f['haut'],
                    $f['modele'], $m['mae'], $m['rmse'], $m['n_train'], $m['n_test']]);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
            Logger::warning('forecast_results_unavailable', ['error' => $e]);
        }
    }
}
