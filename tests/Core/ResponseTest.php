<?php
declare(strict_types=1);

use App\Core\Response;

final class ResponseTest extends TestCase
{
    public function testEtagPresentSur200(): void
    {
        $r = Response::buildJson(['success' => true, 'x' => 1]);
        $this->assertSame(200, $r['status']);
        $this->assertTrue(preg_match('/^"[0-9a-f]{32}"$/', $r['headers']['ETag']) === 1);
        $decoded = json_decode($r['body'], true);
        $this->assertSame(true, $decoded['success']);
        $this->assertSame(1, $decoded['x']);
        $this->assertTrue(preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $decoded['meta']['request_id']) === 1);
        $this->assertSame($decoded['meta']['request_id'], $r['headers']['X-Request-ID']);
    }

    public function testEtagStableEtDependantDuCorps(): void
    {
        $a = Response::buildJson(['x' => 1])['headers']['ETag'];
        $this->assertSame($a, Response::buildJson(['x' => 1])['headers']['ETag']);
        $this->assertTrue($a !== Response::buildJson(['x' => 2])['headers']['ETag']);
    }

    public function test304SiIfNoneMatchCorrespond(): void
    {
        $etag = Response::buildJson(['x' => 1])['headers']['ETag'];
        $r = Response::buildJson(['x' => 1], 200, 0, $etag);
        $this->assertSame(304, $r['status']);
        $this->assertSame('', $r['body']);
        $this->assertSame($etag, $r['headers']['ETag']);
    }

    public function test304AvecListeEtValidateurFaible(): void
    {
        $etag = Response::buildJson(['x' => 1])['headers']['ETag'];
        $this->assertSame(304, Response::buildJson(['x' => 1], 200, 0, '"autre", W/' . $etag)['status']);
        $this->assertSame(304, Response::buildJson(['x' => 1], 200, 0, '*')['status']);
    }

    public function testPas304SiEtagDifferent(): void
    {
        $r = Response::buildJson(['x' => 1], 200, 0, '"0000"');
        $this->assertSame(200, $r['status']);
        $this->assertTrue($r['body'] !== '');
    }

    public function testErreursSansEtagNiCache(): void
    {
        $r = Response::buildJson(['success' => false], 422, 60, '*');
        $this->assertSame(422, $r['status']);
        $this->assertTrue(!isset($r['headers']['ETag']) && !isset($r['headers']['Cache-Control']));
    }

    public function testEtagIgnoreRequestIdEtSunsetLegacy(): void
    {
        App\Core\Request::reset();
        $a = Response::buildJson(['x' => 1])['headers']['ETag'];
        App\Core\Request::reset();
        $b = Response::buildJson(['x' => 1])['headers']['ETag'];
        $this->assertSame($a, $b);
        $legacy = Response::buildJson(['success' => true], 200, 0, null, true);
        $this->assertSame('Fri, 31 Dec 2027 23:59:59 GMT', $legacy['headers']['Sunset']);
        $this->assertTrue(!isset(Response::buildJson(['success' => true])['headers']['Sunset']));
    }

    public function testCachePriveSeulementSur200(): void
    {
        $this->assertSame('private, max-age=60, stale-while-revalidate=300',
            Response::buildJson([], 200, 60)['headers']['Cache-Control']);
    }
}
