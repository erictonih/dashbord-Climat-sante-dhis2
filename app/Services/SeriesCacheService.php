<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\Logger;
use PDO;

/**
 * Cache des séries MENSUELLES par commune (table series_cache), reconstruit à partir de `climat` et `sante`.
 * Les tableaux de bord lisent ce cache au lieu d'agréger des millions de lignes quotidiennes à chaque requête.
 * Climat : moyenne mensuelle (cumul pour precipitation/pluie) + nombre de jours mesurés. Santé : total de cas par maladie.
 * Les imports appellent refresh() après chaque commune ; une base vide de cache se remplit seule à la première lecture.
 */
final class SeriesCacheService
{
    public const SOURCES = ['climat', 'sante'];
    private const SUMMED = ['precipitation', 'pluie'];

    private static bool $warm = false;

    public function __construct()
    {
        Database::ensureTechnicalTables();
    }

    private static function aggregate(string $variable): string
    {
        return in_array($variable, self::SUMMED, true) ? 'SUM' : 'AVG';
    }

    private static function assertIndicator(string $source, string $indicator): void
    {
        if (!in_array($source, self::SOURCES, true)) {
            throw new \InvalidArgumentException("Source inconnue : $source");
        }
        if ($source === 'climat' && !in_array($indicator, DashboardService::CLIMATE_VARIABLES, true)) {
            throw new \InvalidArgumentException("Variable climatique inconnue : $indicator");
        }
    }

    /** Identifiant d'une commune par son nom (le plus petit en cas d'homonymes). */
    public function communeId(string $name): ?int
    {
        $stmt = Database::pdo()->prepare('SELECT MIN(id) FROM communes WHERE nom = ?');
        $stmt->execute([$name]);
        $id = $stmt->fetchColumn();
        return $id === false || $id === null ? null : (int) $id;
    }

    /** Reconstruit toutes les séries d'une commune (atomique). Sans effet si la commune n'existe pas (cache purgé). */
    public function refresh(int $communeId): void
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT nom FROM communes WHERE id = ?');
        $stmt->execute([$communeId]);
        $name = $stmt->fetchColumn();

