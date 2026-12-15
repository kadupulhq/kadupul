<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\DriverManager;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Infrastructure\Persistence\InstallationRealmGrantManager;
use Kadupul\Navigation\Application\Port\LinkAccess;
use Kadupul\Navigation\Infrastructure\Legacy\LegacyLinkStore;
use Kadupul\Platform\Contract\PlatformConfiguration;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Infrastructure\Legacy\ReadOnlyDatabaseSessionHandler;
use Kadupul\IdentityAccess\Infrastructure\Persistence\DbalRealmAccessChecker;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\BrowserWorkerMode;
use Kadupul\Platform\Contract\BrowserWorkerRunner;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * link.php's session cases, carried to the Symfony link page: the real
 * firewall, viewer access, link voter, realm reads and link lookup run against
 * stored file and database sessions. Installed content uses the native viewer,
 * whose session checks remain covered by LegacyLinkSessionTest.
 */
final class ExternalLinkViewSessionTest extends TestCase
{
    private string $directory;
    private \PDO $pdo;
    private bool $databaseSessions;
    private string $id;
    /** @var list<int> */
    private array $workerRuns = [];
    private int $lookups = 0;

    /** @return iterable<string, array{string, bool}> */
    public static function viewerStates(): iterable
    {
        foreach (['file' => false, 'database' => true] as $storage => $database) {
            foreach (['current', 'stale', 'unbound', 'locked', 'disabled', 'missing', 'query-failure', 'anonymous', 'auth-disabled', 'disabled-guest', 'no-realm'] as $state) {
                yield "$state:$storage" => [$state, $database];
            }
        }
    }

