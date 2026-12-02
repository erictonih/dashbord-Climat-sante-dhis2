# Étape 4 — Prévision : notes de migration

## Migration SQL
`sql/migrations/004_forecast.sql` (aussi dans `sql/schema.sql`) : table `forecast_results`, clé primaire `(commune_id, maladie, month)`.
Non destructif. L'application la crée aussi automatiquement. `commune_id = 0` signifie « toutes communes ».

## Endpoint
`GET /api/v1/forecast?maladie=…&commune=…&horizon=6` — `maladie` obligatoire, `commune` facultatif (absent = toutes communes,
cas additionnés), `horizon` 1 à 12 (défaut 6). La route est enregistrée directement ; l'étape 6 généralisera `/api/v1/*`.
Remarque : cette requête GET enregistre la dernière prévision dans `forecast_results` (remplace la précédente pour la commune et la maladie).

## Méthode (`App\Domain\Forecast\ForecastService`, pur)
Le §5.2 de RECOMMANDATIONS.md n'était pas fourni : méthode écrite pour cette étape.
- Régression linéaire multiple **ridge**, « directe » : un modèle par horizon h prédit y(t+h) avec ce qui est connu à l'origine t :
  cas de t et t − 1, et (si possible) température et précipitations aux décalages 0 et 1. Le climat futur n'est jamais supposé connu.
- Climat utilisé seulement si l'apprentissage compte au moins 4 échantillons par variable (24 pour 6 variables) et si le climat est disponible
  à l'origine (un mois à moins de 20 jours de mesures est écarté, donc le mois en cours souvent). Sinon modèle `ar` (cas seuls).
- **Backtest 75/25 chronologique** ; modèle final ré-ajusté sur tout l'historique. Comparaison avec la prévision naïve « valeur du dernier mois ».
- Bande à 95 % = ± 1,96 × RMSE du backtest ; valeurs bornées à 0.
- Réponse : `previsions[{mois,horizon,valeur,bas,haut,modele}]`, `mae`, `rmse`, `n_train`, `n_test` (horizon 1, **toujours présents**,
  null si non calculable), `baseline_mae/rmse`, `par_horizon[]`, `historique` (36 mois), `avertissements[]`.

## Avertissements renvoyés
Moins de 24 mois d'apprentissage ; données insuffisantes (8 échantillons minimum) ; horizon réduit faute d'historique ;
modèle pas meilleur que la prévision naïve ; climat non utilisé.

## Limites à connaître
- Pas de saisonnalité explicite (il faudrait plusieurs années d'historique) ; l'évaluation est faite sur une petite fenêtre de test.
- Le dernier mois de cas est supposé complet (un mois DHIS2 encore en cours de saisie biaise la prévision vers le bas).
- Mois sans donnée de cas = valeur manquante (pas zéro) : les échantillons qui les touchent sont écartés.
- Toutes communes : cas additionnés ; si certaines communes manquent certains mois, la somme est partielle.

## Tests
`ForecastServiceTest` (données synthétiques déterministes : MAE/RMSE, meilleur que le naïf, avertissements, trous, horizons, ridge) ;
`ForecastRunnerTest` (base de test : persistance, remplacement, toutes communes, erreurs) ; intégration : endpoint.