        $own = !$pdo->inTransaction();
        if ($own) $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM series_cache WHERE commune_id = ?')->execute([$communeId]);
            if ($name !== false) {
                $id = (int) $communeId; // littéral : pas de marqueur typé dans un SELECT
                foreach (DashboardService::CLIMATE_VARIABLES as $variable) {
                    $agg = self::aggregate($variable);
                    $pdo->prepare("INSERT INTO series_cache (commune_id, source, indicator, `month`, `value`, n_days)
                        SELECT $id, 'climat', '$variable', DATE_FORMAT(date, '%Y-%m'), $agg($variable), COUNT($variable)
                        FROM climat WHERE commune = ? AND $variable IS NOT NULL GROUP BY DATE_FORMAT(date, '%Y-%m')")
                        ->execute([$name]);
                }
                $pdo->prepare("INSERT INTO series_cache (commune_id, source, indicator, `month`, `value`, n_days)
                    SELECT $id, 'sante', maladie, DATE_FORMAT(date, '%Y-%m'), SUM(nb_cas), NULL
                    FROM sante WHERE commune = ? GROUP BY maladie, DATE_FORMAT(date, '%Y-%m')")
                    ->execute([$name]);
            }
            if ($own) $pdo->commit();
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /** Pour les imports : le cache est dérivé, une panne ici ne doit pas faire échouer l'import. */
    public function refreshByName(string $name): void
    {
        try {
            $id = $this->communeId($name);
            if ($id !== null) $this->refresh($id);
        } catch (\Throwable $e) {
            Logger::warning('series_cache_refresh_failed', ['commune' => $name, 'error' => $e]);
        }
    }

    /** Reconstruction complète, en requêtes ensemblistes (une par variable, une pour la santé). */
    public function refreshAll(): void
    {
        $pdo = Database::pdo();
        $communes = '(SELECT nom, MIN(id) AS id FROM communes GROUP BY nom) x';
        $pdo->beginTransaction();
        try {
            $pdo->exec('DELETE FROM series_cache');
            foreach (DashboardService::CLIMATE_VARIABLES as $variable) {
                $agg = self::aggregate($variable);
                $pdo->exec("INSERT IGNORE INTO series_cache (commune_id, source, indicator, `month`, `value`, n_days)
                    SELECT x.id, 'climat', '$variable', DATE_FORMAT(c.date, '%Y-%m'), $agg(c.$variable), COUNT(c.$variable)
                    FROM climat c JOIN $communes ON x.nom = c.commune
                    WHERE c.$variable IS NOT NULL GROUP BY x.id, DATE_FORMAT(c.date, '%Y-%m')");
            }
            $pdo->exec("INSERT IGNORE INTO series_cache (commune_id, source, indicator, `month`, `value`, n_days)
                SELECT x.id, 'sante', s.maladie, DATE_FORMAT(s.date, '%Y-%m'), SUM(s.nb_cas), NULL
                FROM sante s JOIN $communes ON x.nom = s.commune
                GROUP BY x.id, s.maladie, DATE_FORMAT(s.date, '%Y-%m')");
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        self::$warm = true;
    }

    /** Premier remplissage : si le cache est entièrement vide, le construire. */
    private function warm(): void
    {
        if (self::$warm) return;
        if (Database::pdo()->query('SELECT 1 FROM series_cache LIMIT 1')->fetchColumn() === false) {
            $this->refreshAll();
        }
        self::$warm = true;
    }

    /** Oublie l'état « cache chaud » (tests). */
    public static function forget(): void
    {
        self::$warm = false;
    }

    /**
     * Série mensuelle d'une commune : « AAAA-MM » => valeur.
     * @param int $minDays climat : ignore les mois mesurés moins de $minDays jours
     * @return array<string,float>
     */
    public function getMonthlySeries(int $communeId, string $source, string $indicator, int $minDays = 0): array
    {
        return $this->getBulk($source, $indicator, $communeId, $minDays)[$communeId]['series'] ?? [];
    }

    /**
     * Séries de toutes les communes (ou d'une seule) pour un indicateur.
     * @return array<int,array{nom:string, series:array<string,float>}> indexé par identifiant de commune
     */
    public function getBulk(string $source, string $indicator, ?int $communeId = null, int $minDays = 0): array
    {
        self::assertIndicator($source, $indicator);
        $this->warm();
        $sql = 'SELECT sc.commune_id, co.nom, sc.`month`, sc.`value` FROM series_cache sc
            JOIN communes co ON co.id = sc.commune_id WHERE sc.source = ? AND sc.indicator = ?';
        $args = [$source, $indicator];
        if ($communeId !== null) { $sql .= ' AND sc.commune_id = ?'; $args[] = $communeId; }
        if ($minDays > 0) { $sql .= ' AND sc.n_days >= ?'; $args[] = $minDays; }
        $stmt = Database::pdo()->prepare($sql . ' ORDER BY sc.commune_id, sc.`month`');
        $stmt->execute($args);

        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $id = (int) $row['commune_id'];
            $out[$id]['nom'] = $row['nom'];
            $out[$id]['series'][$row['month']] = (float) $row['value'];
        }
        return $out;
    }

    /**
     * Cas par mois et par maladie depuis $fromMonth (« AAAA-MM »), pour une commune ou toutes.
     * @return list<array{mois:string, maladie:string, total:int}>
     */
    public function healthTotals(?int $communeId, string $fromMonth): array
    {
        $this->warm();
        $sql = "SELECT `month` AS mois, indicator AS maladie, SUM(`value`) AS total FROM series_cache
            WHERE source = 'sante' AND `month` >= ?";
        $args = [$fromMonth];
        if ($communeId !== null) { $sql .= ' AND commune_id = ?'; $args[] = $communeId; }
        $stmt = Database::pdo()->prepare($sql . ' GROUP BY `month`, indicator ORDER BY `month`, indicator');
        $stmt->execute($args);
        return array_map(fn($r) => ['mois' => $r['mois'], 'maladie' => $r['maladie'], 'total' => (int) round((float) $r['total'])],
            $stmt->fetchAll());
    }
}
