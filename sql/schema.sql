-- Climat & Santé — schéma correspondant à l'application (MySQL 8 / MariaDB / TiDB).
-- Non destructif : CREATE TABLE IF NOT EXISTS uniquement.
-- Les tables climat et santé référencent la commune par son NOM.

CREATE TABLE IF NOT EXISTS communes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    ou_id CHAR(11) DEFAULT NULL,
    code VARCHAR(50) DEFAULT NULL,
    nom VARCHAR(150) NOT NULL,
    district VARCHAR(150) DEFAULT NULL,
    region VARCHAR(150) DEFAULT NULL,
    district_ou CHAR(11) DEFAULT NULL,
    region_ou CHAR(11) DEFAULT NULL,
    latitude DECIMAL(9,6) DEFAULT NULL,
    longitude DECIMAL(9,6) DEFAULT NULL,
    coord_approx TINYINT(1) NOT NULL DEFAULT 0,
    UNIQUE KEY uq_communes_ou (ou_id),
    KEY idx_communes_nom (nom)
) DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS climat (
    id INT AUTO_INCREMENT PRIMARY KEY,
    commune VARCHAR(150) NOT NULL,
    date DATE NOT NULL,
    temperature DECIMAL(5,2) DEFAULT NULL,
    precipitation DECIMAL(7,2) DEFAULT NULL,
    pluie DECIMAL(7,2) DEFAULT NULL,
    humidite DECIMAL(5,2) DEFAULT NULL,
    vent DECIMAL(5,2) DEFAULT NULL,
    rayonnement DECIMAL(7,2) DEFAULT NULL,
    KEY idx_climat_commune_date (commune, date),
    KEY idx_climat_date (date)
) DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS sante (
    id INT AUTO_INCREMENT PRIMARY KEY,
    commune VARCHAR(150) NOT NULL,
    date DATE NOT NULL,
    maladie VARCHAR(100) NOT NULL,
    nb_cas INT NOT NULL DEFAULT 0,
    KEY idx_sante_commune_date (commune, date, maladie),
    KEY idx_sante_date (date),
    KEY idx_sante_maladie (maladie)
) DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS dhis2_ou_mapping (
    commune VARCHAR(150) PRIMARY KEY,
    ou_id VARCHAR(11) NOT NULL,
    ou_name VARCHAR(255) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS dhis2_de_mapping (
    de_id VARCHAR(11) PRIMARY KEY,
    de_name VARCHAR(255) DEFAULT NULL,
    maladie VARCHAR(100) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS app_state (
    cle VARCHAR(64) PRIMARY KEY,
    valeur VARCHAR(255) NOT NULL
) DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS login_attempts (
    ip_key CHAR(40) NOT NULL,
    ts INT UNSIGNED NOT NULL,
    KEY idx_login (ip_key, ts)
) DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS rate_limits (
    ip_key CHAR(40) NOT NULL,
    bucket INT UNSIGNED NOT NULL,
    hits INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (ip_key, bucket)
) DEFAULT CHARSET=utf8mb4;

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
) DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS forecast_results (
    commune_id INT NOT NULL DEFAULT 0,
    maladie VARCHAR(100) NOT NULL,
    `month` CHAR(7) NOT NULL,
    origin CHAR(7) NOT NULL,
    horizon TINYINT UNSIGNED NOT NULL,
    `value` DOUBLE NOT NULL,
    lower DOUBLE NOT NULL,
    upper DOUBLE NOT NULL,
    model VARCHAR(12) NOT NULL,
    mae DOUBLE DEFAULT NULL,
    rmse DOUBLE DEFAULT NULL,
    n_train INT NOT NULL DEFAULT 0,
    n_test INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (commune_id, maladie, `month`)
) DEFAULT CHARSET=utf8mb4;

-- Index conseillés sur une base existante (à exécuter une seule fois, après vérification) :
-- ALTER TABLE climat ADD INDEX idx_climat_commune_date (commune, date), ADD INDEX idx_climat_date (date);
-- ALTER TABLE sante  ADD INDEX idx_sante_commune_date (commune, date, maladie), ADD INDEX idx_sante_date (date);
-- ALTER TABLE communes ADD INDEX idx_communes_nom (nom);


-- 005 — File de jobs et alertes.
CREATE TABLE IF NOT EXISTS jobs (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    type VARCHAR(32) NOT NULL,
    payload JSON NOT NULL,
    result JSON DEFAULT NULL,
    status ENUM('pending','running','completed','failed') NOT NULL DEFAULT 'pending',
    priority SMALLINT NOT NULL DEFAULT 0,
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    max_attempts TINYINT UNSIGNED NOT NULL DEFAULT 5,
    available_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    locked_at DATETIME DEFAULT NULL,
    locked_by VARCHAR(120) DEFAULT NULL,
    dedupe_key VARCHAR(190) DEFAULT NULL,
    last_error VARCHAR(2000) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_jobs_dedupe (dedupe_key),
    KEY idx_jobs_claim (status, available_at, priority, id),
    KEY idx_jobs_lease (status, locked_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS alerts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    fingerprint CHAR(64) NOT NULL,
    type VARCHAR(24) NOT NULL,
    severity VARCHAR(16) NOT NULL DEFAULT 'info',
    commune_id INT DEFAULT NULL,
    commune VARCHAR(150) NOT NULL,
    maladie VARCHAR(100) DEFAULT NULL,
    indicator VARCHAR(100) DEFAULT NULL,
    period CHAR(7) NOT NULL,
    value DOUBLE DEFAULT NULL,
    z_score DOUBLE DEFAULT NULL,
    correlation DOUBLE DEFAULT NULL,
    p_value DOUBLE DEFAULT NULL,
    `lag` TINYINT UNSIGNED DEFAULT NULL,
    message VARCHAR(500) NOT NULL,
    status ENUM('unread','read','dismissed') NOT NULL DEFAULT 'unread',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_alert_fingerprint (fingerprint),
    KEY idx_alerts_status_created (status, created_at),
    KEY idx_alerts_commune_period (commune_id, period)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
