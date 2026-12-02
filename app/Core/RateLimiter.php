<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Limitation globale du débit de l'API : N requêtes par minute et par IP (fenêtre fixe).
 * Compteur atomique en base (INSERT … ON DUPLICATE KEY UPDATE, compatible MySQL/MariaDB/TiDB).
 * Sans base, repli sur un fichier local à l'instance. Si le stockage est indisponible,
 * on laisse passer (fail-open) et on le journalise : la limitation ne doit pas couper le service.
 */
final class RateLimiter
{
    public const DEFAULT_LIMIT = 100;
    private const WINDOW = 60;

    public static function limit(): int
    {
        return max(1, Config::int('RATE_LIMIT_PER_MIN', self::DEFAULT_LIMIT));
    }

    /**
     * Enregistre une requête et indique si elle est autorisée.
     * @return array{allowed:bool, limit:int, remaining:int, retry_after:int}
     */
    public static function hit(string $ip, ?int $now = null): array
    {
        $now ??= time();
        $limit = self::limit();
        $bucket = intdiv($now, self::WINDOW);
        $key = substr(hash_hmac('sha256', 'rl|' . $ip, (string) Config::get('APP_SECRET', 'rl')), 0, 40);

        try {
            $count = self::count($key, $bucket);
        } catch (\Throwable $e) {
            Logger::warning('rate_limit_unavailable', ['error' => $e]);
            return ['allowed' => true, 'limit' => $limit, 'remaining' => $limit, 'retry_after' => 0];
        }

        return [
            'allowed'     => $count <= $limit,
            'limit'       => $limit,
            'remaining'   => max(0, $limit - $count),
            'retry_after' => ($bucket + 1) * self::WINDOW - $now,
        ];
    }

    private static function count(string $key, int $bucket): int
    {
        if (!Database::isConfigured()) return self::countInFile($key, $bucket);

        Database::ensureTechnicalTables();
        $pdo = Database::pdo();
        $pdo->prepare('INSERT INTO rate_limits (ip_key, bucket, hits) VALUES (?, ?, 1)
                       ON DUPLICATE KEY UPDATE hits = hits + 1')->execute([$key, $bucket]);
        $stmt = $pdo->prepare('SELECT hits FROM rate_limits WHERE ip_key = ? AND bucket = ?');
        $stmt->execute([$key, $bucket]);
        $hits = (int) $stmt->fetchColumn();

        // Purge des fenêtres échues, sur ~1 % des requêtes seulement.
        if (random_int(1, 100) === 1) {
            $pdo->prepare('DELETE FROM rate_limits WHERE bucket < ?')->execute([$bucket - 5]);
        }
        return $hits;
    }

    private static function countInFile(string $key, int $bucket): int
    {
        $file = sys_get_temp_dir() . '/rate-' . $key . '.json';
        $handle = @fopen($file, 'c+');
        if ($handle === false) throw new \RuntimeException('fichier de limitation inaccessible');
        try {
            flock($handle, LOCK_EX);
            $data = json_decode((string) stream_get_contents($handle), true);
            $hits = (is_array($data) && ($data['bucket'] ?? null) === $bucket) ? (int) $data['hits'] + 1 : 1;
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode(['bucket' => $bucket, 'hits' => $hits]));
            return $hits;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
