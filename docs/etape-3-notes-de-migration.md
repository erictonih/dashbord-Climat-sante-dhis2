# Étape 3 — Cache des séries : notes de migration

## Migration SQL
`sql/migrations/003_series_cache.sql` (aussi ajoutée à `sql/schema.sql`) : table `series_cache`
`(commune_id, source, indicator, month, value, n_days)`, clé primaire `(commune_id, source, indicator, month)`.
Non destructif. **L'application crée aussi la table seule** (`Database::ensureTechnicalTables()`) : exécuter le fichier à la main est facultatif.

## Fonctionnement
- `SeriesCacheService::refresh($communeId)` reconstruit, dans une transaction, toutes les séries mensuelles d'une commune.
  Climat : moyenne mensuelle (cumul pour `precipitation` et `pluie`) + `n_days` ; santé : total de cas par maladie.
- `getMonthlySeries($communeId, $source, $indicator, $minDays = 0)` lit une série ; `getBulk()` lit toutes les communes ;
  `healthTotals()` donne les totaux santé par mois (une commune ou toutes).
- **Premier remplissage automatique** : si `series_cache` est vide, la première lecture la reconstruit entièrement (`refreshAll()`).
- `ClimateImport::store()` et `HealthImport::run()` rafraîchissent la commune après chaque écriture validée.
  Une panne du cache est journalisée et **ne fait pas échouer l'import** (le cache est dérivé).
- `HealthImport` : **une transaction par commune** ; l'échec d'une commune est isolé (`erreur: "écriture en base échouée"`), les autres sont conservées.
  Avant : une seule transaction, tout ou rien.
- `DashboardService::correlation()` lit le cache (plus d'agrégation SQL à chaque requête) ;
  `series()` lit le cache pour la santé. La série climatique de `series()` reste **quotidienne** (lecture directe de `climat`),
  car le cache est mensuel.

## Rétrocompatibilité
Routes et formats JSON inchangés.

## Points d'attention
- Les communes sont identifiées par `communes.id` ; `climat` et `sante` gardent la colonne `commune` (nom). Pas de `commune_id` ajouté à ces tables (voir P1 #7, étape ultérieure).
  En cas de communes homonymes, le plus petit `id` est utilisé.
- Les données de `sante`/`climat` dont le nom de commune **n'existe pas dans `communes`** ne sont pas dans le cache : elles disparaissent
  de la corrélation et des séries santé (avant : prises en compte par nom).
- Données importées directement en SQL, hors application : vider le cache pour le reconstruire : `TRUNCATE TABLE series_cache;`.
- Le premier affichage après vidage reconstruit tout le cache en une fois (quelques secondes sur de gros volumes).

## Tests
`tests/Services/SeriesCacheServiceTest.php` (base de test requise, sinon « ignoré ») : agrégation, mois partiels, mises à jour/suppressions,
isolation par commune, premier remplissage, équivalence `refreshAll`/`refresh`, validation des entrées.
Le CI exécute désormais les tests unitaires avec la base MariaDB. Intégration : cohérence du cache avec `sante`.
