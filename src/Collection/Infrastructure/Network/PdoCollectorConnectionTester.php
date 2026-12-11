<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Collection\Infrastructure\Network;

use Kadupul\Collection\Application\Port\CollectorConnectionTester;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * db_connect_real() as the Test Connection button used it: TCP to the remote
 * database with a two-second timeout and the SSL files that exist, retried
 * up to the collector's retry count. Unlike db_connect_real() it never
 * opens a local socket path, it bounds each read as well as the connect,
 * and it stops retrying once RETRY_WINDOW seconds have passed, so one
 * request takes at most about RETRY_WINDOW + 2 * TIMEOUT seconds.
 */
#[AsAlias(CollectorConnectionTester::class)]
final readonly class PdoCollectorConnectionTester implements CollectorConnectionTester
{
    public const int MAX_ATTEMPTS = 3;
    public const int TIMEOUT = 2;
    public const int RETRY_WINDOW = 6;

    /**
     * @param \Closure(string, string, string, array<int, mixed>): object $connect
     * @param \Closure(): float $seconds a monotonic clock
     */
    public function __construct(private ?\Closure $connect = null, private ?\Closure $seconds = null) {}

    public function connects(array $settings, #[\SensitiveParameter] string $password): bool
    {
        // pdo_mysql reads localhost as its local socket; a remote collector's database is never local.
        if (strcasecmp($settings['dbhost'], 'localhost') === 0) {
            return false;
        }
        $options = [\PDO::ATTR_TIMEOUT => self::TIMEOUT, \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION];
        if ($settings['dbssl']) {
            if ($settings['dbsslca'] !== '' && is_file($settings['dbsslca'])) {
                $options[\Pdo\Mysql::ATTR_SSL_CA] = $settings['dbsslca'];
            }
            if ($settings['dbsslkey'] !== '' && $settings['dbsslcert'] !== '' && is_file($settings['dbsslkey']) && is_file($settings['dbsslcert'])) {
                $options[\Pdo\Mysql::ATTR_SSL_KEY] = $settings['dbsslkey'];
                $options[\Pdo\Mysql::ATTR_SSL_CERT] = $settings['dbsslcert'];
            }
        }
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8', self::dsnValue($settings['dbhost']), $settings['dbport'], self::dsnValue($settings['dbdefault']));
        $connect = $this->connect ?? static fn(string $dsn, string $user, string $password, array $options): object => new \PDO($dsn, $user, $password, $options);
        $attempts = max(1, min($settings['dbretries'], self::MAX_ATTEMPTS));
        // ATTR_TIMEOUT covers the connect only; mysqlnd reads this for each new connection's handshake reads.
        $readTimeout = ini_get('mysqlnd.net_read_timeout');
        ini_set('mysqlnd.net_read_timeout', (string) self::TIMEOUT);
        $seconds = $this->seconds ?? static fn(): float => hrtime(true) / 1e9;
        $started = $seconds();
        try {
            for ($attempt = 1; $attempt <= $attempts; $attempt++) {
                try {
                    $connection = $connect($dsn, $settings['dbuser'], $password, $options);
                    unset($connection);
                    return true;
                } catch (\PDOException) {
                    // Try again, as db_connect_real() did, up to the cap and the retry window.
                }
                if ($seconds() - $started >= self::RETRY_WINDOW) {
                    break;
                }
            }
            return false;
        } finally {
            if ($readTimeout !== false) {
                ini_set('mysqlnd.net_read_timeout', $readTimeout);
            }
        }
    }

    /** A DSN value cannot carry ';', which would add a DSN option. */
    private static function dsnValue(string $value): string
    {
        if (str_contains($value, ';') || str_contains($value, "\0")) {
            throw new \InvalidArgumentException('Invalid remote database setting.');
        }
        return $value;
    }
}
