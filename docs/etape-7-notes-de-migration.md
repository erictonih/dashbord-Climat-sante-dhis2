# Étape 7 — UX/UI : notes de livraison

## Navigation
La navigation principale comprend six rubriques : Vue d’ensemble, Carte, Analyses, Prévisions, Imports et Communes. Les imports climat et DHIS2 restent des sous-pages du parcours Imports pour préserver les URLs historiques.

## Tableau de bord
Les paramètres `commune` et `mois` sont lus depuis l'URL et synchronisés avec l'historique du navigateur. Les filtres peuvent donc être partagés et restaurés avec les boutons précédent/suivant.

## Fraîcheur
Le bandeau global lit les dates réelles de la dernière observation climatique et du dernier mois sanitaire depuis `/api/dashboard/summary`. Il ne fabrique aucune date d'actualisation.

## Analyses et prévisions
- `/analyses` : corrélations de Pearson avec décalages de 0 à 3 mois, détail par commune et alertes statistiques.
- `/previsions` : historique, prévisions ridge, bornes à 95 % et métriques du backtest.
- `/imports` : point d'entrée vers les assistants NASA POWER et DHIS2.

## Accessibilité et responsive
Les pages ajoutées utilisent des libellés explicites, des régions `aria-live`, des descriptions de graphiques, une navigation sémantique et des cibles tactiles de 44 px. Les styles s'adaptent aux écrans étroits et respectent la préférence de réduction des animations existante.

## Assets
Les scripts et feuilles de style continuent d'utiliser `View::asset()`, qui ajoute une empreinte liée au commit/déploiement Vercel. Aucune dépendance JS externe n'est ajoutée ; les graphiques utilisent Chart.js déjà hébergé localement.

## Migration
Aucune migration SQL. Les anciennes URLs `/import-climat` et `/import-dhis2` restent inchangées.
