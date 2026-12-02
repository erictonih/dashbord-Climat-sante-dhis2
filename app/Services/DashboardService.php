<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Domain\Correlation\CorrelationService;

/** Lectures du tableau de bord et de la carte (requêtes agrégées, sans N+1). */
final class DashboardService
{
    public const CLIMATE_VARIABLES = ['temperature', 'precipitation', 'pluie', 'humidite', 'vent', 'rayonnement'];

    private function query(string $sql, array $params = []): array
    {
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    private static function num(mixed $value, int $decimals = 1): ?float
    {
        return $value === null ? null : round((float) $value, $decimals);
    }

    /**
     * Indicateurs : 30 derniers jours disponibles (climat) et dernier mois disponible (santé).
     * La pluie se cumule : cumul sur 30 jours, moyenné par commune lorsque plusieurs communes sont couvertes.
     */
    public function summary(?string $commune): array
    {
        $filter = $commune ? ' AND commune = ?' : '';
        $args = $commune ? [$commune] : [];

        $lastClimate = $this->query("SELECT MAX(date) AS d FROM climat WHERE 1=1$filter", $args)[0]['d'] ?? null;
        $climate = [];
        if ($lastClimate) {
            $climate = $this->query("SELECT AVG(temperature) t,
                    SUM(precipitation) / NULLIF(COUNT(DISTINCT CASE WHEN precipitation IS NOT NULL THEN commune END), 0) p,
                    AVG(humidite) h
                FROM climat WHERE date > DATE_SUB(?, INTERVAL 30 DAY) AND date <= ?$filter",
                [$lastClimate, $lastClimate, ...$args])[0];
        }

        $lastHealth = $this->query("SELECT MAX(date) AS d FROM sante WHERE 1=1$filter", $args)[0]['d'] ?? null;
        $cases = null;
        $previous = null;
        if ($lastHealth) {
            $month = substr($lastHealth, 0, 7) . '-01';
            $row = $this->query("SELECT
                    SUM(CASE WHEN date >= ? THEN nb_cas ELSE 0 END) AS courant,
                    SUM(CASE WHEN date < ? THEN nb_cas END) AS precedent
                FROM sante WHERE date >= DATE_SUB(?, INTERVAL 1 MONTH) AND date < DATE_ADD(?, INTERVAL 1 MONTH)$filter",
                [$month, $month, $month, $month, ...$args])[0];
            $cases = (int) $row['courant'];
            $previous = $row['precedent'] === null ? null : (int) $row['precedent'];
        }

        return [
            'climat' => [
                'jusqu_au' => $lastClimate,
                'temperature' => self::num($climate['t'] ?? null),
                'precipitation' => self::num($climate['p'] ?? null),
                'humidite' => self::num($climate['h'] ?? null, 0),
            ],
            'sante' => [
                'mois' => $lastHealth ? substr($lastHealth, 0, 7) : null,
                'cas' => $cases,
                'cas_precedent' => $previous,
            ],
        ];
    }

    /** Séries : climat moyen par jour (toutes communes confondues si aucun filtre) et cas par mois. */
    public function series(?string $commune, int $months): array
    {
        $start = (new \DateTimeImmutable('first day of this month'))->modify("-$months months")->format('Y-m-d');
        $filter = $commune ? ' AND commune = ?' : '';
        $args = $commune ? [$start, $commune] : [$start];

        $climate = $this->query("SELECT date, AVG(temperature) t, AVG(precipitation) p
            FROM climat WHERE date >= ?$filter GROUP BY date ORDER BY date", $args);
        $health = $this->query("SELECT DATE_FORMAT(date, '%Y-%m') mois, maladie, SUM(nb_cas) total
            FROM sante WHERE date >= ?$filter GROUP BY mois, maladie ORDER BY mois", $args);

        return [
            'climat' => array_map(fn($r) => [
                'date' => $r['date'], 'temperature' => self::num($r['t'], 2), 'precipitation' => self::num($r['p'], 2),
            ], $climate),
            'maladies' => array_map(fn($r) => [
                'mois' => $r['mois'], 'maladie' => $r['maladie'], 'total' => (int) $r['total'],
            ], $health),
        ];
    }

    public function filters(): array
    {
        return [
            'communes' => array_column($this->query(
                'SELECT commune FROM climat UNION SELECT commune FROM sante ORDER BY commune LIMIT 3000'), 'commune'),
            'maladies' => array_column($this->query(
                'SELECT DISTINCT maladie FROM sante ORDER BY maladie LIMIT 100'), 'maladie'),
        ];
    }

    /**
     * Corrélation climat → santé, calculée PAR COMMUNE (une commune = une série temporelle) puis agrégée :
     * mettre toutes les paires commune × mois dans un seul échantillon gonflerait artificiellement la
     * significativité (pseudo-réplication).
     * Climat mensuel : cumul pour les pluies, moyenne sinon ; mois retenus à partir de 20 jours de mesures.
     * @return array{variable:string, maladie:string, commune:?string, max_lag:int, lag:int,
     *   global:array, lags:array, per_commune:array, coefficient:?float, nb_observations:int, interpretation:string}
     */
    public function correlation(string $variable, string $disease, ?string $commune, int $maxLag = 3, int $lag = 0): array
    {
        if (!in_array($variable, self::CLIMATE_VARIABLES, true)) {
            throw new \App\Core\HttpError(422, 'invalid_input', 'Variable climatique invalide.');
        }
        $maxLag = max(0, min(CorrelationService::MAX_LAG, $maxLag));
        $lag = max(0, min($maxLag, $lag));
        $filter = $commune ? ' AND commune = ?' : '';
        $aggregate = in_array($variable, ['precipitation', 'pluie'], true) ? 'SUM' : 'AVG';

        // $variable et $aggregate proviennent exclusivement de listes blanches.
        $climateRows = $this->query("SELECT commune, DATE_FORMAT(date, '%Y-%m') mois, $aggregate($variable) v
            FROM climat WHERE $variable IS NOT NULL$filter
            GROUP BY commune, mois HAVING COUNT(*) >= 20", $commune ? [$commune] : []);
        $healthRows = $this->query("SELECT commune, DATE_FORMAT(date, '%Y-%m') mois, SUM(nb_cas) v
            FROM sante WHERE maladie = ?$filter GROUP BY commune, mois",
            $commune ? [$disease, $commune] : [$disease]);

        $climate = $health = [];
        foreach ($climateRows as $row) $climate[$row['commune']][$row['mois']] = (float) $row['v'];
        foreach ($healthRows as $row) $health[$row['commune']][$row['mois']] = (float) $row['v'];

        $byLag = array_fill(0, $maxLag + 1, []);
        $perCommune = [];
        foreach (array_intersect_key($climate, $health) as $name => $series) {
            foreach (CorrelationService::lags($series, $health[$name], $maxLag) as $result) {
                $byLag[$result['lag']][] = $result;
                if ($result['lag'] === $lag) {
                    $perCommune[] = ['commune' => $name, 'r' => $result['r'], 'p' => $result['p'], 'n' => $result['n']];
                }
            }
        }
        usort($perCommune, fn($a, $b) => abs($b['r'] ?? 0) <=> abs($a['r'] ?? 0));

        $lags = [];
        foreach ($byLag as $k => $results) $lags[] = ['lag' => $k] + CorrelationService::combine($results);
        $global = $lags[$lag];

        return [
            'variable' => $variable, 'maladie' => $disease, 'commune' => $commune,
            'max_lag' => $maxLag, 'lag' => $lag,
            'global' => ['r' => $global['r'], 'p' => $global['p'], 'n' => $global['n']],
            'lags' => $lags,
            'per_commune' => array_slice($perCommune, 0, 500),
            // Compatibilité avec l'ancien format.
            'coefficient' => $global['r'],
            'nb_observations' => $global['n'],
            'interpretation' => Statistics::describe($global['r'])
                . ($global['p'] !== null ? (CorrelationService::isSignificant($global['p']) ? ' (significative, p < 0,05)' : ' (non significative)') : ''),
        ];
    }

    /** Carte : dernière mesure climatique et cas du dernier mois disponible, par commune. */
    public function map(): array
    {
        $rows = $this->query('SELECT co.id, co.nom, co.district, co.region, co.latitude, co.longitude,
                cl.temperature, cl.precipitation, cl.humidite
            FROM communes co
            JOIN (SELECT commune, MAX(date) d FROM climat GROUP BY commune) last ON last.commune = co.nom
            JOIN climat cl ON cl.commune = last.commune AND cl.date = last.d
            WHERE co.latitude IS NOT NULL AND co.longitude IS NOT NULL
            ORDER BY co.nom');

        $month = $this->query("SELECT DATE_FORMAT(MAX(date), '%Y-%m-01') d FROM sante")[0]['d'] ?? null;
        $cases = [];
        if ($month) {
            foreach ($this->query('SELECT commune, SUM(nb_cas) total FROM sante WHERE date >= ? GROUP BY commune', [$month]) as $r) {
                $cases[$r['commune']] = (int) $r['total'];
            }
        }
        $max = $cases ? max($cases) : 0;

        $points = [];
        foreach ($rows as $row) {
            if (isset($points[$row['id']])) continue;
            $count = $cases[$row['nom']] ?? 0;
            $index = $max > 0 ? (int) round($count / $max * 100) : null;
            $points[$row['id']] = [
                'nom' => $row['nom'], 'district' => $row['district'], 'region' => $row['region'],
                'lat' => (float) $row['latitude'], 'lon' => (float) $row['longitude'],
                'temperature' => self::num($row['temperature']), 'precipitation' => self::num($row['precipitation']),
                'humidite' => self::num($row['humidite'], 0), 'cas' => $count, 'indice' => $index,
                'niveau' => $index === null ? 'inconnu' : Statistics::riskLevel($index),
            ];
        }

        return ['mois' => $month ? substr($month, 0, 7) : null, 'communes' => array_values($points)];
    }
}
