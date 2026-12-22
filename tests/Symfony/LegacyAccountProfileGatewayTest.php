<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyAccountProfileGateway;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyIdentityWorker;
use Kadupul\IdentityAccess\Infrastructure\Legacy\ReadOnlyDatabaseSessionHandler;
use Kadupul\IdentityAccess\Infrastructure\Legacy\SharedSession;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class LegacyAccountProfileGatewayTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, bool, bool, string}> worker result, ok, revoked, outcome */
    public static function logouts(): iterable
    {
        yield 'revoked' => [['status' => 'ok', 'revoked' => true], true, true, AuditEvent::SUCCEEDED];
        yield 'not revoked' => [['status' => 'ok', 'revoked' => false], true, false, AuditEvent::FAILED];
        yield 'worker failure' => [['status' => 'failed'], false, false, AuditEvent::FAILED];
    }

    /** @param array<string, mixed> $result */
    #[DataProvider('logouts')]
    public function testEveryLogoutEverywhereIsAudited(array $result, bool $ok, bool $revoked, string $outcome): void
    {
        $runner = $this->createStub(LegacyWorkerRunner::class);
        $runner->method('run')->willReturn(['output' => '', 'errors' => '', 'ok' => $ok, 'result' => $result]);
        $events = [];
        $audit = $this->createStub(AuditTrail::class);
        $audit->method('record')->willReturnCallback(static function (AuditEvent $event) use (&$events): void {
            $events[] = [$event->actorId, $event->action, $event->targetId, $event->decision, $event->outcome];
        });
        $database = $this->createStub(DatabaseConnection::class);
        $requests = new RequestStack();
        $session = new SharedSession($requests, $this->createStub(LegacyConfiguration::class), new ReadOnlyDatabaseSessionHandler($database), $database);
        $gateway = new LegacyAccountProfileGateway(new LegacyIdentityWorker($runner, $audit, $session, $requests), $session);

        self::assertSame($revoked, $gateway->logoutEverywhere(19));
        self::assertSame([[19, 'account_profile.logout_everywhere', '19', AuditEvent::ALLOWED, $outcome]], $events);
    }

    /** @param array<string, mixed> $result */
    #[DataProvider('logouts')]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testOnlyAConfirmedRevocationEndsTheBrowsersOwnSession(array $result, bool $ok, bool $revoked): void
    {
        $directory = (string) realpath(sys_get_temp_dir()) . '/logout-everywhere-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory, 0700));
        try {
            session_save_path($directory);
            session_name('Cacti');
            session_start(['use_cookies' => false]);
            $credential = str_repeat('c', 64);
            $_SESSION = [
                'cacti_cwd' => '/srv/kadupul',
                'sess_user_id' => 19,
                'sess_user_credential' => $credential,
                'sess_remember_token' => ['user_id' => 19, 'hash' => hash('sha512', 'remembered')],
            ];
            $stored = $_SESSION;
            $file = $directory . '/sess_' . session_id();
            $_COOKIE = ['Cacti' => (string) session_id(), 'cacti_remembers' => '19,0,remembered'];
            session_write_close();

            $pdo = new \PDO('sqlite::memory:');
            $pdo->exec("CREATE TABLE settings (name TEXT, value TEXT);
                CREATE TABLE user_auth_cache (user_id INTEGER, token TEXT);
                INSERT INTO user_auth_cache VALUES (19, '" . hash('sha512', 'remembered') . "'), (19, 'another browser')");
            $database = $this->createStub(DatabaseConnection::class);
            $database->method('get')->willReturn($pdo);
            $configuration = $this->createStub(LegacyConfiguration::class);
            $configuration->method('values')->willReturn(['session_name' => 'Cacti', 'database_sessions' => false, 'url_path' => '/', 'cookie_domain' => '', 'root' => '/srv/kadupul']);
            $requests = new RequestStack();
            $requests->push(Request::create('https://example.test/account/profile/logout-everywhere', 'POST', [], $_COOKIE));
            $session = new SharedSession($requests, $configuration, new ReadOnlyDatabaseSessionHandler($database), $database);
            $commands = [];
            $runner = $this->createStub(LegacyWorkerRunner::class);
            $runner->method('run')->willReturnCallback(static function (mixed ...$arguments) use (&$commands, $result, $ok): array {
                $commands[] = json_encode($arguments, JSON_THROW_ON_ERROR);

                return ['output' => '', 'errors' => '', 'ok' => $ok, 'result' => $result];
            });
            $gateway = new LegacyAccountProfileGateway(new LegacyIdentityWorker($runner, $this->createStub(AuditTrail::class), $session, $requests), $session);

            self::assertSame($revoked, $gateway->logoutEverywhere(19));

            // The worker compares the session's own credential, so it has to be told which one that is.
            self::assertCount(1, $commands);
            self::assertStringContainsString($credential, $commands[0]);
            self::assertSame(!$revoked, is_file($file));
            self::assertSame($revoked ? [] : $stored, $_SESSION);
            self::assertSame(!$revoked, isset($_COOKIE['cacti_remembers']));
            self::assertSame(!$revoked, $requests->getCurrentRequest()?->cookies->has('cacti_remembers'));
            self::assertSame($revoked ? 1 : 2, (int) $pdo->query('SELECT COUNT(*) FROM user_auth_cache')->fetchColumn());
            self::assertSame(PHP_SESSION_NONE, session_status());
        } finally {
            $_COOKIE = [];
            foreach (glob($directory . '/*') ?: [] as $path) {
                unlink($path);
            }
            rmdir($directory);
        }
    }
}
