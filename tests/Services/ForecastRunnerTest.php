<?php
declare(strict_types=1);

use App\Core\HttpError;
use App\Services\ForecastRunner;
use App\Services\SeriesCacheService;

/** Nécessite une base de TEST ; sinon ignoré. */
final class ForecastRunnerTest extends TestCase
{
    private PDO $pdo;

    private function setUpDb(): void
    {
        $name = (string) getenv('DB_NAME');
        if ($name === '' || !str_contains($name, 'test') || getenv('DB_HOST') === false) {
            throw new TestSkipped('base de test non configurée');
        }
        $this->pdo = App\Core\Database::pdo();
        foreach (['forecast_results', 'series_cache', 'climat', 'sante', 'communes'] as $t) $this->pdo->exec("DROP TABLE IF EXISTS $t");
        $this->pdo->exec((string) file_get_contents(__DIR__ . '/../../sql/schema.sql'));
        $this->pdo->exec("INSERT INTO communes (code, nom) VALUES ('A', 'Alpha'), ('B', 'Bêta')");
        $h = $this->pdo->prepare('INSERT INTO sante (commune, date, maladie, nb_cas) VALUES (?, ?, ?, ?)');
        for ($i = 0; $i < 30; $i++) {
            $date = date('Y-m-01', strtotime("2023-01-01 +$i month"));
            $h->execute(['Alpha', $date, 'paludisme', 50 + ($i * 7) % 23]);
            $h->execute(['Bêta', $date, 'paludisme', 20 + ($i * 5) % 11]);
        }
        SeriesCacheService::forget();
    }

    public function testPrevisionPersisteEtRemplaceLaPrecedente(): void
    {
        $this->setUpDb();
        $runner = new ForecastRunner();
        $r = $runner->run('Alpha', 'paludisme', 6);
        $this->assertSame(6, count($r['previsions']));
        $this->assertSame('Alpha', $r['commune']);
        $id = (int) $this->pdo->query("SELECT id FROM communes WHERE nom = 'Alpha'")->fetchColumn();
        $this->assertSame(6, (int) $this->pdo->query("SELECT COUNT(*) FROM forecast_results WHERE commune_id = $id")->fetchColumn());

        $runner->run('Alpha', 'paludisme', 3); // remplace, ne s'accumule pas
        $this->assertSame(3, (int) $this->pdo->query("SELECT COUNT(*) FROM forecast_results WHERE commune_id = $id AND maladie = 'paludisme'")->fetchColumn());
        $row = $this->pdo->query("SELECT origin, horizon, n_train, n_test, rmse FROM forecast_results WHERE commune_id = $id ORDER BY horizon LIMIT 1")->fetch();
        $this->assertSame('2025-06', $row['origin']);
        $this->assertSame(1, (int) $row['horizon']);
        $this->assertTrue((int) $row['n_train'] > 0 && (int) $row['n_test'] > 0 && $row['rmse'] !== null);
    }

    public function testToutesCommunesAdditionneLesCas(): void
    {
        $this->setUpDb();
        $r = (new ForecastRunner())->run(null, 'paludisme', 2);
        $last = end($r['historique']);
        $expected = $this->pdo->query("SELECT SUM(nb_cas) FROM sante WHERE date = '2025-06-01'")->fetchColumn();
        $this->assertSame((float) $expected, (float) $last['valeur']);
        $this->assertSame(1, (int) $this->pdo->query('SELECT COUNT(DISTINCT commune_id) FROM forecast_results')->fetchColumn());
        $this->assertSame(0, (int) $this->pdo->query('SELECT commune_id FROM forecast_results LIMIT 1')->fetchColumn());
    }

    public function testCommuneInconnueEtMaladieSansDonnees(): void
    {
        $this->setUpDb();
        $runner = new ForecastRunner();
        $this->assertThrows(HttpError::class, fn() => $runner->run('Nulle', 'paludisme', 3), 404);
        $r = $runner->run('Alpha', 'grippe', 3);
        $this->assertSame([], $r['previsions']);
        $this->assertSame(null, $r['mae']);
        $this->assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM forecast_results WHERE maladie = 'grippe'")->fetchColumn());
    }
}
