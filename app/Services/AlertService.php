<?php
declare(strict_types=1);
namespace App\Services;
use App\Core\Database;
use App\Domain\Correlation\CorrelationService;

/** Détecte les anomalies sanitaires z > 2 et les corrélations climat-santé significatives. */
final class AlertService
{
    private const MIN_HISTORY=6;
    private const CLIMATE=['temperature','precipitation'];
    public function __construct(){ Database::ensureTechnicalTables(); }

    public function scan(): array
    {
        $cache=new SeriesCacheService(); $pdo=Database::pdo();
        $insert=$pdo->prepare('INSERT IGNORE INTO alerts
            (fingerprint,type,severity,commune_id,commune,maladie,indicator,period,value,z_score,correlation,p_value,lag,message)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $created=$anomalies=$correlations=0;
        $diseases=$pdo->query("SELECT DISTINCT indicator FROM series_cache WHERE source='sante'")->fetchAll(\PDO::FETCH_COLUMN);
        foreach($pdo->query('SELECT id,nom FROM communes ORDER BY id')->fetchAll() as $co){
            $id=(int)$co['id']; $name=(string)$co['nom'];
            foreach($diseases as $disease){
                $health=$cache->getMonthlySeries($id,'sante',(string)$disease);
                if(count($health)<self::MIN_HISTORY+1) continue;
                ksort($health); $period=(string)array_key_last($health); $current=(float)$health[$period];
                $history=array_slice(array_values($health),-(self::MIN_HISTORY+1),self::MIN_HISTORY);
                $z=Statistics::zScore($current,array_sum($history)/count($history),Statistics::stdDev($history));
                if($z!==null && $z>2.0){
                    $fp=hash('sha256',"z|$id|$disease|$period");
                    $insert->execute([$fp,'anomaly','warning',$id,$name,$disease,'cas',$period,$current,round($z,4),null,null,null,
                        "Hausse inhabituelle des cas de $disease à $name ($period), z-score ".round($z,2)]);
                    $created+=$insert->rowCount(); $anomalies++;
                }
                foreach(self::CLIMATE as $variable){
                    $climate=$cache->getMonthlySeries($id,'climat',$variable,20);
                    if(!$climate) continue;
                    foreach(CorrelationService::lags($climate,$health,3) as $r){
                        if(!CorrelationService::isSignificant($r['p'])) continue;
                        $lag=(int)$r['lag']; $fp=hash('sha256',"corr|$id|$disease|$variable|$period|$lag");
                        $insert->execute([$fp,'correlation','info',$id,$name,$disease,$variable,$period,null,null,$r['r'],$r['p'],$lag,
                            "Corrélation significative à $name : $variable / $disease (lag $lag, p=".$r['p'].')']);
                        $created+=$insert->rowCount(); $correlations++;
                    }
                }
            }
        }
        return ['created'=>$created,'anomalies_detectees'=>$anomalies,'correlations_significatives'=>$correlations];
    }

    public function list(int $limit=50,bool $unreadOnly=false): array
    {
        $limit=max(1,min(200,$limit)); $where=$unreadOnly ? " WHERE status='unread'" : '';
        $pdo=Database::pdo(); $total=(int)$pdo->query("SELECT COUNT(*) FROM alerts$where")->fetchColumn();
        $rows=$pdo->query("SELECT id,type,severity,commune,maladie,indicator,period,value,z_score,correlation,p_value,lag,message,status,created_at
            FROM alerts$where ORDER BY created_at DESC,id DESC LIMIT $limit")->fetchAll();
        return ['alerts'=>$rows,'total'=>$total];
    }
}
