<?php
declare(strict_types=1);

use App\Services\SeriesCacheService;

/** Nécessite une base de TEST (DB_HOST, DB_NAME contenant « test », DB_USER, DB_PASS) ; sinon les tests sont ignorés. */
final class SeriesCacheServiceTest extends TestCase
{
    private PDO $pdo;
    private SeriesCacheService $cache;
    private int $a;
    private int $b;

    private function setUpDb(): void
    {
        $name = (string) getenv('DB_NAME');
        if ($name === '' || !str_contains($name, 'test') || getenv('DB_HOST') === false) {
            throw new TestSkipped('base de test non configurée (DB_HOST / DB_NAME contenant « test »)');
        }
        $this->pdo = App\Core\Database::pdo();
        foreach (['series_cache', 'climat', 'sante', 'communes'] as $t) $this->pdo->exec("DROP TABLE IF EXISTS $t");
        $this->pdo->exec((string) file_get_contents(__DIR__ . '/../../sql/schema.sql'));
        $this->pdo->exec("INSERT INTO communes (code, nom) VALUES ('A', 'Alpha'), ('B', 'Bêta')");
        $this->a = (int) $this->pdo->query("SELECT id FROM communes WHERE nom = 'Alpha'")->fetchColumn();
        $this->b = (int) $this->pdo->query("SELECT id FROM communes WHERE nom = 'Bêta'")->fetchColumn();
        SeriesCacheService::forget();
        $this->cache = new SeriesCacheService();
    }

