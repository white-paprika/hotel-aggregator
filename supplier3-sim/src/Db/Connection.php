<?php

declare(strict_types=1);

namespace Supplier3Sim\Db;

use PDO;
use RuntimeException;

final class Connection
{
    public static function fromUrl(string $url): PDO
    {
        if (!in_array('pgsql', PDO::getAvailableDrivers(), true)) {
            throw new RuntimeException('pdo_pgsql is required. Enable the pdo_pgsql extension.');
        }

        [$dsn, $user, $password] = self::dsn($url);
        $pdo = new PDO($dsn, $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        $pdo->exec("SET TIME ZONE 'UTC'");
        $pdo->exec("SET application_name = 'supplier3-sim'");

        return $pdo;
    }

    /**
     * @return array{0: string, 1: ?string, 2: ?string}
     */
    private static function dsn(string $url): array
    {
        if (str_starts_with($url, 'pgsql:')) {
            return [$url, null, null];
        }

        $parts = parse_url($url);
        if ($parts === false || !isset($parts['host'], $parts['scheme'], $parts['path'])) {
            throw new RuntimeException('DATABASE_URL must be a postgresql:// URL or a pgsql: DSN.');
        }
        if (!in_array($parts['scheme'], ['postgresql', 'postgres'], true)) {
            throw new RuntimeException('DATABASE_URL scheme must be postgresql or postgres.');
        }

        $database = ltrim($parts['path'], '/');
        if ($database === '') {
            throw new RuntimeException('DATABASE_URL is missing a database name.');
        }

        $port = $parts['port'] ?? 5432;
        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', $parts['host'], $port, $database);
        $user = isset($parts['user']) ? rawurldecode($parts['user']) : null;
        $password = isset($parts['pass']) ? rawurldecode($parts['pass']) : null;

        return [$dsn, $user, $password];
    }
}
