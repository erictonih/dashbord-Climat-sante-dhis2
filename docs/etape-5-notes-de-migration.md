# Étape 5 — Jobs & alertes : notes de migration

## Migration
Exécuter sql/migrations/005_jobs_alerts.sql. Les tables jobs et alerts sont additives. Database::ensureTechnicalTables() les crée aussi automatiquement.

## Comportement
- Les routes historiques GET /cron/mapping, /cron/climat, /cron/sante et /cron/climat-complet sont conservées, mais placent désormais un job en file.
- POST /cron/worker, protégé par Authorization: Bearer CRON_SECRET, prend GET_LOCK('cron_worker', 0), traite jusqu'à cinq jobs, puis libère le verrou dans finally.
- La réservation utilise SELECT ... FOR UPDATE SKIP LOCKED. Les leases expirés sont récupérables. Les échecs sont retentés avec backoff exponentiel, puis passent à failed.
- POST /api/v1/jobs/import enfile un import santé ou climat. Les anciens POST /api/import/* restent synchrones et rétrocompatibles.
- GET /api/v1/alerts retourne les alertes enregistrées. Le worker détecte les anomalies z-score > 2 (six mois de référence) et les corrélations significatives p < 0,05. Les empreintes uniques évitent les doublons.

## Rétrocompatibilité et exploitation
Les routes cron GET conservent leur authentification Bearer et leur format général, mais leur effet devient asynchrone. Les imports historiques /api/import/* ne changent pas. Les crons Vercel continuent d'alimenter la file ; un déclencheur externe doit appeler périodiquement POST /cron/worker avec CRON_SECRET. Une fonction serverless ne garantit pas l'exécution en arrière-plan après la réponse HTTP.

## Tests
php tests/run-unit.php ; tests nécessitant MySQL sont ignorés si aucune base de test n'est configurée.
