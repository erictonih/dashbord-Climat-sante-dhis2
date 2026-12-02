<?php
declare(strict_types=1);
namespace App\Services;
use App\Core\Config;
use App\Core\Database;
use App\Core\HttpError;
use App\Core\Logger;

/** Les crons alimentent la file ; le worker exécute les lots en dehors de la requête de planification. */
final class CronRunner
{
    public function run(string $job): array
    {
        $queue=new JobService(); $today=date('Y-m-d');
        $payload=match($job){
            'mapping'=>['limit'=>20,'offset'=>0,'level'=>Config::int('DHIS2_NIVEAU_COMMUNE',0) ?: null],
            'sante'=>['periods'=>HealthImport::months(date('Ym',strtotime('first day of last month')),date('Ym')),'limit'=>20,'offset'=>0],
            'climat'=>['start'=>date('Ymd',strtotime('-10 days')),'end'=>date('Ymd'),'limit'=>10,'offset'=>0,'onlyMapped'=>true],
            'climat-complet'=>['start'=>date('Ymd',strtotime('-10 days')),'end'=>date('Ymd'),'limit'=>10,'offset'=>0,'onlyMapped'=>false],
            default=>throw new \InvalidArgumentException('Cron inconnu.')
        };
        $type=match($job){'mapping'=>'mapping','sante'=>'health_import',default=>'climate_import'};
        $id=$queue->enqueue($type,$payload,"cron:$job:$today");
        return ['tache'=>$job,'job_id'=>$id,'status'=>'enqueued'];
    }

    /** Erreurs qu'une nouvelle tentative ne corrigera pas. */
    private const PERMANENT=['dhis2_not_configured','dhis2_insecure','dhis2_auth','dhis2_forbidden','dhis2_not_found'];

    private static function isPermanent(\Throwable $e): bool
    {
        return $e instanceof \InvalidArgumentException || ($e instanceof HttpError && in_array($e->errorCode,self::PERMANENT,true));
    }

    /** Traite des jobs jusqu'à épuisement de la file, de $limit jobs ou du budget de temps (s). */
    public function work(int $limit=20,?int $budget=null): array
    {
        $pdo=Database::pdo(); $started=microtime(true);
        $budget??=Config::int('CRON_WORKER_BUDGET',35);
        if((int)$pdo->query("SELECT GET_LOCK('cron_worker',1)")->fetchColumn()!==1) return ['worker'=>'busy','processed'=>0];
        $processed=$failed=0; $worker=gethostname().':'.bin2hex(random_bytes(6));
        try{
            $jobs=new JobService();
            while($processed+$failed<max(1,min(50,$limit)) && microtime(true)-$started<$budget){
                $job=$jobs->claim($worker); if($job===null) break;
                try{$result=$this->execute($job,$jobs);$jobs->complete($job['id'],$result);$processed++;}
                catch(\Throwable $e){$jobs->fail($job['id'],$e->getMessage(),!self::isPermanent($e));Logger::error('job_failed', ['job_id'=>$job['id'],'permanent'=>self::isPermanent($e),'error'=>$e]);$failed++;}
            }
            try{$alerts=(new AlertService())->scan();}catch(\Throwable $e){Logger::error('alert_scan_failed', ['error'=>$e]);$alerts=['error'=>'scan_failed'];}
            return ['worker'=>'ok','processed'=>$processed,'failed'=>$failed,'duration_ms'=>(int)round((microtime(true)-$started)*1000),'alerts'=>$alerts];
        }finally{$pdo->query("SELECT RELEASE_LOCK('cron_worker')");}
    }

    private function execute(array $job, JobService $jobs): array
    {
        $p=$job['payload']; $offset=(int)($p['offset']??0); $limit=(int)($p['limit']??20);
        $r=match($job['type']){
            'health_import'=>(new HealthImport())->run($p['periods'],$limit,$offset,$p['commune']??null),
            'climate_import'=>(new ClimateImport())->run($p['start'],$p['end'],$limit,$offset,$p['commune']??null,(bool)($p['onlyMapped']??false)),
            'mapping'=>(new MappingService())->auto($limit,$offset,isset($p['level'])?(int)$p['level']:null),
            default=>throw new \RuntimeException('Type de job non pris en charge.')
        };
        if(isset($r['lot']) && !$r['lot']['termine']){$next=$p;$next['offset']=(int)$r['lot']['suivant'];$jobs->enqueue((string)$job['type'],$next);}
        return ['lot'=>$r['lot']??null,'resultats'=>$r['resultats']??null];
    }
}