-- 005 — File de jobs et alertes. Tables additives et idempotentes.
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
 KEY idx_jobs_claim (status,available_at,priority,id),
 KEY idx_jobs_lease (status,locked_at)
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
 KEY idx_alerts_status_created (status,created_at),
 KEY idx_alerts_commune_period (commune_id,period)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
