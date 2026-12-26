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
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * link.php's session cases, carried to the Symfony link page: the real
 * firewall, viewer access, link voter, realm reads and link lookup run against
 * stored file and database sessions. Installed content uses the native viewer,
 * whose session checks remain covered by LegacyLinkSessionTest.
 */
abstract class ExternalLinkViewSessionFixture extends TestCase
{
    protected string $directory;

    protected \PDO $pdo;

    protected bool $databaseSessions;

    protected string $id;

    /** @var list<int> */
    protected array $workerRuns = [];

    protected int $lookups = 0;

    /** @return iterable<string, array{string, bool}> */
    public static function viewerStates(): iterable
    {
        foreach (['file' => false, 'database' => true] as $storage => $database) {
            foreach (['current', 'stale', 'unbound', 'locked', 'disabled', 'missing', 'query-failure', 'anonymous', 'auth-disabled', 'disabled-guest', 'no-realm'] as $state) {
                yield "$state:$storage" => [$state, $database];
            }
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function storages(): iterable
    {
        yield 'file' => [false];
        yield 'database' => [true];
    }

    protected function open(bool $databaseSessions, ?string $boundPassword): void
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

    protected function stored(): bool
    {
        return $this->databaseSessions
            ? (int) $this->pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn() === 1
            : is_file($this->directory . '/sess_' . $this->id);
    }

    protected function get(string $path, bool $cookie = true, string $method = 'GET'): Response
    {
        $_COOKIE = $cookie ? ['Cacti' => $this->id] : [];
        $test = $this;
        $pdo = new class ('sqlite:' . $this->directory . '/state.sqlite', $test) extends \PDO {
            public function __construct(string $dsn, private ExternalLinkViewSessionFixture $test)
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
        if (!isset($this->directory)) {
            return;
        }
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

pest()->extend(ExternalLinkViewSessionFixture::class);

dataset('viewer states', ExternalLinkViewSessionFixture::viewerStates(...));

dataset('storages', ExternalLinkViewSessionFixture::storages(...));

/** Credentials and the account are checked before the link is looked up. */
test('the viewer is confirmed before the link is read', function (string $state, bool $databaseSessions): void {
    \Kadupul\Tests\isolated(function () use ($state, $databaseSessions): void {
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
            expect($response->getStatusCode())->toBe(200);
            expect((string) $response->getContent())->toContain('<iframe');
            // A URL link opens in a frame; only content-file links start the worker.
            expect([$this->lookups, $this->workerRuns])->toBe([1, []]);
            expect($this->stored())->toBeTrue();
            return;
        }
        expect($response->getStatusCode())->toBe(match ($state) {
            'no-realm' => 403,
            'query-failure' => 503,
            default => 401,
        });
        self::assertStringNotContainsString('<iframe', (string) $response->getContent());
        expect($this->lookups)->toBe(0, 'The link must not be read for a refused viewer.');
        expect($this->workerRuns)->toBe([]);
        if (in_array($state, ['stale', 'locked', 'disabled', 'missing'], true)) {
            expect($this->stored())->toBeFalse('A session that no longer matches its account is revoked.');
        }
    });
})->with('viewer states');

/** A grant or revocation takes effect on the next request; nothing caches a denial. */
test('committed grants and revocations apply to the next request', function (bool $databaseSessions): void {
    \Kadupul\Tests\isolated(function () use ($databaseSessions): void {
        $this->open($databaseSessions, 'stored-hash');
        $this->pdo->exec('DELETE FROM user_auth_realm WHERE realm_id = 10001');
        expect($this->get('/links/1/view')->getStatusCode())->toBe(403);
        // A rolled-back grant leaves the viewer refused.
        $this->pdo->beginTransaction();
        $this->pdo->exec('INSERT INTO user_auth_realm VALUES (9, 10001)');
        $this->pdo->rollBack();
        expect($this->get('/links/1/view')->getStatusCode())->toBe(403);

        $this->pdo->exec('INSERT INTO user_auth_realm VALUES (9, 10001); UPDATE user_auth SET reset_perms = reset_perms + 1');
        $granted = $this->get('/links/1/view');
        expect($granted->getStatusCode())->toBe(200);
        expect((string) $granted->getContent())->toContain('<iframe');
        self::assertStringNotContainsString('cactiRedirect', (string) $granted->getContent());
        expect($this->get('/links/1/view')->getStatusCode())->toBe(200);

        $this->pdo->exec('DELETE FROM user_auth_realm WHERE realm_id = 10001; UPDATE user_auth SET reset_perms = 2');
        expect($this->get('/links/1/view')->getStatusCode())->toBe(403);
        expect($this->lookups)->toBe(2, 'Only the two admitted requests read the link.');
        expect($this->stored())->toBeTrue();
    });
})->with('storages');

/** link.php's id and header query values are checked before the page is opened. */
test('the legacy address rejects malformed values', function (bool $databaseSessions): void {
    \Kadupul\Tests\isolated(function () use ($databaseSessions): void {
        $this->open($databaseSessions, 'stored-hash');
        foreach (['id[]=1', 'id=1&header[]=false', 'id=0', 'id=1x', 'id=123456789'] as $query) {
            expect($this->get('/links/view/legacy?' . $query)->getStatusCode())->toBe(404, $query);
        }
        foreach (['id=1', 'id=1&header=false', 'id=1&header=true'] as $query) {
            $response = $this->get('/links/view/legacy?' . $query);
            expect($response->getStatusCode())->toBe(302, $query);
            expect($response->headers->get('Location'))->toBe('/kadupul/app.php/links/1/view');
        }
        expect($this->lookups)->toBe(0);
        expect($this->get('/links/view/legacy?id=1', true, 'POST')->getStatusCode())->toBe(405);
        // An anonymous visitor learns nothing about the link.
        expect($this->get('/links/view/legacy?id=1', false)->getStatusCode())->toBe(401);
    });
})->with('storages');

/** Store deletion expires direct and group grants, including when an identifier is reused. */
test('deleted link expires every holder cached realm', function (bool $databaseSessions): void {
    \Kadupul\Tests\isolated(function () use ($databaseSessions): void {
        $this->open($databaseSessions, 'stored-hash');
        expect($this->get('/links/1/view')->getStatusCode())->toBe(200);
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
        expect($this->pdo->inTransaction())->toBeFalse();
        expect((int) $this->pdo->query('SELECT COUNT(*) FROM user_auth_realm WHERE realm_id = 10001')->fetchColumn())->toBe(0);
        expect((int) $this->pdo->query('SELECT COUNT(*) FROM user_auth_group_realm')->fetchColumn())->toBe(0);
        expect((int) $this->pdo->query('SELECT COUNT(*) FROM user_auth_group_members')->fetchColumn())->toBe(1);
        expect(array_map('intval', $this->pdo->query('SELECT id, reset_perms FROM user_auth ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR)))->toBe([9 => 1, 11 => 1, 12 => 0]);
        $this->pdo->exec("INSERT INTO external_links VALUES (1, 1, 'Later link', 'https://example.com/later', 'TAB', '', 'on', 0)");
        foreach ([1, 2] as $attempt) {
            $response = $this->get('/links/1/view');
            expect($response->getStatusCode())->toBe(403);
            self::assertStringNotContainsString('<iframe', (string) $response->getContent());
        }
        expect($this->lookups)->toBe(1, 'A reused identifier must not be read with a revoked grant.');
        expect($this->stored())->toBeTrue('Realm revocation does not revoke the authenticated session.');
    });
})->with('storages');
