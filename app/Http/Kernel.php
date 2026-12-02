<?php
declare(strict_types=1);

namespace App\Http;

use App\Core\Auth;
use App\Core\Config;
use App\Core\HttpError;
use App\Core\Logger;
use App\Core\RateLimiter;
use App\Core\Request;
use App\Core\Response;
use App\Services\CronRunner;

/** Routage : tout est protégé par défaut ; seules /login et /cron/* ont leur propre contrôle. */
final class Kernel
{
    private const PAGES = [
        '/'             => ['dashboard', 'Tableau de bord'],
        '/carte'        => ['carte', 'Carte des risques'],
        '/analyses'     => ['analyses', 'Analyses climat-santé'],
        '/previsions'   => ['previsions', 'Prévisions sanitaires'],
        '/imports'      => ['imports', 'Imports de données'],
        '/communes'     => ['communes', 'Communes'],
        '/import-climat' => ['climat', 'Import climat'],
        '/import-dhis2' => ['dhis2', 'Import DHIS2'],
    ];

    public static function handle(): void
    {
        $startedAt = microtime(true);
        Response::securityHeaders();
        $path = Request::path();
        $method = Request::method() === 'HEAD' ? 'GET' : Request::method();
        $isJson = str_starts_with($path, '/api/') || str_starts_with($path, '/cron/');
        $isLegacyApi = str_starts_with($path, '/api/') && !str_starts_with($path, '/api/v1/');

        // HEAD : mêmes en-têtes que GET, mais aucun corps.
        $isHead = Request::method() === 'HEAD';
        if ($isHead) ob_start();

        try {
            self::route($method, $path);
        } catch (HttpError $e) {
            if ($e->status >= 500) Logger::error('http_error', ['code' => $e->errorCode, 'error' => $e]);
            self::fail($isJson, $e->status, $e->errorCode, $e->getMessage(), $isLegacyApi);
        } catch (\Throwable $e) {
            // Le détail reste dans les journaux ; rien de technique n'est exposé.
            Logger::error('unhandled_exception', ['error' => $e, 'trace' => $e->getTraceAsString()]);
            self::fail($isJson, 500, 'internal', 'Une erreur interne est survenue.', $isLegacyApi);
        } finally {
            if ($isHead) ob_end_clean();
            Logger::info('request', [
                'method'      => Request::method(),
                'path'        => $path,
                'status'      => (int) (http_response_code() ?: 200),
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'user'        => Auth::session()['u'] ?? null,
            ]);
        }
    }

    /** Limite globale par IP sur l'API (hors cron, qui a son propre secret). */
    private static function throttle(): void
    {
        $rate = RateLimiter::hit(Request::clientIp());
        header('X-RateLimit-Limit: ' . $rate['limit']);
        header('X-RateLimit-Remaining: ' . $rate['remaining']);
        if (!$rate['allowed']) {
            header('Retry-After: ' . max(1, $rate['retry_after']));
            Logger::warning('rate_limited', ['limit' => $rate['limit']]);
            throw new HttpError(429, 'rate_limited', 'Trop de requêtes : réessayez dans quelques instants.');
        }
    }

    private static function fail(bool $json, int $status, string $code, string $message, bool $legacy = false): void
    {
        if ($json) {
            Response::json(['success' => false, 'error' => ['code' => $code, 'message' => $message]], $status, 0, $legacy);
        } else {
            http_response_code($status);
            View::render('error', ['title' => "Erreur $status", 'message' => $message], false);
        }
    }

