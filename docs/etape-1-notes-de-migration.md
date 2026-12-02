# Étape 1 — Sécurisation & cohérence : notes de migration

Aucune migration SQL : `login_attempts` est désormais créée par `Database::ensureTechnicalTables()`.

## Ce qui change visiblement
- **Précipitations du tableau de bord** : cumul sur 30 jours (SUM), moyenné par commune si plusieurs communes. Avant : moyenne journalière.
- **HEAD** : mêmes en-têtes que GET, sans corps.
- **Réponses JSON 200** : en-tête `ETag` ; `If-None-Match` correspondant → `304` sans corps.
- **POST** (API et déconnexion) : contrôle d'origine, comme `/login` (403 `bad_origin`).
- **Corps > 1 Mo** : 413 `payload_too_large`.
- **`Request::string()`** : rejette aussi les contrôles C1 (U+0080–U+009F).
- Nouveaux : `Request::bool()`, `Request::enum()` (BackedEnum), `Request::reset()` (tests).

## Rétrocompatible
Toutes les routes `/api/*` et leurs formats JSON sont inchangés.

## Point d'attention
`vercel.json` pose `Cache-Control: no-store` sur `/api/*` (demandé). Cet en-tête remplace le cache privé court que
l'application envoyait sur les GET : le navigateur ne conserve plus les réponses, l'ETag ne sert donc qu'aux clients qui
envoient `If-None-Match` d'eux-mêmes. Pour garder le cache navigateur, retirer cette règle.

## Tests
`php tests/run-unit.php` (sans dépendance) et `./tests/run.sh` (intégration, base MySQL de test).
