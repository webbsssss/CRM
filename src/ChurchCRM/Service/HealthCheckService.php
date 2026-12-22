<?php

namespace ChurchCRM\Service;

use ChurchCRM\Bootstrapper;
use ChurchCRM\Config\ConfigLoader;
use ChurchCRM\Utils\VersionUtils;
use PDO;
use Throwable;

/**
 * Read-only readiness check behind GET /api/public/health.
 *
 * It answers before the application bootstraps, because the bootstrap upgrades an
 * out-of-date database and starts a session. The check only reads: it never writes,
 * never upgrades, and never starts a session.
 *
 * "ok" means the config is readable, the database answers, and the schema version
 * equals the software version. "install" means the database has no tables yet: the
 * first page request installs the schema, so that is not a fault. "admin_password" means
 * the database is empty but nothing will install it: the wizard did not write the config
 * and CHURCHCRM_ADMIN_PASSWORD is not set, so the bootstrap stops at "Administrator
 * Password Required". Anything else names the first check that failed.
 */
final class HealthCheckService
{
    public const OK = 'ok';
    public const INSTALL = 'install';
    public const ADMIN_PASSWORD = 'admin_password';
    public const CONFIG = 'config';
    public const DATABASE = 'database';
    public const SCHEMA = 'schema';

    private const CONNECT_TIMEOUT_SECONDS = 3;

    /**
     * @param callable(string, string, string, string, string): PDO|null $connect Opens the database; defaults to a MySQL PDO connection.
     * @param string|null $softwareVersion The version of the code; defaults to the installed version.
     * @param callable(): ?string|null $operatorAdminPassword Reads CHURCHCRM_ADMIN_PASSWORD; defaults to the bootstrap's own rule.
     */
    public static function check(string $configPath, ?callable $connect = null, ?string $softwareVersion = null, ?callable $operatorAdminPassword = null): string
    {
        try {
            $config = ConfigLoader::loadFromConfigPhp($configPath);
        } catch (Throwable) {
            return self::CONFIG;
        }

        try {
            $connect ??= self::connectMysql(...);
            $pdo = $connect(
                $config->getDbServerName(),
                (string) $config->getDbServerPort(),
                $config->getDbName(),
                $config->getDbUser(),
                $config->getDbPassword()
            );
            $pdo->query('SELECT 1');
        } catch (Throwable) {
            return self::DATABASE;
        }

        try {
            if ($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) === []) {
                // The same rule the bootstrap applies before it installs into an empty database.
                $operatorAdminPassword ??= Bootstrapper::operatorAdminPassword(...);

                return !$config->installedByWizard && $operatorAdminPassword() === null ? self::ADMIN_PASSWORD : self::INSTALL;
            }

            $row = $pdo->query('SELECT ver_version FROM version_ver ORDER BY ver_id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
            $databaseVersion = is_array($row) ? (string) ($row['ver_version'] ?? '') : '';
            $softwareVersion ??= VersionUtils::getInstalledVersion();
        } catch (Throwable) {
            return self::SCHEMA;
        }

        if ($databaseVersion === '' || version_compare($softwareVersion, $databaseVersion) !== 0) {
            return self::SCHEMA;
        }

        return self::OK;
    }

    /** Run the check and send the answer: 200 when ready or waiting for the first install, 503 otherwise. */
    public static function respond(string $configPath): void
    {
        $status = self::check($configPath);

        http_response_code(in_array($status, [self::OK, self::INSTALL], true) ? 200 : 503);
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo json_encode(['status' => $status]);
    }

    private static function connectMysql(string $host, string $port, string $database, string $user, string $password): PDO
    {
        return new PDO(
            "mysql:host=$host;port=$port;dbname=$database;charset=utf8mb4",
            $user,
            $password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => self::CONNECT_TIMEOUT_SECONDS,
            ]
        );
    }
}
