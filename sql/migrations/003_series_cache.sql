-- 003 — Cache des séries mensuelles (climat et santé) par commune.
-- Non destructif et idempotent. L'application crée aussi cette table automatiquement au besoin.
-- commune_id = communes.id ; source = 'climat' | 'sante' ; indicator = variable climatique ou maladie.
-- value = moyenne (cumul pour precipitation/pluie) pour le climat, total de cas pour la santé.
-- n_days = nombre de jours mesurés dans le mois (climat uniquement).
CREATE TABLE IF NOT EXISTS series_cache (
    commune_id INT NOT NULL,
    source VARCHAR(10) NOT NULL,
    indicator VARCHAR(100) NOT NULL,
    `month` CHAR(7) NOT NULL,
    `value` DOUBLE NOT NULL,
    n_days SMALLINT UNSIGNED DEFAULT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (commune_id, source, indicator, `month`),
    KEY idx_series_lookup (source, indicator, `month`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Si des données ont été importées directement en SQL (hors application), reconstruire le cache :
--   TRUNCATE TABLE series_cache;
-- Il est reconstruit automatiquement à la prochaine lecture.
