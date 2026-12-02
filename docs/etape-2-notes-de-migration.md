# Étape 2 — Corrélation rigoureuse : notes de migration

Aucune migration SQL.

## Nouveautés
- `App\Domain\Correlation\CorrelationService` (pur, sans base) : `alignWithLag()`, `correlate()`, `lags()`, `combine()`, `shiftMonth()`.
  Un décalage de k mois associe le climat du mois m à la santé du mois m + k.
- `Statistics` : `pValue()` (Student, n − 2 ddl), `normalTwoSidedP()`, `zScore()`, `mae()`, `rmse()`, `stdDev()`.
  Les p-values sont vérifiées contre scipy dans les tests.
- `DashboardService::correlation($variable, $maladie, $commune, $maxLag = 3, $lag = 0)` : calcul **par commune**, puis agrégation.
- `GET /api/correlation?climat=&maladie=&commune=&maxLag=0..3&lag=0..maxLag`.

## Réponse
```
global:      {r, p, n}                       au décalage `lag`
lags:        [{lag, r, p, n, communes}]      global pour chaque décalage 0..maxLag
per_commune: [{commune, r, p, n}]            au décalage `lag`, triées par |r| décroissant (500 max)
```
Agrégation : r = moyenne pondérée par n ; p = méta-analyse (Fisher, poids n − 3).
Champs historiques conservés : `coefficient`, `nb_observations`, `interpretation`.

## Ce qui change (résultats différents d'avant)
- Avant : toutes les paires commune × mois dans un seul échantillon (pseudo-réplication, significativité gonflée).
  Maintenant : une corrélation par commune. `coefficient` est le r global moyen pondéré, pas un r poolé.
- Climat mensuel : **cumul** pour `precipitation`/`pluie`, moyenne pour les autres variables ;
  seuls les mois avec **au moins 20 jours** de mesures sont retenus (le mois en cours est donc souvent exclu).
- Une commune a besoin d'au moins 3 mois communs pour avoir un r ; sinon elle est ignorée de l'agrégat.
- Les mois sans donnée de santé sont absents, et non comptés comme zéro.

## Précautions d'interprétation
- Comparer 4 décalages = 4 tests : un p < 0,05 isolé sur un seul décalage est à interpréter avec prudence.
- Corrélation ≠ causalité ; les séries mensuelles sont courtes (peu de mois par commune).

## Tests
`php tests/run-unit.php` : `CorrelationServiceTest` (parfait, décalage, insuffisant, agrégation), `StatisticsTest`.
Intégration : format de réponse et bornage de `maxLag`.
