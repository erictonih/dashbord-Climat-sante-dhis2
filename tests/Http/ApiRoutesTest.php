<?php
declare(strict_types=1);
use App\Http\Api;
final class ApiRoutesTest extends TestCase
{
    public function testRoutesV1SepareesDesRoutesHistoriques(): void
    {
        $legacy = Api::routes();
        $v1 = Api::routesV1();
        $this->assertTrue(isset($v1['GET /api/v1/forecast']));
        $this->assertTrue(isset($v1['POST /api/v1/jobs/import']));
        $this->assertTrue(isset($v1['GET /api/v1/alerts']));
        $this->assertTrue(!isset($legacy['GET /api/v1/forecast']));
        $this->assertTrue(!isset($legacy['POST /api/v1/jobs/import']));
        $this->assertTrue(isset($legacy['GET /api/dashboard/summary']));
        $this->assertTrue(isset($legacy['POST /api/import/sante']));
    }
}
