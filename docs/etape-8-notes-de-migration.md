# Étape 8 — Observabilité : notes de livraison

## Journal structuré (`App\Core\Logger`)
Une ligne JSON par événement, écrite via `error_log()` (journaux d'exécution Vercel) :
`{"ts","level","event","request_id", …contexte}`. Les clés contenant `pass`, `token`, `secret`, `authorization`, `cookie` ou `csrf` sont masquées (`[masqué]`) à tous les niveaux d'imbrication. Les exceptions sont réduites à `Classe: message`.
Tous les anciens `error_log()` applicatifs passent par le Logger.

| Événement | Où | Champs |
|---|---|---|
| `request` | `Kernel::handle()` (chaque requête) | `method, path, status, duration_ms, user` |
| `dhis2_request` | `Dhis2Client::getMany()` (chaque appel) | `endpoint, status, duration` (ms), `attempt` |
| `dhis2_error`, `http_error` (≥ 500), `unhandled_exception`, `job_failed`, `alert_scan_failed`, `rate_limited`… | services | selon le cas |

Le `request_id` est le même dans les logs, l'en-tête `X-Request-ID` et `meta.request_id` : on retrouve une requête de bout en bout. Le chemin loggé n'inclut pas la query string.

## Limitation de débit (`App\Core\RateLimiter`)
- 100 requêtes/minute/IP sur `/api/*` (variable `RATE_LIMIT_PER_MIN`, défaut 100). Les pages HTML et `/cron/*` ne sont pas concernées.
- Fenêtre fixe d'une minute, compteur atomique `INSERT … ON DUPLICATE KEY UPDATE` dans la table `rate_limits` (compatible MySQL, MariaDB et TiDB). IP hachée (HMAC) : aucune IP en clair en base.
- Dépassement : HTTP 429, code `rate_limited`, en-têtes `Retry-After`, `X-RateLimit-Limit`, `X-RateLimit-Remaining` (présents aussi sur les réponses autorisées).
- Sans base : repli sur un fichier local à l'instance. Stockage indisponible : on laisse passer (fail-open) et on journalise `rate_limit_unavailable`.
- Purge des fenêtres échues sur ~1 % des requêtes.
- Limite : fenêtre fixe, donc jusqu'à 2× la limite possible à cheval sur deux minutes ; derrière Vercel, l'IP provient de `Request::clientIp()`.

## Migration
Table additive `rate_limits` : `sql/migrations/006_rate_limits.sql` (aussi dans `sql/schema.sql`, et créée automatiquement par `Database::ensureTechnicalTables()`). Aucune donnée existante modifiée.

## Tests
`tests/Core/LoggerTest.php`, `tests/Core/RateLimiterTest.php`, et section « Limitation du débit » de `tests/run.php` (en-têtes, 429, pages non limitées, rétablissement).

## Exploitation
Hobby : rétention des logs Vercel d'1 h seulement ; pour conserver `request` / `dhis2_request`, brancher un Log Drain (offre payante) ou exporter régulièrement.
