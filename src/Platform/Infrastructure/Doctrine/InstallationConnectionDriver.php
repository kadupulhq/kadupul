<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Doctrine;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Kadupul\Platform\Infrastructure\DatabaseTls;
use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;

/**
 * Fills a named connection from include/config.php when it first connects, so
 * credentials never pass through container parameters. The validation and
 * TLS rules are those of InstallationDatabase.
 */
final class InstallationConnectionDriver extends AbstractDriverMiddleware
{
    /** @param \Closure(): InstallationConfiguration $configuration */
    public function __construct(Driver $driver, private readonly \Closure $configuration)
    {
        parent::__construct($driver);
    }

    #[\Override]
    public function connect(#[\SensitiveParameter] array $params): DriverConnection
    {
        $marker = $params['driverOptions']['kadupul_target'] ?? null;
        if ($marker === null) {
            return parent::connect($params);
        }
        // The marker names a target for this driver; it is not a PDO attribute.
        unset($params['driverOptions']['kadupul_target']);
        if (!is_string($marker)) {
            throw new \RuntimeException('Invalid database configuration.');
        }
        $target = ConnectionTarget::tryFrom($marker) ?? throw new \RuntimeException('Invalid database configuration.');
        $config = $this->credentials($target);
        if (array_any(['host', 'database'], static fn(string $key): bool => str_contains(self::stringValue($config[$key] ?? null), ';') || str_contains(self::stringValue($config[$key] ?? null), "\0"))) {
            throw new \RuntimeException('Invalid database configuration.');
        }
        $options = array_replace($params['driverOptions'] + [\PDO::ATTR_EMULATE_PREPARES => false], DatabaseTls::options($config));

        return parent::connect(array_replace($params, [
            'host' => self::stringValue($config['host'] ?? null),
            'port' => self::intValue($config['port'] ?? null),
            'dbname' => self::stringValue($config['database'] ?? null),
            'user' => self::stringValue($config['username'] ?? null),
            'password' => self::stringValue($config['password'] ?? null),
            'charset' => 'utf8mb4',
            'driverOptions' => $options,
        ]));
    }

    private static function stringValue(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (!is_scalar($value)) {
            throw new \RuntimeException('Invalid database configuration.');
        }

        return (string) $value;
    }

    private static function intValue(mixed $value): int
    {
        if ($value === null) {
            return 0;
        }
        if (!is_scalar($value)) {
            throw new \RuntimeException('Invalid database configuration.');
        }

        return (int) $value;
    }

    /** @return array<string, mixed> */
    private function credentials(ConnectionTarget $target): array
    {
        $configuration = ($this->configuration)();
        if ($target === ConnectionTarget::Web) {
            $config = $configuration->values();
            // A remote collector already points these at the primary through
            // the rdatabase_* settings; a local read user would not exist there.
            if (($config['collector_id'] ?? 1) === 1) {
                $user = $config['read_username'] ?? '';
                $password = $config['read_password'] ?? '';
                if (($user === '') !== ($password === '')) {
                    throw new \RuntimeException('Incomplete read-only database credentials.');
                }
                if ($user !== '') {
                    $config['username'] = $user;
                    $config['password'] = $password;
                }
            }

            return $config;
        }
        $targets = $configuration->databaseTargets();

        return match ($target) {
            ConnectionTarget::Local => $targets['local'],
            ConnectionTarget::Main => $targets['main'] ?? throw new MainDatabaseNotConfigured(),
        };
    }
}