    private function climate(string $commune, string $month, int $days, float $temp, float $rain): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO climat (commune, date, temperature, precipitation) VALUES (?, ?, ?, ?)');
        for ($d = 1; $d <= $days; $d++) $stmt->execute([$commune, sprintf('%s-%02d', $month, $d), $temp + $d % 2, $rain]);
    }

    private function health(string $commune, string $month, string $disease, int $cases): void
    {
        $this->pdo->prepare('INSERT INTO sante (commune, date, maladie, nb_cas) VALUES (?, ?, ?, ?)')
            ->execute([$commune, "$month-01", $disease, $cases]);
    }

    public function testRefreshAgregeParMois(): void
    {
        $this->setUpDb();
        $this->climate('Alpha', '2025-01', 30, 20.0, 2.0);   // moyenne 20,5 ; cumul 60
        $this->climate('Alpha', '2025-02', 10, 25.0, 1.0);   // mois partiel
        $this->health('Alpha', '2025-01', 'paludisme', 10);
        $this->health('Alpha', '2025-01', 'paludisme', 5);
        $this->health('Alpha', '2025-02', 'paludisme', 7);
        $this->health('Alpha', '2025-01', 'diarrhee', 3);
        $this->cache->refresh($this->a);

        $rain = $this->cache->getMonthlySeries($this->a, 'climat', 'precipitation');
        $this->assertSame(['2025-01' => 60.0, '2025-02' => 10.0], $rain, 'pluie = cumul');
        $temp = $this->cache->getMonthlySeries($this->a, 'climat', 'temperature');
        $this->assertSame(20.5, round($temp['2025-01'], 4), 'température = moyenne');
        $this->assertSame(['2025-01' => 60.0], $this->cache->getMonthlySeries($this->a, 'climat', 'precipitation', 20), 'mois partiel exclu');
        $this->assertSame(['2025-01' => 15.0, '2025-02' => 7.0], $this->cache->getMonthlySeries($this->a, 'sante', 'paludisme'));
        $this->assertSame(['2025-01' => 3.0], $this->cache->getMonthlySeries($this->a, 'sante', 'diarrhee'));
        $this->assertSame([], $this->cache->getMonthlySeries($this->a, 'sante', 'grippe'));
    }

    public function testRefreshReflecteModificationsEtSuppressions(): void
    {
        $this->setUpDb();
        $this->health('Alpha', '2025-01', 'paludisme', 10);
        $this->health('Alpha', '2025-02', 'paludisme', 20);
        $this->cache->refresh($this->a);
        $this->assertSame(['2025-01' => 10.0, '2025-02' => 20.0], $this->cache->getMonthlySeries($this->a, 'sante', 'paludisme'));

        $this->pdo->exec("UPDATE sante SET nb_cas = 99 WHERE date = '2025-01-01'");
        $this->pdo->exec("DELETE FROM sante WHERE date = '2025-02-01'");
        $this->cache->refresh($this->a);
        $this->assertSame(['2025-01' => 99.0], $this->cache->getMonthlySeries($this->a, 'sante', 'paludisme'));
        $this->cache->refresh($this->a); // idempotent
        $this->assertSame(['2025-01' => 99.0], $this->cache->getMonthlySeries($this->a, 'sante', 'paludisme'));
    }

    public function testRefreshNeToucheQuUneCommune(): void
    {
        $this->setUpDb();
        $this->health('Alpha', '2025-01', 'paludisme', 1);
        $this->health('Bêta', '2025-01', 'paludisme', 2);
        $this->cache->refresh($this->a);
        $this->cache->refresh($this->b);
        $this->pdo->exec("UPDATE sante SET nb_cas = 50 WHERE commune = 'Alpha'");
        $this->pdo->exec("UPDATE sante SET nb_cas = 60 WHERE commune = 'Bêta'");
        $this->cache->refreshByName('Alpha');
        $this->assertSame(50.0, $this->cache->getMonthlySeries($this->a, 'sante', 'paludisme')['2025-01']);
        $this->assertSame(2.0, $this->cache->getMonthlySeries($this->b, 'sante', 'paludisme')['2025-01'], 'Bêta inchangée');
        $this->cache->refreshByName('Inconnue'); // sans effet, sans erreur
    }

    public function testPremierRemplissageAutomatique(): void
    {
        $this->setUpDb();
        $this->health('Alpha', '2025-01', 'paludisme', 4);
        $this->health('Bêta', '2025-01', 'paludisme', 6);
        $this->health('Fantôme', '2025-01', 'paludisme', 100); // absente de la table communes : ignorée
        $bulk = $this->cache->getBulk('sante', 'paludisme'); // cache vide → reconstruit
        $this->assertSame(2, count($bulk));
        $this->assertSame(['nom' => 'Alpha', 'series' => ['2025-01' => 4.0]], $bulk[$this->a]);
        $totals = $this->cache->healthTotals(null, '2025-01');
        $this->assertSame([['mois' => '2025-01', 'maladie' => 'paludisme', 'total' => 10]], $totals);
        $this->assertSame([['mois' => '2025-01', 'maladie' => 'paludisme', 'total' => 6]], $this->cache->healthTotals($this->b, '2025-01'));
        $this->assertSame([], $this->cache->healthTotals($this->b, '2025-02'));
    }

    public function testRefreshAllEquivalentAuxRefreshIndividuels(): void
    {
        $this->setUpDb();
        $this->climate('Alpha', '2025-03', 31, 18.0, 3.0);
        $this->health('Alpha', '2025-03', 'grippe', 8);
        $this->cache->refresh($this->a);
        $single = $this->pdo->query('SELECT commune_id, source, indicator, `month`, `value`, n_days FROM series_cache ORDER BY 1,2,3,4')->fetchAll();
        $this->cache->refreshAll();
        $all = $this->pdo->query('SELECT commune_id, source, indicator, `month`, `value`, n_days FROM series_cache ORDER BY 1,2,3,4')->fetchAll();
        $this->assertSame($single, $all);
        $this->assertTrue(count($all) > 0);
    }

    public function testSourceEtIndicateurValides(): void
    {
        $this->setUpDb();
        $this->assertThrows(InvalidArgumentException::class, fn() => $this->cache->getMonthlySeries($this->a, 'autre', 'x'));
        $this->assertThrows(InvalidArgumentException::class, fn() => $this->cache->getMonthlySeries($this->a, 'climat', '1) --'));
    }
}
