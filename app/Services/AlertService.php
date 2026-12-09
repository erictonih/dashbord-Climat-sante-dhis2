<?php
declare(strict_types=1);
namespace App\Services;
use App\Core\Database;
use App\Domain\Correlation\CorrelationService;

/** Détecte les anomalies sanitaires récentes (z > 2) et y associe la corrélation climat-santé significative, s'il y en a une. */
final class AlertService
{
    private const MIN_HISTORY=6;
    private const MAX_AGE_MONTHS=3;
    private const CLIMATE=['temperature','precipitation'];
    public function __construct(){ Database::ensureTechnicalTables(); }

    /**
     * Une alerte = hausse inhabituelle (z > 2) du dernier mois sanitaire RÉCENT d'une commune.
     * Si une corrélation climat-santé significative existe pour cette commune et cette maladie,
     * l'alerte la porte et passe en « warning » ; sinon elle reste « info ».
     * Séries chargées en bloc (une requête par indicateur), corrélations calculées pour les seules anomalies.
     */
    public function scan(): array
    {
        $cache=new SeriesCacheService(); $pdo=Database::pdo();
        $insert=$pdo->prepare('INSERT IGNORE INTO alerts
            (fingerprint,type,severity,commune_id,commune,maladie,indicator,period,value,z_score,correlation,p_value,`lag`,message)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $oldest=date('Y-m',strtotime('first day of -'.self::MAX_AGE_MONTHS.' months'));
        $created=$anomalies=$correlated=0;
        $climate=[]; foreach(self::CLIMATE as $v) $climate[$v]=$cache->getBulk('climat',$v,null,20);
        $diseases=$pdo->query("SELECT DISTINCT indicator FROM series_cache WHERE source='sante'")->fetchAll(\PDO::FETCH_COLUMN);
        foreach($diseases as $disease){
            foreach($cache->getBulk('sante',(string)$disease) as $id=>$entry){
                $health=$entry['series']; if(count($health)<self::MIN_HISTORY+1) continue;
                ksort($health); $period=(string)array_key_last($health);
                if($period<$oldest) continue; // données trop anciennes : pas d'alerte « actuelle »
                $current=(float)$health[$period];
                $history=array_slice(array_values($health),-(self::MIN_HISTORY+1),self::MIN_HISTORY);
                $z=Statistics::zScore($current,array_sum($history)/count($history),Statistics::stdDev($history));
                if($z===null || $z<=2.0) continue;
                $best=null; // corrélation significative la plus forte (p minimale)
                foreach(self::CLIMATE as $variable){
                    $series=$climate[$variable][$id]['series']??null; if(!$series) continue;
                    foreach(CorrelationService::lags($series,$health,3) as $r){
                        if(!CorrelationService::isSignificant($r['p'])) continue;
                        if($best===null || $r['p']<$best['p']) $best=$r+['variable'=>$variable];
                    }
                }
                $name=(string)$entry['nom'];
                $message="Hausse inhabituelle des cas de $disease à $name ($period), z-score ".round($z,2);
                if($best){ $message.=" ; corrélation climatique significative : {$best['variable']} (lag {$best['lag']}, r=".round($best['r'],2).', p='.round($best['p'],4).')'; $correlated++; }
                $insert->execute([hash('sha256',"z|$id|$disease|$period"),'anomaly',$best?'warning':'info',$id,$name,$disease,$best['variable']??'cas',$period,$current,round($z,4),
                    $best['r']??null,$best['p']??null,$best?(int)$best['lag']:null,mb_substr($message,0,500)]);
                $created+=$insert->rowCount(); $anomalies++;
            }
        }
        return ['created'=>$created,'anomalies_detectees'=>$anomalies,'avec_correlation_significative'=>$correlated];
    }

    public function list(int $limit=50,bool $unreadOnly=false): array
    {
        $limit=max(1,min(200,$limit)); $where=$unreadOnly ? " WHERE status='unread'" : '';
        $pdo=Database::pdo(); $total=(int)$pdo->query("SELECT COUNT(*) FROM alerts$where")->fetchColumn();
        $rows=$pdo->query("SELECT id,type,severity,commune,maladie,indicator,period,value,z_score,correlation,p_value,`lag`,message,status,created_at
            FROM alerts$where ORDER BY created_at DESC,id DESC LIMIT $limit")->fetchAll();
        return ['alerts'=>$rows,'total'=>$total];
    }
}