    /** Credentials and the account are checked before the link is looked up. */
    #[DataProvider('viewerStates')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheViewerIsConfirmedBeforeTheLinkIsRead(string $state, bool $databaseSessions): void
    {
        $this->open($databaseSessions, $state === 'unbound' ? null : 'stored-hash');
        match ($state) {
            'stale' => $this->pdo->exec("UPDATE user_auth SET password = 'replacement-hash'"),
            'locked' => $this->pdo->exec("UPDATE user_auth SET locked = 'on'"),
            'disabled' => $this->pdo->exec("UPDATE user_auth SET enabled = ''"),
            'missing' => $this->pdo->exec('DELETE FROM user_auth'),
            'query-failure' => $this->pdo->exec('DROP TABLE user_auth'),
            'auth-disabled' => $this->pdo->exec("UPDATE settings SET value = '0' WHERE name = 'auth_method'"),
            // The guest account serves guest pages while disabled for sign-in, as link.php admitted it.
            'disabled-guest' => $this->pdo->exec("UPDATE user_auth SET enabled = ''; UPDATE settings SET value = '9' WHERE name = 'guest_user'"),
            'no-realm' => $this->pdo->exec('DELETE FROM user_auth_realm WHERE realm_id = 10001'),
            default => null,
        };
        $response = $this->get('/links/1/view', $state !== 'anonymous');
        if (in_array($state, ['current', 'disabled-guest'], true)) {
            self::assertSame(200, $response->getStatusCode());
            self::assertStringContainsString('<iframe', (string) $response->getContent());
            // A URL link opens in a frame; only content-file links start the worker.
            self::assertSame([1, []], [$this->lookups, $this->workerRuns]);
            self::assertTrue($this->stored());
            return;
        }
        self::assertSame(match ($state) {
            'no-realm' => 403,
            'query-failure' => 503,
            default => 401,
        }, $response->getStatusCode());
        self::assertStringNotContainsString('<iframe', (string) $response->getContent());
        self::assertSame(0, $this->lookups, 'The link must not be read for a refused viewer.');
        self::assertSame([], $this->workerRuns);
        if (in_array($state, ['stale', 'locked', 'disabled', 'missing'], true)) {
            self::assertFalse($this->stored(), 'A session that no longer matches its account is revoked.');
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function storages(): iterable
    {
        yield 'file' => [false];
        yield 'database' => [true];
    }

    /** A grant or revocation takes effect on the next request; nothing caches a denial. */
    #[DataProvider('storages')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCommittedGrantsAndRevocationsApplyToTheNextRequest(bool $databaseSessions): void
    {
        $this->open($databaseSessions, 'stored-hash');
        $this->pdo->exec('DELETE FROM user_auth_realm WHERE realm_id = 10001');
        self::assertSame(403, $this->get('/links/1/view')->getStatusCode());
        // A rolled-back grant leaves the viewer refused.
        $this->pdo->beginTransaction();
        $this->pdo->exec('INSERT INTO user_auth_realm VALUES (9, 10001)');
        $this->pdo->rollBack();
        self::assertSame(403, $this->get('/links/1/view')->getStatusCode());

        $this->pdo->exec('INSERT INTO user_auth_realm VALUES (9, 10001); UPDATE user_auth SET reset_perms = reset_perms + 1');
        $granted = $this->get('/links/1/view');
        self::assertSame(200, $granted->getStatusCode());
        self::assertStringContainsString('<iframe', (string) $granted->getContent());
        self::assertStringNotContainsString('cactiRedirect', (string) $granted->getContent());
        self::assertSame(200, $this->get('/links/1/view')->getStatusCode());

        $this->pdo->exec('DELETE FROM user_auth_realm WHERE realm_id = 10001; UPDATE user_auth SET reset_perms = 2');
        self::assertSame(403, $this->get('/links/1/view')->getStatusCode());
        self::assertSame(2, $this->lookups, 'Only the two admitted requests read the link.');
        self::assertTrue($this->stored());
    }

    /** link.php's id and header query values are checked before the page is opened. */
    #[DataProvider('storages')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testTheLegacyAddressRejectsMalformedValues(bool $databaseSessions): void
    {
        $this->open($databaseSessions, 'stored-hash');
        foreach (['id[]=1', 'id=1&header[]=false', 'id=0', 'id=1x', 'id=123456789'] as $query) {
            self::assertSame(404, $this->get('/links/view/legacy?' . $query)->getStatusCode(), $query);
        }
        foreach (['id=1', 'id=1&header=false', 'id=1&header=true'] as $query) {
            $response = $this->get('/links/view/legacy?' . $query);
            self::assertSame(302, $response->getStatusCode(), $query);
            self::assertSame('/kadupul/app.php/links/1/view', $response->headers->get('Location'));
        }
        self::assertSame(0, $this->lookups);
        self::assertSame(405, $this->get('/links/view/legacy?id=1', true, 'POST')->getStatusCode());
        // An anonymous visitor learns nothing about the link.
        self::assertSame(401, $this->get('/links/view/legacy?id=1', false)->getStatusCode());
    }

    /** Store deletion expires direct and group grants, including when an identifier is reused. */
    #[DataProvider('storages')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testDeletedLinkExpiresEveryHolderCachedRealm(bool $databaseSessions): void
    {
        $this->open($databaseSessions, 'stored-hash');
        self::assertSame(200, $this->get('/links/1/view')->getStatusCode());
        $this->pdo->exec("INSERT INTO user_auth VALUES (11, 'member', 'on', '', 'member-hash', 0), (12, 'other', 'on', '', 'other-hash', 0)");
        $this->pdo->exec("INSERT INTO user_auth_group VALUES (3, 'on')");
        $this->pdo->exec('INSERT INTO user_auth_group_realm VALUES (3, 10001)');
        $this->pdo->exec('INSERT INTO user_auth_group_members VALUES (3, 11)');
        $this->pdo->exec('INSERT INTO user_auth_realm VALUES (12, 10002)');
        $database = $this->createStub(DatabaseConnection::class);
        $database->method('get')->willReturn($this->pdo);
        $configuration = $this->createStub(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['collector_id' => 1]);
        $store = new LegacyLinkStore(
            $database,
            $this->createStub(LinkAccess::class),
            $this->createStub(AuditTrail::class),
            $configuration,
            PlatformConfiguration::fromBootstrap(dirname(__DIR__, 2) . '/include', 1, '/', PHP_OS),
            new InstallationRealmGrantManager($database)
        );
        $store->mutate(1, [1], 'delete', $store->snapshot()['revision']);
        self::assertFalse($this->pdo->inTransaction());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM user_auth_realm WHERE realm_id = 10001')->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query('SELECT COUNT(*) FROM user_auth_group_realm')->fetchColumn());
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM user_auth_group_members')->fetchColumn());
        self::assertSame([9 => 1, 11 => 1, 12 => 0], array_map('intval', $this->pdo->query('SELECT id, reset_perms FROM user_auth ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR)));
        $this->pdo->exec("INSERT INTO external_links VALUES (1, 1, 'Later link', 'https://example.com/later', 'TAB', '', 'on', 0)");
        foreach ([1, 2] as $attempt) {
            $response = $this->get('/links/1/view');
            self::assertSame(403, $response->getStatusCode());
            self::assertStringNotContainsString('<iframe', (string) $response->getContent());
        }
        self::assertSame(1, $this->lookups, 'A reused identifier must not be read with a revoked grant.');
        self::assertTrue($this->stored(), 'Realm revocation does not revoke the authenticated session.');
    }

    private function open(bool $databaseSessions, ?string $boundPassword): void
    {
        $this->databaseSessions = $databaseSessions;
        $this->directory = sys_get_temp_dir() . '/link-session-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->directory, 0700));
        $this->pdo = new \PDO('sqlite:' . $this->directory . '/state.sqlite', options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
        $this->pdo->exec("CREATE TABLE user_auth (id INTEGER PRIMARY KEY, username TEXT, enabled TEXT, locked TEXT, password TEXT, reset_perms INTEGER NOT NULL DEFAULT 0);
            INSERT INTO user_auth VALUES (9, 'viewer', 'on', '', 'stored-hash', 0);
            CREATE TABLE settings (name TEXT, value TEXT);
            INSERT INTO settings VALUES ('auth_method', '1'), ('guest_user', '0'), ('i18n_language_support', '0');
            CREATE TABLE settings_user (user_id INTEGER, name TEXT, value TEXT);
            CREATE TABLE user_auth_realm (user_id INTEGER, realm_id INTEGER);
            INSERT INTO user_auth_realm VALUES (9, 10001);
            CREATE TABLE user_auth_group (id INTEGER, enabled TEXT);
            CREATE TABLE user_auth_group_members (group_id INTEGER, user_id INTEGER);
            CREATE TABLE user_auth_group_realm (group_id INTEGER, realm_id INTEGER);
            CREATE TABLE external_links (id INTEGER PRIMARY KEY, sortorder INTEGER, title TEXT, contentfile TEXT, style TEXT, extendedstyle TEXT, enabled TEXT, refresh INTEGER);
            INSERT INTO external_links VALUES (1, 1, 'Native viewer', 'https://example.com/native-viewer', 'TAB', '', 'on', 0);
            CREATE TABLE sessions (id TEXT PRIMARY KEY, data TEXT, access INTEGER)");
        session_save_path($this->directory);
        session_name('Cacti');
        self::assertTrue(session_start(['use_cookies' => false]));
        $_SESSION = ['cacti_cwd' => $this->directory, 'sess_user_id' => 9, 'sess_user_realms' => [10001 => false]];
        if ($boundPassword !== null) {
            $_SESSION['sess_user_credential'] = hash('sha256', $boundPassword);
        }
        $this->id = session_id();
        $payload = session_encode();
        self::assertTrue(session_write_close());
        if ($databaseSessions) {
            $this->pdo->prepare('INSERT INTO sessions VALUES (?, ?, ?)')->execute([$this->id, $payload, time()]);
        }
        $_ENV['SHELL_VERBOSITY'] = '-1';
        $_SERVER['SHELL_VERBOSITY'] = '-1';
    }

    private function stored(): bool
    {
        return $this->databaseSessions
            ? (int) $this->pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn() === 1
            : is_file($this->directory . '/sess_' . $this->id);
    }

    private function get(string $path, bool $cookie = true, string $method = 'GET'): Response
    {
        $_COOKIE = $cookie ? ['Cacti' => $this->id] : [];
        $test = $this;
        $pdo = new class ('sqlite:' . $this->directory . '/state.sqlite', $test) extends \PDO {
            public function __construct(string $dsn, private ExternalLinkViewSessionTest $test)
            {
                parent::__construct($dsn, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
            }

            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                if (str_contains($query, 'FROM external_links')) {
                    $this->test->countLookup();
                }

                return parent::prepare($query, $options);
            }
        };
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['root' => $this->directory, 'session_name' => 'Cacti', 'database_sessions' => $this->databaseSessions, 'url_path' => '/kadupul/', 'cookie_domain' => '', 'collector_id' => 1]);
        $connection = $this->createMock(DatabaseConnection::class);
        $connection->method('get')->willReturn($pdo);
        $runner = $this->createMock(BrowserWorkerRunner::class);
        $runner->method('run')->willReturnCallback(function (string $script, array $entry, int $actor, float $timeout = 60, bool $forward = true, BrowserWorkerMode $mode = BrowserWorkerMode::Read): array {
            $this->workerRuns[] = $actor;
            return ['found' => true, 'html' => ''];
        });
        $kernel = new Kernel('test', true);
        try {
            $kernel->boot();
            $container = $kernel->getContainer()->get('test.service_container');
            $container->set(LegacyConfiguration::class, $configuration);
            $container->set(DatabaseConnection::class, $connection);
            $container->set(ReadOnlyDatabaseSessionHandler::class, new ReadOnlyDatabaseSessionHandler($connection));
            $container->set(RealmAccessChecker::class, new DbalRealmAccessChecker(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->directory . '/state.sqlite'])));
            $container->set(BrowserWorkerRunner::class, $runner);
            $container->set(\Kadupul\Platform\Infrastructure\Symfony\LogLinkHelpExceptionSubscriber::class, new \Kadupul\Platform\Infrastructure\Symfony\LogLinkHelpExceptionSubscriber(new \Psr\Log\NullLogger()));
            $request = Request::create('/kadupul/app.php' . $path, $method, [], $_COOKIE, [], [
                'SCRIPT_NAME' => '/kadupul/app.php', 'PHP_SELF' => '/kadupul/app.php' . $path,
                'SCRIPT_FILENAME' => dirname(__DIR__, 2) . '/app.php',
            ]);
            $response = $kernel->handle($request);
            self::assertFalse($request->hasSession(), 'Symfony must not create a second session bag.');
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));

            return $response;
        } finally {
            $kernel->shutdown();
        }
    }

    /** @internal Called by the counting connection. */
    public function countLookup(): void
    {
        ++$this->lookups;
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_abort();
        }
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }
}