    private static function route(string $method, string $path): void
    {
        if (str_starts_with($path, '/cron/')) {
            self::cron($method, substr($path, 6));
            return;
        }
        if (str_starts_with($path, '/api/')) self::throttle();
        if ($path === '/login') {
            self::login($method);
            return;
        }

        if (Auth::session() === null) {
            if (str_starts_with($path, '/api/')) {
                throw new HttpError(401, 'unauthenticated', 'Session expirée : reconnectez-vous.');
            }
            Response::redirect('/login');
            return;
        }

        if ($method === 'POST') self::assertSameOrigin();

        if ($path === '/logout' && $method === 'POST') {
            if (!Auth::checkCsrf($_POST['csrf'] ?? null)) throw new HttpError(403, 'csrf', 'Jeton de sécurité invalide.');
            Auth::logout();
            Response::redirect('/login');
            return;
        }

        // La version v1 est prioritaire ; les routes non versionnées restent en legacy.
        $isV1 = str_starts_with($path, '/api/v1/');
        $routes = $isV1 ? Api::routesV1() : Api::routes();
        if (isset($routes["$method $path"])) {
            if ($method === 'POST' && !Auth::checkCsrf($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null)) {
                throw new HttpError(403, 'csrf', 'Jeton de sécurité invalide : rechargez la page.');
            }
            [$action] = $routes["$method $path"];
            $data = (new Api())->$action();
            Response::json(['success' => true] + $data, 200, $routes["$method $path"][1] ?? 0, !$isV1);
            return;
        }

        if ($method === 'GET' && isset(self::PAGES[$path])) {
            [$view, $title] = self::PAGES[$path];
            View::render($view, ['title' => $title, 'path' => $path]);
            return;
        }

        throw new HttpError(404, 'not_found', 'Page introuvable.');
    }

    private static function login(string $method): void
    {
        if (!Auth::isConfigured()) {
            throw new HttpError(503, 'auth_not_configured',
                'Accès fermé : définissez APP_SECRET (32 caractères min.) et APP_PASSWORD_HASH.');
        }
        if (Auth::session() !== null) {
            Response::redirect('/');
            return;
        }
        $error = null;
        if ($method === 'POST') {
            self::assertSameOrigin();
            $user = is_string($_POST['utilisateur'] ?? null) ? trim($_POST['utilisateur']) : '';
            $password = is_string($_POST['mot_de_passe'] ?? null) ? $_POST['mot_de_passe'] : '';
            try {
                if (Auth::attempt($user, substr($password, 0, 200))) {
                    Response::redirect('/');
                    return;
                }
                $error = 'Identifiant ou mot de passe incorrect.';
                http_response_code(401);
            } catch (HttpError $e) {
                $error = $e->getMessage();
                http_response_code($e->status);
            }
        }
        View::render('login', ['title' => 'Connexion', 'error' => $error], false);
    }

    private static function assertSameOrigin(): void
    {
        // Posé par le navigateur, non modifiable par un site tiers.
        if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? null) === 'same-origin') return;
        $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
        if ($origin === null) return;
        $host = parse_url($origin, PHP_URL_HOST);
        $port = parse_url($origin, PHP_URL_PORT);
        $hosts = [$_SERVER['HTTP_HOST'] ?? null];
        if (Config::get('VERCEL') !== null) $hosts[] = $_SERVER['HTTP_X_FORWARDED_HOST'] ?? null;
        if (!in_array($host . ($port ? ":$port" : ''), $hosts, true)) {
            throw new HttpError(403, 'bad_origin', 'Origine de la requête refusée.');
        }
    }

    /** Vercel Cron envoie « Authorization: Bearer $CRON_SECRET ». Aucun jeton dans l'URL. */
    private static function cron(string $method, string $job): void
    {
        $secret = (string) Config::get('CRON_SECRET', '');
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if (strlen($secret) < 24 || !hash_equals("Bearer $secret", $header)) {
            throw new HttpError(401, 'unauthorized', 'Accès refusé.');
        }
        if ($job === 'worker') {
            // Vercel Cron appelle en GET ; POST reste accepté (planificateurs externes). Même secret, même effet.
            if (!in_array($method, ['GET', 'POST'], true)) throw new HttpError(405, 'method_not_allowed', 'Utilisez GET ou POST.');
            Response::json(['success' => true] + (new CronRunner())->work());
            return;
        }
        if ($method !== 'GET' || !in_array($job, ['mapping', 'climat', 'sante', 'climat-complet'], true)) {
            throw new HttpError(404, 'not_found', 'Tâche inconnue.');
        }
        // Hobby = 1 passage par jour et par cron : chaque cron met en file puis traite lui-même la file.
        $runner = new CronRunner();
        $planned = $runner->run($job);
        Response::json(['success' => true] + $planned + ['worker' => $runner->work()]);
    }
}
