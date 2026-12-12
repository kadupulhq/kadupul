<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\IdentityAccess\Application\Port\LoginRateLimitDecision;
use Kadupul\IdentityAccess\Application\Port\LoginRateLimiter;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Contract\OperatorLog;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;

/**
 * A kernel on the session firewall against MariaDB and the cacti.sql
 * schema, with a browser's cookie jar: the harness the sign-in, password
 * change and second-factor contracts share.
 */
abstract class NativeFirewallTestCase extends TestCase
{
    protected const array TABLES = [
        'settings', 'settings_user', 'user_auth', 'user_auth_realm', 'user_auth_group', 'user_auth_group_members',
        'user_auth_group_realm', 'user_auth_cache', 'user_log', 'user_domains', 'sessions', 'plugin_config',
        'user_auth_two_factor', 'user_auth_two_factor_recovery', 'user_auth_two_factor_policy',
    ];
    protected const string PASSWORD = 'Correct-Horse-9';
    protected const string SAME_ORIGIN = 'same-origin';

    protected \PDO $admin;
    protected string $schema;
    protected Connection $database;
    protected Kernel $kernel;
    protected ContainerInterface $container;
    protected ?Response $response = null;
    /** @var array<string, string> */
    protected array $cookies = [];
    /** @var list<string> */
    protected array $log = [];

