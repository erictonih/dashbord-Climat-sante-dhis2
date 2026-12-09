<?php
declare(strict_types=1);

namespace App\Core;

use PDO;
use PDOException;

final class Database
{
    private static ?PDO $pdo = null;

    public static function isConfigured(): bool
    {
        return Config::get('DB_HOST') !== null
            && Config::get('DB_NAME') !== null
            && Config::get('DB_USER') !== null;
    }

    public static function pdo(): PDO
    {
        if (self::$pdo !== null) return self::$pdo;

        if (!self::isConfigured()) {
            throw new HttpError(503, 'db_not_configured',
                'Base de données non configurée : renseignez DB_HOST, DB_NAME, DB_USER et DB_PASS.');
        }

        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            Config::get('DB_HOST'), Config::int('DB_PORT', 3306), Config::get('DB_NAME'));

        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::ATTR_TIMEOUT            => 8,
        ];

        // TLS vérifié vers la base distante (DB_SSL=1, recommandé et activé par défaut sur Vercel).
        if (Config::get('DB_SSL', Config::get('VERCEL') !== null ? '1' : '0') === '1') {
            $ca = self::caFile();
            if ($ca === null) {
                throw new HttpError(500, 'db_tls', 'Certificat racine introuvable pour la connexion TLS à la base.');
            }
            $isNew = class_exists('Pdo\\Mysql');
            $options[$isNew ? constant('Pdo\\Mysql::ATTR_SSL_CA') : PDO::MYSQL_ATTR_SSL_CA] = $ca;
            $options[$isNew ? constant('Pdo\\Mysql::ATTR_SSL_VERIFY_SERVER_CERT') : PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = true;
        }

        try {
            self::$pdo = new PDO($dsn, Config::get('DB_USER'), Config::get('DB_PASS', ''), $options);
        } catch (PDOException $e) {
            Logger::error('db_connection_failed', ['error' => $e]);
            throw new HttpError(503, 'db_unreachable', 'Impossible de joindre la base de données.');
        }

        return self::$pdo;
    }

    /** DB_SSL_CA : contenu PEM (certificat propre à l'hébergeur, ex. Aiven) ; sinon magasin système. */
    private static function caFile(): ?string
    {
        $pem = Config::get('DB_SSL_CA');
        if ($pem !== null) {
            $path = sys_get_temp_dir() . '/db-ca-' . substr(sha1($pem), 0, 12) . '.pem';
            if (!is_file($path)) file_put_contents($path, str_replace('\n', "\n", $pem));
            return $path;
        }
        foreach (['/etc/pki/tls/certs/ca-bundle.crt', '/etc/ssl/certs/ca-certificates.crt'] as $path) {
            if (is_file($path)) return $path;
        }
        return null;
    }

    /** Ajoute à une table `communes` ancienne les colonnes DHIS2 (identifiants des unités). Sans effet si déjà fait ou si la table n'existe pas. */
    private static function upgradeCommunes(\PDO $pdo): void
    {
        $cols = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'communes'")
            ->fetchAll(\PDO::FETCH_COLUMN);
        if (!$cols) return;
        foreach (['ou_id' => 'CHAR(11) DEFAULT NULL', 'district_ou' => 'CHAR(11) DEFAULT NULL', 'region_ou' => 'CHAR(11) DEFAULT NULL', 'coord_approx' => 'TINYINT(1) NOT NULL DEFAULT 0'] as $name => $def) {
            if (!in_array($name, $cols, true)) $pdo->exec("ALTER TABLE communes ADD COLUMN $name $def");
        }
        if (!in_array('ou_id', $cols, true)) $pdo->exec('ALTER TABLE communes ADD UNIQUE KEY uq_communes_ou (ou_id)');
    }

    /** Crée les tables techniques absentes (non destructif). Les tables métier sont dans sql/schema.sql. */
    public static function ensureTechnicalTables(): void
    {
        static $done = false;
        if ($done) return;
        $pdo = self::pdo();
        $suffix = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
        self::upgradeCommunes($pdo);
        $pdo->exec('CREATE TABLE IF NOT EXISTS dhis2_ou_mapping (
            commune VARCHAR(150) PRIMARY KEY, ou_id VARCHAR(11) NOT NULL,
            ou_name VARCHAR(255) DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)' . $suffix);
        $pdo->exec('CREATE TABLE IF NOT EXISTS dhis2_de_mapping (
            de_id VARCHAR(11) PRIMARY KEY, de_name VARCHAR(255) DEFAULT NULL,
            maladie VARCHAR(100) NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)' . $suffix);
        $pdo->exec('CREATE TABLE IF NOT EXISTS app_state (
            cle VARCHAR(64) PRIMARY KEY, valeur VARCHAR(255) NOT NULL)' . $suffix);
        $pdo->exec('CREATE TABLE IF NOT EXISTS login_attempts (
            ip_key CHAR(40) NOT NULL, ts INT UNSIGNED NOT NULL, INDEX idx_login (ip_key, ts))' . $suffix);
        $pdo->exec('CREATE TABLE IF NOT EXISTS rate_limits (
            ip_key CHAR(40) NOT NULL, bucket INT UNSIGNED NOT NULL, hits INT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (ip_key, bucket))' . $suffix);
        $pdo->exec('CREATE TABLE IF NOT EXISTS series_cache (
            commune_id INT NOT NULL, source VARCHAR(10) NOT NULL, indicator VARCHAR(100) NOT NULL,
            `month` CHAR(7) NOT NULL, `value` DOUBLE NOT NULL, n_days SMALLINT UNSIGNED DEFAULT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (commune_id, source, indicator, `month`),
            KEY idx_series_lookup (source, indicator, `month`))' . $suffix);
        $pdo->exec('CREATE TABLE IF NOT EXISTS forecast_results (
            commune_id INT NOT NULL DEFAULT 0, maladie VARCHAR(100) NOT NULL, `month` CHAR(7) NOT NULL,
            origin CHAR(7) NOT NULL, horizon TINYINT UNSIGNED NOT NULL, `value` DOUBLE NOT NULL,
            lower DOUBLE NOT NULL, upper DOUBLE NOT NULL, model VARCHAR(12) NOT NULL,
            mae DOUBLE DEFAULT NULL, rmse DOUBLE DEFAULT NULL, n_train INT NOT NULL DEFAULT 0, n_test INT NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (commune_id, maladie, `month`))' . $suffix);

        $pdo->exec('CREATE TABLE IF NOT EXISTS jobs (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, type VARCHAR(32) NOT NULL, payload JSON NOT NULL,
            result JSON DEFAULT NULL, status ENUM("pending","running","completed","failed") NOT NULL DEFAULT "pending",
            priority SMALLINT NOT NULL DEFAULT 0, attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            max_attempts TINYINT UNSIGNED NOT NULL DEFAULT 5, available_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            locked_at DATETIME DEFAULT NULL, locked_by VARCHAR(120) DEFAULT NULL, dedupe_key VARCHAR(190) DEFAULT NULL,
            last_error VARCHAR(2000) DEFAULT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_jobs_dedupe (dedupe_key), KEY idx_jobs_claim (status, available_at, priority, id),
            KEY idx_jobs_lease (status, locked_at))' . $suffix);
        $pdo->exec('CREATE TABLE IF NOT EXISTS alerts (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, fingerprint CHAR(64) NOT NULL, type VARCHAR(24) NOT NULL,
            severity VARCHAR(16) NOT NULL DEFAULT "info", commune_id INT DEFAULT NULL, commune VARCHAR(150) NOT NULL,
            maladie VARCHAR(100) DEFAULT NULL, indicator VARCHAR(100) DEFAULT NULL, period CHAR(7) NOT NULL,
            value DOUBLE DEFAULT NULL, z_score DOUBLE DEFAULT NULL, correlation DOUBLE DEFAULT NULL, p_value DOUBLE DEFAULT NULL,
            `lag` TINYINT UNSIGNED DEFAULT NULL, message VARCHAR(500) NOT NULL,
            status ENUM("unread","read","dismissed") NOT NULL DEFAULT "unread", created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_alert_fingerprint (fingerprint), KEY idx_alerts_status_created (status, created_at),
            KEY idx_alerts_commune_period (commune_id, period))' . $suffix);
        $done = true;
    }
}
