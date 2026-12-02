<?php
declare(strict_types=1);
use App\Services\AlertService;
use App\Services\SeriesCacheService;

final class AlertServiceTest extends TestCase
{
    public function testScanCreeUneAnomalieSansDoublon(): void
    {
        if(!str_contains((string)getenv('DB_NAME'),'test') || getenv('DB_HOST')===false) throw new TestSkipped('base MySQL de test non configurée');
        $pdo=App\Core\Database::pdo();
        foreach(['alerts','jobs','series_cache','climat','sante','communes'] as $t) $pdo->exec("DROP TABLE IF EXISTS $t");
        $pdo->exec((string)file_get_contents(__DIR__.'/../../sql/schema.sql'));
        $pdo->exec((string)file_get_contents(__DIR__.'/../../sql/migrations/005_jobs_alerts.sql'));
        $pdo->exec("INSERT INTO communes(code,nom) VALUES('A','Alpha')"); $id=(int)$pdo->lastInsertId();
        $q=$pdo->prepare("INSERT INTO series_cache(commune_id,source,indicator,`month`,value) VALUES(?,'sante','paludisme',?,?)");
        for($i=1;$i<=7;$i++) $q->execute([$id,sprintf('2025-%02d',$i),10.0+($i%2)]);
        $q->execute([$id,'2025-08',100.0]); SeriesCacheService::forget();
        $s=new AlertService(); $a=$s->scan(); $b=$s->scan();
        $this->assertTrue($a['created']>=1); $this->assertSame(0,$b['created']);
        $list=$s->list(20,true); $this->assertTrue($list['total']>=1); $this->assertSame('anomaly',$list['alerts'][0]['type']);
    }
}
