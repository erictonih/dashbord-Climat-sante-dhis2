<?php
declare(strict_types=1);
use App\Services\JobService;

final class JobServiceTest extends TestCase
{
    private function db(): PDO
    {
        if(!str_contains((string)getenv('DB_NAME'),'test') || getenv('DB_HOST')===false) throw new TestSkipped('base MySQL de test non configurée');
        $pdo=App\Core\Database::pdo(); $pdo->exec('DROP TABLE IF EXISTS jobs');
        $pdo->exec((string)file_get_contents(__DIR__.'/../../sql/migrations/005_jobs_alerts.sql')); return $pdo;
    }
    public function testEnqueueEtDeduplication(): void
    {
        $this->db(); $s=new JobService(); $a=$s->enqueue('mapping',['offset'=>0],'dedupe-test'); $b=$s->enqueue('mapping',['offset'=>5],'dedupe-test');
        $this->assertSame($a,$b); $this->assertSame('pending',$s->find($a)['status']);
    }
    public function testClaimComplete(): void
    {
        $this->db(); $s=new JobService(); $id=$s->enqueue('mapping',['limit'=>5]); $job=$s->claim('worker-test');
        $this->assertSame($id,$job['id']); $this->assertSame(1,$job['attempts']); $this->assertSame(null,$s->claim('worker-other'));
        $s->complete($id,['ok'=>true]); $this->assertSame('completed',$s->find($id)['status']);
    }
    public function testFailProgrammeUneNouvelleTentative(): void
    {
        $this->db(); $s=new JobService(); $id=$s->enqueue('mapping',[],null,2); $s->claim('worker-test'); $s->fail($id,'erreur simulée');
        $this->assertSame('pending',$s->find($id)['status']); $this->assertSame('erreur simulée',$s->find($id)['last_error']);
    }
    public function testErreurDefinitiveNeEstPasRetentee(): void
    {
        $this->db(); $s=new JobService(); $id=$s->enqueue('mapping',[]); $s->claim('w'); $s->fail($id,'identifiants refusés',false);
        $this->assertSame('failed',$s->find($id)['status']); $this->assertSame(null,$s->claim('w2'));
    }
    public function testJobEnCoursNEstPasRepris(): void
    {
        $pdo=$this->db(); $s=new JobService(); $s->enqueue('mapping',[]);
        $this->assertTrue($s->claim('w1')!==null); $this->assertSame(null,$s->claim('w2'));
        // lease expiré : le job est repris, avec une tentative de plus
        $pdo->exec("UPDATE jobs SET locked_at=DATE_SUB(CURRENT_TIMESTAMP,INTERVAL 1 HOUR)");
        $again=$s->claim('w2'); $this->assertSame(2,$again['attempts']);
    }
}
