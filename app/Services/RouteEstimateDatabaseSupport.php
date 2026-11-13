<?php

namespace App\Services;

use Illuminate\Database\Connection;
use Illuminate\Database\MySqlConnection;

final class RouteEstimateDatabaseSupport
{
    public static function isMariaDb(Connection $connection): bool
    {
        return $connection->getDriverName() === 'mariadb'
            || ($connection->getDriverName() === 'mysql' && (
                ($connection instanceof MySqlConnection && $connection->isMaria())
                || str_contains(strtolower($connection->getServerVersion()), 'mariadb')
            ));
    }

    public static function supported(Connection $connection): bool
    {
        if ($connection->getDriverName() === 'sqlite') {
            return true;
        }
        if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
            return false;
        }
        $version = $connection->getServerVersion();
        if (self::isMariaDb($connection)) {
            if (preg_match('/\A(?:5\.5\.5-)?(11\.8\.[0-9]+)(?:-MariaDB[^\s]*)?\z/i', $version, $match) !== 1) {
                return false;
            }

            return version_compare($match[1], '11.8.8', '>=');
        }

        return version_compare($version, '8.0.16', '>=');
    }

    public static function mariaDbConstraintsEnforced(Connection $connection): bool
    {
        $flags = $connection->selectOne('SELECT @@SESSION.check_constraint_checks AS checks_enabled, @@SESSION.foreign_key_checks AS foreign_keys_enabled');

        return $flags !== null && (int) $flags->checks_enabled === 1 && (int) $flags->foreign_keys_enabled === 1;
    }
}
