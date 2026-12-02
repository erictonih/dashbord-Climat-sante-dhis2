<?php
declare(strict_types=1);

use App\Core\RateLimiter;

final class RateLimiterTest extends TestCase
{
    private function ip(): string { return 'test-' . bin2hex(random_bytes(6)); }

    public function testBloqueAuDelaDeLaLimite(): void
    {
        putenv('RATE_LIMIT_PER_MIN=3');
        try {
            $ip = $this->ip(); $now = 1_700_000_010;
            for ($i = 1; $i <= 3; $i++) {
                $r = RateLimiter::hit($ip, $now);
                $this->assertTrue($r['allowed'], "requête $i");
                $this->assertSame(3 - $i, $r['remaining']);
            }
            $r = RateLimiter::hit($ip, $now);
            $this->assertSame(false, $r['allowed']);
            $this->assertSame(0, $r['remaining']);
            $this->assertTrue($r['retry_after'] >= 1 && $r['retry_after'] <= 60);
        } finally { putenv('RATE_LIMIT_PER_MIN'); }
    }

    public function testFenetreSuivanteRepart(): void
    {
        putenv('RATE_LIMIT_PER_MIN=1');
        try {
            $ip = $this->ip(); $now = 1_700_000_010;
            $this->assertTrue(RateLimiter::hit($ip, $now)['allowed']);
            $this->assertSame(false, RateLimiter::hit($ip, $now)['allowed']);
            $this->assertTrue(RateLimiter::hit($ip, $now + 60)['allowed']);
        } finally { putenv('RATE_LIMIT_PER_MIN'); }
    }

    public function testIpIndependantes(): void
    {
        putenv('RATE_LIMIT_PER_MIN=1');
        try {
            $now = 1_700_000_010;
            $this->assertTrue(RateLimiter::hit($this->ip(), $now)['allowed']);
            $this->assertTrue(RateLimiter::hit($this->ip(), $now)['allowed']);
        } finally { putenv('RATE_LIMIT_PER_MIN'); }
    }

    public function testLimiteParDefaut(): void
    {
        $this->assertSame(100, RateLimiter::limit());
    }
}
