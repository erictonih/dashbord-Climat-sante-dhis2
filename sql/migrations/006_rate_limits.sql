-- 006 — Limitation globale du débit de l'API. Table additive et idempotente.
CREATE TABLE IF NOT EXISTS rate_limits (
 ip_key CHAR(40) NOT NULL,
 bucket INT UNSIGNED NOT NULL,
 hits INT UNSIGNED NOT NULL DEFAULT 0,
 PRIMARY KEY (ip_key, bucket)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
