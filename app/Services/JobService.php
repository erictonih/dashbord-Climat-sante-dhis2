<?php
declare(strict_types=1);
namespace App\Services;
use App\Core\Database;

/** File de travaux persistée en MySQL ; réservation optimiste (compatible TiDB). */
final class JobService
{
    public function __construct() { Database::ensureTechnicalTables(); }
    public function enqueue(string $type,array $payload=[],?string $dedupeKey=null,int $maxAttempts=5): int
    {
        if(!in_array($type,['health_import','climate_import','mapping'],true)) throw new \InvalidArgumentException('Type de job inconnu.');
        $json=json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $q=Database::pdo()->prepare('INSERT INTO jobs(type,payload,dedupe_key,max_attempts) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)');
        $q->execute([$type,$json,$dedupeKey,max(1,min(10,$maxAttempts))]); return (int)Database::pdo()->lastInsertId();
    }
    /**
     * Réserve le prochain job. Réservation optimiste (compare-and-swap sur `attempts`) :
     * TiDB ignore silencieusement « FOR UPDATE SKIP LOCKED », on ne s'y fie donc pas.
     * Deux workers peuvent lire le même candidat, un seul gagne l'UPDATE conditionnel.
     */
    public function claim(string $worker,int $leaseSeconds=300): ?array
    {
        $pdo=Database::pdo(); $lease=max(30,min(3600,$leaseSeconds));
        $pdo->exec("UPDATE jobs SET status='failed',last_error='Lease expiré après le nombre maximal de tentatives',locked_at=NULL,locked_by=NULL,updated_at=CURRENT_TIMESTAMP
            WHERE status='running' AND attempts>=max_attempts AND locked_at<DATE_SUB(CURRENT_TIMESTAMP,INTERVAL $lease SECOND)");
        $select=$pdo->prepare("SELECT * FROM jobs WHERE
            ((status='pending' AND available_at<=CURRENT_TIMESTAMP AND attempts<max_attempts) OR
             (status='running' AND attempts<max_attempts AND locked_at<DATE_SUB(CURRENT_TIMESTAMP,INTERVAL $lease SECOND)))
            ORDER BY priority DESC,id ASC LIMIT 1");
        $take=$pdo->prepare("UPDATE jobs SET status='running',attempts=attempts+1,locked_at=CURRENT_TIMESTAMP,locked_by=?,updated_at=CURRENT_TIMESTAMP
            WHERE id=? AND attempts=? AND (status='pending' OR (status='running' AND locked_at<DATE_SUB(CURRENT_TIMESTAMP,INTERVAL $lease SECOND)))");
        for($try=0;$try<5;$try++){
            $select->execute(); $job=$select->fetch();
            if(!$job) return null;
            $take->execute([$worker,$job['id'],$job['attempts']]);
            if($take->rowCount()!==1) continue; // un autre worker a gagné : on relit
            $job['id']=(int)$job['id']; $job['attempts']=(int)$job['attempts']+1;
            $job['payload']=json_decode((string)$job['payload'],true)?:[]; return $job;
        }
        return null;
    }
    /** Rejoue une fois une opération victime d'un deadlock InnoDB (SQLSTATE 40001) ou d'un verrou expiré. */
    private function retry(callable $fn): void
    {
        try { $fn(); }
        catch(\PDOException $e){ if(!in_array((string)$e->getCode(),['40001','HY000'],true)) throw $e; usleep(random_int(20000,80000)); $fn(); }
    }
    public function complete(int $id,array $result=[]): void
    {
        $json=json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $this->retry(fn()=>Database::pdo()->prepare("UPDATE jobs SET status='completed',result=?,locked_at=NULL,locked_by=NULL,last_error=NULL,updated_at=CURRENT_TIMESTAMP WHERE id=? AND status='running'")
            ->execute([$json,$id]));
    }
    /** @param bool $retryable false : erreur définitive (configuration, droits…), aucune nouvelle tentative. */
    public function fail(int $id,string $error,bool $retryable=true): void
    {
        $pdo=Database::pdo();$q=$pdo->prepare('SELECT attempts,max_attempts FROM jobs WHERE id=?');$q->execute([$id]);$r=$q->fetch();if(!$r)return;
        $terminal=!$retryable||(int)$r['attempts']>=(int)$r['max_attempts'];$delay=min(3600,15*(2**min(8,max(0,(int)$r['attempts']-1))));
        $sql=$terminal?"UPDATE jobs SET status='failed',locked_at=NULL,locked_by=NULL,last_error=?,updated_at=CURRENT_TIMESTAMP WHERE id=?"
          :"UPDATE jobs SET status='pending',available_at=DATE_ADD(CURRENT_TIMESTAMP,INTERVAL $delay SECOND),locked_at=NULL,locked_by=NULL,last_error=?,updated_at=CURRENT_TIMESTAMP WHERE id=?";
        $pdo->prepare($sql)->execute([mb_substr($error,0,2000),$id]);
    }
    public function find(int $id): ?array
    {
        $q=Database::pdo()->prepare('SELECT id,type,status,attempts,max_attempts,available_at,last_error,created_at,updated_at FROM jobs WHERE id=?');
        $q->execute([$id]);return $q->fetch()?:null;
    }
}