<?php
declare(strict_types=1);
namespace App\Services;
use App\Core\Database;

/** File de travaux persistée en MySQL ; réservation atomique par SKIP LOCKED. */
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
    public function claim(string $worker,int $leaseSeconds=300): ?array
    {
        $pdo=Database::pdo(); $pdo->beginTransaction();
        try{
            $pdo->exec("UPDATE jobs SET status='failed',last_error='Lease expiré après le nombre maximal de tentatives',locked_at=NULL,locked_by=NULL,updated_at=CURRENT_TIMESTAMP
                WHERE status='running' AND attempts>=max_attempts AND locked_at<DATE_SUB(CURRENT_TIMESTAMP,INTERVAL ".max(30,min(3600,$leaseSeconds))." SECOND)");
            $q=$pdo->prepare("SELECT * FROM jobs WHERE
                ((status='pending' AND available_at<=CURRENT_TIMESTAMP AND attempts<max_attempts) OR
                 (status='running' AND attempts<max_attempts AND locked_at<DATE_SUB(CURRENT_TIMESTAMP,INTERVAL ? SECOND)))
                ORDER BY priority DESC,id ASC LIMIT 1 FOR UPDATE SKIP LOCKED");
            $q->execute([max(30,min(3600,$leaseSeconds))]); $job=$q->fetch();
            if(!$job){$pdo->commit();return null;}
            $pdo->prepare("UPDATE jobs SET status='running',attempts=attempts+1,locked_at=CURRENT_TIMESTAMP,locked_by=?,updated_at=CURRENT_TIMESTAMP WHERE id=?")
                ->execute([$worker,$job['id']]);
            $pdo->commit(); $job['id']=(int)$job['id']; $job['attempts']=(int)$job['attempts']+1;
            $job['payload']=json_decode((string)$job['payload'],true)?:[]; return $job;
        }catch(\Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
    }
    public function complete(int $id,array $result=[]): void
    {
        Database::pdo()->prepare("UPDATE jobs SET status='completed',result=?,locked_at=NULL,locked_by=NULL,last_error=NULL,updated_at=CURRENT_TIMESTAMP WHERE id=? AND status='running'")
            ->execute([json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$id]);
    }
    public function fail(int $id,string $error): void
    {
        $pdo=Database::pdo();$q=$pdo->prepare('SELECT attempts,max_attempts FROM jobs WHERE id=?');$q->execute([$id]);$r=$q->fetch();if(!$r)return;
        $terminal=(int)$r['attempts']>=(int)$r['max_attempts'];$delay=min(3600,15*(2**min(8,max(0,(int)$r['attempts']-1))));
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