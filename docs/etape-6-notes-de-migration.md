# Étape 6 — API versionnée : notes de migration

## Migration
Aucune migration SQL.

## Routage
- `Api::routesV1()` contient exclusivement les routes `/api/v1/*`.
- `Api::routes()` conserve les routes historiques non versionnées.
- `Kernel` choisit explicitement les routes v1 avant le registre legacy.
- Les routes legacy `/api/*` hors `/api/v1/*` portent `Sunset: Fri, 31 Dec 2027 23:59:59 GMT`, y compris les réponses d'erreur. Le calendrier de retrait devra être confirmé avant cette date.

## Traçabilité
Toutes les réponses JSON applicatives (succès, erreurs et cron) comportent `meta.request_id`, un UUIDv4 généré côté serveur et stable pendant la requête. Le même identifiant est exposé dans `X-Request-ID`.
L'ETag est calculé sans `meta.request_id` pour rester stable entre deux appels métier identiques.

## Compatibilité
Les chemins et formats métier existants restent inchangés. Les endpoints introduits aux étapes précédentes restent sous `/api/v1/*`.

## Tests
`php tests/run-unit.php` ; tests HTTP d'intégration via `./tests/run.sh`.
