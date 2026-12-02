-- 004 — Résultats de prévision (dernière prévision par commune et maladie). Non destructif, idempotent.
-- commune_id = communes.id ; 0 = toutes les communes confondues.
-- `month` = mois prévu ; origin = dernier mois observé ; value/lower/upper = prévision et bande à 95 %.
-- mae, rmse, n_train, n_test = métriques du backtest 75/25 de l'horizon concerné (NULL si non calculable).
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
