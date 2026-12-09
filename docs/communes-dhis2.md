# Communes de Madagascar — alignement sur DHIS2

Source : export DHIS2 des unités de niveau 4 « Commune » (`orgunit_mada_level4_Commune.json`, 1 742 unités).

## Ce qui a changé
- **`communes`** : nouvelles colonnes `ou_id` (UID DHIS2, unique), `district_ou`, `region_ou` (UID des parents), `coord_approx` (1 = coordonnées estimées). Ajoutées automatiquement aux bases existantes (`Database::ensureTechnicalTables()`), présentes dans `sql/schema.sql`.
- **`sql/data/communes_madagascar.sql`** : 1 728 communes (upsert sur `ou_id`) + `dhis2_ou_mapping` pré-rempli (commune ↔ unité DHIS2) : le mapping automatique par nom n'est plus nécessaire. Régénérable : `php bin/generer-communes.php export.json > sql/data/communes_madagascar.sql`.
- **`climat_sante.sql`** (livrable) : schéma complet + communes + mapping, importable tel quel, réimportable sans doublons.
- **`bin/sync-hierarchie.php`** : renseigne les noms de `district` et `region` depuis DHIS2 (niveaux 2 et 3). À lancer une fois, avec `DB_*` et `DHIS2_*` définis.

## Règles appliquées au fichier
- 14 entrées « CSB … » exclues (centres de santé non fonctionnels, `…_DELETE`) : ce ne sont pas des communes.
- Les tables `climat` et `sante` référencent la commune par son **nom**, donc `nom` doit être unique, **sans tenir compte de la casse ni des accents** (collation MySQL). 257 communes portent un nom partagé avec une autre : elles sont suffixées « (code) » ou, sans code, « (UID DHIS2) » — ex. « Morafeno (105110) ».
- Latitude/longitude = centroïde du polygone (le plus grand pour un MultiPolygon). **194 communes n'ont pas de géométrie** dans l'export : elles reçoivent la **moyenne des coordonnées des communes localisées de leur district** (à défaut, de leur région) et sont marquées `coord_approx = 1`. C'est une approximation (la grille NASA POWER fait ~50 km, ce qui reste cohérent à l'échelle d'un district), à remplacer par les vraies coordonnées dès qu'elles sont connues ; `SELECT nom FROM communes WHERE coord_approx = 1` les liste.
- 259 unités n'ont pas de `code` DHIS2 (colonne NULL).

## Migration d'une base existante
1. Déployer cette version (les colonnes sont ajoutées au premier accès) ou lancer `sql/schema.sql`.
2. Exécuter `sql/data/communes_madagascar.sql`. Il **remplace** les anciennes communes sans `ou_id` : à ne faire que si `climat` et `sante` sont vides (sinon leurs lignes pointeraient vers d'anciens noms).
3. `php bin/sync-hierarchie.php` pour les noms de district et région.
