<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Legacy;

use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Infrastructure\DatabaseTls;

final class InstallationDatabase implements DatabaseConnection
{
    private ?\PDO $connection = null;

    public function __construct(private readonly LegacyConfiguration $configuration) {}

    #[\Override]
    public function get(): \PDO
    {
        if ($this->connection !== null) {
            return $this->connection;
        }
        $config = $this->configuration->values();
        $host = is_scalar($config['host'] ?? null) ? (string) $config['host'] : '';
        $database = is_scalar($config['database'] ?? null) ? (string) $config['database'] : '';
        foreach ([$host, $database] as $value) {
            if (str_contains($value, ';') || str_contains($value, "\0")) {
                throw new \RuntimeException('Invalid database configuration.');
            }
        }
        $options = [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false] + DatabaseTls::options($config);
        $port = is_numeric($config['port'] ?? null) ? (int) $config['port'] : 3306;
        $username = $config['username'] ?? null;
        $password = $config['password'] ?? null;

        return $this->connection = new \PDO('mysql:host=' . $host . ';port=' . $port
            . ';dbname=' . $database . ';charset=utf8mb4', is_scalar($username) ? (string) $username : null, is_scalar($password) ? (string) $password : null, $options);
    }
}
