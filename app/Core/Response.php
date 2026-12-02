<?php
declare(strict_types=1);

namespace App\Core;

final class Response
{
    /** En-têtes de sécurité communs à toutes les réponses dynamiques. */
    public static function securityHeaders(): void
    {
        header_remove('X-Powered-By');
        header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; "
            . "style-src-attr 'unsafe-inline'; img-src 'self' data: https://tile.openstreetmap.org; "
            . "font-src 'self'; connect-src 'self'; object-src 'none'; base-uri 'none'; "
            . "form-action 'self'; frame-ancestors 'none'");
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        // OpenStreetMap exige un Referer : seule l'origine est transmise aux sites tiers.
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=()');
        header('Cross-Origin-Opener-Policy: same-origin');
        header('X-Robots-Tag: noindex, nofollow');
        header('Cache-Control: no-store');
        if (!Config::isLocal()) {
            header('Strict-Transport-Security: max-age=63072000; includeSubDomains');
        }
    }

    /**
     * Construit une réponse JSON sans rien émettre (testable).
     * ETag = hash du corps ; 304 sans corps si If-None-Match correspond (réponses 200 uniquement).
     * @return array{status:int, headers:array<string,string>, body:string}
     */
    public static function buildJson(array $data, int $status = 200, int $cache = 0, ?string $ifNoneMatch = null, bool $legacy = false): array
    {
        $requestId = Request::requestId();
        $meta = is_array($data['meta'] ?? null) ? $data['meta'] : [];
        $meta['request_id'] = $requestId;
        $data['meta'] = $meta;
        $body = (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $headers = ['Content-Type' => 'application/json; charset=utf-8', 'X-Request-ID' => $requestId];
        if ($legacy) $headers['Sunset'] = 'Fri, 31 Dec 2027 23:59:59 GMT';
        if ($cache > 0 && $status === 200) {
            $headers['Cache-Control'] = "private, max-age=$cache, stale-while-revalidate=" . ($cache * 5);
            $headers['Vary'] = 'Cookie';
        }
        if ($status === 200) {
            // L'identifiant de requête est volatil : exclure meta.request_id du validateur.
            $etagData = $data;
            unset($etagData['meta']['request_id']);
            $etagBody = (string) json_encode($etagData, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            $etag = '"' . substr(hash('sha256', $etagBody), 0, 32) . '"';
            $headers['ETag'] = $etag;
            if ($ifNoneMatch !== null && self::etagMatches($ifNoneMatch, $etag)) {
                return ['status' => 304, 'headers' => $headers, 'body' => ''];
            }
        }
        return ['status' => $status, 'headers' => $headers, 'body' => $body];
    }

    /** Comparaison faible (RFC 9110) : « * », liste séparée par des virgules, préfixe W/ ignoré. */
    private static function etagMatches(string $header, string $etag): bool
    {
        if (trim($header) === '*') return true;
        foreach (explode(',', $header) as $candidate) {
            $candidate = trim($candidate);
            if (str_starts_with($candidate, 'W/')) $candidate = substr($candidate, 2);
            if (hash_equals($etag, $candidate)) return true;
        }
        return false;
    }

    /** @param int $cache Durée (s) de mise en cache privée dans le navigateur. */
    public static function json(array $data, int $status = 200, int $cache = 0, bool $legacy = false): void
    {
        $response = self::buildJson($data, $status, $cache, $_SERVER['HTTP_IF_NONE_MATCH'] ?? null, $legacy);
        http_response_code($response['status']);
        foreach ($response['headers'] as $name => $value) header("$name: $value");
        echo $response['body'];
    }

    public static function redirect(string $to): void
    {
        http_response_code(303);
        header('Location: ' . $to);
    }
}
