<?php
declare(strict_types=1);
use App\Services\AlertService;
use App\Services\SeriesCacheService;

final class AlertServiceTest extends TestCase
{
    private function db(): PDO
    {
        if(!str_contains((string)getenv('DB_NAME'),'test') || getenv('DB_HOST')===false) throw new TestSkipped('base MySQL de test non configurée');
        $pdo=App\Core\Database::pdo();
        foreach(['alerts','jobs','series_cache','climat','sante','communes'] as $t) $pdo->exec("DROP TABLE IF EXISTS $t");
        $pdo->exec((string)file_get_contents(__DIR__.'/../../sql/schema.sql'));
        $pdo->exec((string)file_get_contents(__DIR__.'/../../sql/migrations/005_jobs_alerts.sql'));
        SeriesCacheService::forget();
        return $pdo;
    }

    /** @return string[] 8 mois consécutifs se terminant $endOffset mois avant le mois courant. */
    private function months(int $endOffset): array
    {
        $out=[]; for($i=7;$i>=0;$i--) $out[]=date('Y-m',strtotime('first day of -'.($i+$endOffset).' months')); return $out;
    }

    private function seed(PDO $pdo,array $months,?array $climate=null): int
    {
        $pdo->exec("INSERT INTO communes(code,nom) VALUES('A','Alpha')"); $id=(int)$pdo->lastInsertId();
        $q=$pdo->prepare("INSERT INTO series_cache(commune_id,source,indicator,`month`,value,n_days) VALUES(?,?,?,?,?,?)");
        foreach($months as $i=>$m){
            $cases=$i<7?10.0+($i%2):100.0;
            $q->execute([$id,'sante','paludisme',$m,$cases,null]);
            if($climate!==null) $q->execute([$id,'climat','temperature',$m,$cases*0.5+$climate[$i],28]);
        }
        SeriesCacheService::forget();
        return $id;
    }

    public function testScanCreeUneAnomalieSansDoublon(): void
    {
        $pdo=$this->db(); $this->seed($pdo,$this->months(0));
        $s=new AlertService(); $a=$s->scan(); $b=$s->scan();
        $this->assertTrue($a['created']>=1); $this->assertSame(0,$b['created']);
        $list=$s->list(20,true); $this->assertTrue($list['total']>=1);
        $this->assertSame('anomaly',$list['alerts'][0]['type']);
        $this->assertSame('info',$list['alerts'][0]['severity']); // pas de climat : anomalie seule
    }

    public function testDonneesAnciennesNeDeclenchentPasDAlerte(): void
    {
        $pdo=$this->db(); $this->seed($pdo,$this->months(12));
        $this->assertSame(0,(new AlertService())->scan()['created']);
    }

    public function testCorrelationSignificativeEleveLaSeverite(): void
    {
        $pdo=$this->db(); $this->seed($pdo,$this->months(0),[0.1,-0.2,0.3,-0.1,0.2,0.0,-0.3,0.1]);
        $r=(new AlertService())->scan();
        $this->assertSame(1,$r['avec_correlation_significative']);
        $alert=(new AlertService())->list(5)['alerts'][0];
        $this->assertSame('warning',$alert['severity']); $this->assertSame('temperature',$alert['indicator']);
        $this->assertTrue($alert['p_value']!==null && $alert['p_value']<0.05);
        $this->assertSame(1,(int)$pdo->query('SELECT COUNT(*) FROM alerts')->fetchColumn()); // plus d'alerte « corrélation » séparée
    }
}
