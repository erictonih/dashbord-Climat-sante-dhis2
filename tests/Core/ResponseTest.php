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
        $this->assertSame('{"success":true,"x":1}', $r['body']);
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

    public function testCachePriveSeulementSur200(): void
    {
        $this->assertSame('private, max-age=60, stale-while-revalidate=300',
            Response::buildJson([], 200, 60)['headers']['Cache-Control']);
    }
}
