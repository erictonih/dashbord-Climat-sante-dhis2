<?php
declare(strict_types=1);

use App\Core\Logger;

final class LoggerTest extends TestCase
{
    /** @return array<int,array> */
    private function capture(callable $fn): array
    {
        $lines = [];
        Logger::setSink(function (string $line) use (&$lines): void { $lines[] = $line; });
        try { $fn(); } finally { Logger::setSink(null); }
        return array_map(fn($l) => json_decode($l, true), $lines);
    }

    public function testLigneJsonStructuree(): void
    {
        [$r] = $this->capture(fn() => Logger::info('request', ['method' => 'GET', 'status' => 200, 'duration_ms' => 12]));
        $this->assertSame('info', $r['level']);
        $this->assertSame('request', $r['event']);
        $this->assertSame(200, $r['status']);
        $this->assertSame(12, $r['duration_ms']);
        $this->assertTrue(is_string($r['request_id']) && $r['request_id'] !== '');
        $this->assertTrue(strtotime($r['ts']) !== false);
    }

    public function testMasqueLesDonneesSensibles(): void
    {
        [$r] = $this->capture(fn() => Logger::warning('x', [
            'mot_de_passe' => 'abc', 'DHIS2_TOKEN' => 't', 'headers' => ['Authorization' => 'Bearer z', 'Accept' => 'json'],
        ]));
        $this->assertSame('[masqué]', $r['DHIS2_TOKEN']);
        $this->assertSame('[masqué]', $r['headers']['Authorization']);
        $this->assertSame('json', $r['headers']['Accept']);
        $this->assertTrue(!str_contains(json_encode($r), 'Bearer z'));
    }

    public function testExceptionSerialisee(): void
    {
        [$r] = $this->capture(fn() => Logger::error('boom', ['error' => new RuntimeException('détail')]));
        $this->assertSame('RuntimeException: détail', $r['error']);
    }

    public function testUtf8InvalideNeCasseRien(): void
    {
        [$r] = $this->capture(fn() => Logger::info('x', ['v' => "ok\xff"]));
        $this->assertSame('x', $r['event']);
    }
}