    protected function setUp(): void
    {
        $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
        if (!$dsn) {
            self::markTestSkipped('KADUPUL_TEST_MYSQL_DSN is required for the sign-in firewall contracts.');
        }
        $user = getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: (getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root');
        $password = getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: (getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '');
        $this->admin = new \PDO($dsn, $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $this->schema = 'login_test_' . bin2hex(random_bytes(8));
        $this->admin->exec('CREATE DATABASE `' . $this->schema . '` CHARACTER SET utf8mb4');
        $this->admin->exec('USE `' . $this->schema . '`');
        $schema = file_get_contents(dirname(__DIR__, 3) . '/cacti.sql');
        self::assertIsString($schema);
        foreach (static::TABLES as $table) {
            self::assertSame(1, preg_match('/CREATE TABLE `?' . $table . '`?\s*\([^;]*;/s', $schema, $match), $table);
            $this->admin->exec($match[0]);
        }
        preg_match_all('/(\w+)=([^;]*)/', substr($dsn, 6), $pairs, PREG_SET_ORDER);
        $options = array_column($pairs, 2, 1);
        $this->database = DriverManager::getConnection([
            'driver' => 'pdo_mysql', 'host' => $options['host'] ?? '127.0.0.1', 'port' => (int) ($options['port'] ?? 3306),
            'dbname' => $this->schema, 'user' => $user, 'password' => $password, 'charset' => 'utf8mb4',
        ]);
        $this->database->executeStatement("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");

        $this->setting('secpass_lockfailed', '3');
        $this->setting('secpass_unlocktime', '60');
        $this->setting('auth_method', '1');
        $this->addUser(1, 'admin', [8, 15]);

        $this->kernel = new Kernel('test', false);
        $this->kernel->boot();
        $container = $this->kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);
        $this->container = $container;
        foreach (['doctrine.dbal.local_connection', 'doctrine.dbal.main_connection', 'doctrine.dbal.web_connection'] as $connection) {
            $container->set($connection, $this->database);
        }
        $native = $this->createStub(DatabaseConnection::class);
        $native->method('get')->willReturn($this->admin);
        $container->set(DatabaseConnection::class, $native);
        $configuration = $this->createStub(LegacyConfiguration::class);
        $configuration->method('values')->willReturn($this->configurationValues());
        $container->set(LegacyConfiguration::class, $configuration);
        $log = $this->createStub(OperatorLog::class);
        $log->method('record')->willReturnCallback(function (string $environ, string $message): void {
            $this->log[] = $environ . ' ' . $message;
        });
        $container->set(OperatorLog::class, $log);
        $pool = $container->get('cache.login_rate_limiter');
        self::assertInstanceOf(\Psr\Cache\CacheItemPoolInterface::class, $pool);
        $pool->clear();
    }

    /** @return array<string, mixed> the include/config.php values the kernel sees */
    protected function configurationValues(): array
    {
        return ['url_path' => '/kadupul/', 'auth_login_timing_floor_ms' => 1000, 'session_name' => 'Cacti', 'database_sessions' => false];
    }

    protected function tearDown(): void
    {
        if (isset($this->kernel)) {
            $this->kernel->shutdown();
        }
        if (isset($this->database)) {
            $this->database->close();
        }
        if (isset($this->admin)) {
            $this->admin->exec('DROP DATABASE IF EXISTS `' . $this->schema . '`');
        }
    }

    protected function pageError(): string
    {
        return trim($this->xpath()->evaluate('string(//*[@role="alert"])'));
    }

    protected function login(string $username, string $password, string $fetchSite = self::SAME_ORIGIN, ?string $realm = null): void
    {
        $this->request('POST', '/login', [
            'login_username' => $username,
            'login_password' => $password,
            '_csrf_token' => 'csrf-token',
        ] + ($realm === null ? [] : ['realm' => $realm]), [], ['HTTP_SEC_FETCH_SITE' => $fetchSite]);
    }

    /** @return array<string, string> */
    protected function followedError(): string
    {
        $this->request('GET', '/login');

        return trim($this->xpath()->evaluate('string(//*[contains(@class, "loginErrors")])'));
    }

    protected function sessionId(): ?string
    {
        return $this->cookies['KadupulTestSession'] ?? null;
    }

    /**
     * One request through the kernel with the cookies earlier responses set,
     * as a browser on the same origin would send them.
     *
     * @param array<string, mixed> $parameters
     * @param array<string, string> $server
     */
    protected function request(string $method, string $uri, array $parameters = [], array $files = [], array $server = []): void
    {
        $request = Request::create('http://localhost' . $uri, $method, $parameters, $this->cookies, $files, $server + ['REMOTE_ADDR' => '127.0.0.1']);
        $this->response = $this->kernel->handle($request);
        if (getenv('LOGIN_TEST_DEBUG') && $this->response->getStatusCode() >= 400) {
            fwrite(STDERR, $method . ' ' . $uri . ' ' . $this->response->getStatusCode() . "\n" . substr(strip_tags((string) $this->response->getContent()), 0, 1500) . "\n");
        }
        $this->kernel->terminate($request, $this->response);
        foreach ($this->response->headers->getCookies() as $cookie) {
            if ($cookie->isCleared() || $cookie->getValue() === null) {
                unset($this->cookies[$cookie->getName()]);
            } else {
                $this->cookies[$cookie->getName()] = $cookie->getValue();
            }
        }
    }

    /**
     * A request handed to a controller without the firewall in front, as a
     * misconfigured access rule would let through: the controllers' own
     * guards must still fail closed.
     *
     * @param array<string, mixed> $parameters
     */
    protected function directRequest(string $method, ?TokenInterface $token, array $parameters = []): Request
    {
        $request = Request::create('http://localhost/', $method, $parameters, [], [], ['REMOTE_ADDR' => '127.0.0.1']);
        $request->setSession(new Session(new MockArraySessionStorage()));
        $stack = $this->container->get('request_stack');
        self::assertInstanceOf(RequestStack::class, $stack);
        $stack->push($request);
        $tokens = $this->container->get('security.token_storage');
        self::assertInstanceOf(TokenStorageInterface::class, $tokens);
        $tokens->setToken($token);

        return $request;
    }

    protected function response(): Response
    {
        self::assertNotNull($this->response);

        return $this->response;
    }

    protected function xpath(): \DOMXPath
    {
        $document = new \DOMDocument();
        self::assertTrue(@$document->loadHTML((string) $this->response()->getContent()));

        return new \DOMXPath($document);
    }

    protected function nodes(string $expression): int
    {
        $nodes = $this->xpath()->query($expression);
        self::assertInstanceOf(\DOMNodeList::class, $nodes);

        return $nodes->length;
    }

    /** @return list<array{0: string, 1: int, 2: int}> */
    protected function userLog(): array
    {
        return array_map(
            static fn(array $row): array => [(string) $row['username'], (int) $row['user_id'], (int) $row['result']],
            $this->database->fetchAllAssociative('SELECT username, user_id, result FROM user_log ORDER BY result, time'),
        );
    }

    /** @return array{failed_attempts: string, locked: string} */
    protected function lockState(): array
    {
        $row = $this->database->fetchAssociative('SELECT failed_attempts, `locked` FROM user_auth WHERE id = 1');
        self::assertIsArray($row);

        return ['failed_attempts' => (string) $row['failed_attempts'], 'locked' => (string) $row['locked']];
    }

    /** @param list<int> $realms */
    protected function addUser(int $id, string $username, array $realms): void
    {
        $this->database->insert('user_auth', [
            'id' => $id, 'username' => $username, 'realm' => 0,
            'password' => password_hash(self::PASSWORD, PASSWORD_DEFAULT), 'enabled' => 'on', 'login_opts' => 1,
        ]);
        foreach ($realms as $realm) {
            $this->database->insert('user_auth_realm', ['user_id' => $id, 'realm_id' => $realm]);
        }
    }

    protected function setting(string $name, string $value): void
    {
        $this->database->insert('settings', ['name' => $name, 'value' => $value]);
    }
}
