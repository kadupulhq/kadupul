<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Fixtures;

use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyIdentityWorker;
use Kadupul\IdentityAccess\Infrastructure\Legacy\ReadOnlyDatabaseSessionHandler;
use Kadupul\IdentityAccess\Infrastructure\Legacy\SharedSession;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use PHPUnit\Framework\Attributes\After;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * The adapter every identity gateway runs its worker through, with the process
 * replaced: a test sets what the worker answers and reads which commands it
 * was given and what was audited.
 */
trait RecordedIdentityWorker
{
    /** @var array<string, mixed> */
    protected array $answer = ['status' => 'ok'];
    /** Whether the process ended well; null when that follows from the status it reported. */
    protected ?bool $processOk = null;
    protected bool $auditAvailable = true;
    /** @var list<array<string, mixed>> each command, with the script that was given it */
    protected array $commands = [];
    /** @var list<array{string, string, string}> action, target, outcome */
    protected array $events = [];
    /** @var list<array{int, string}> actor, decision */
    protected array $decisions = [];
    protected ?RequestStack $requests = null;
    protected ?\PDO $sessionDatabase = null;
    protected ?string $sessionDirectory = null;

    protected function worker(): LegacyIdentityWorker
    {
        $runner = $this->createStub(LegacyWorkerRunner::class);
        $runner->method('run')->willReturnCallback(function (string $script, string $marker, array $command): array {
            $this->commands[] = ['script' => $script] + $command;

            return ['output' => '', 'errors' => '', 'ok' => $this->processOk ?? ($this->answer['status'] ?? null) === 'ok', 'result' => $this->answer];
        });
        $audit = $this->createStub(AuditTrail::class);
        $audit->method('record')->willReturnCallback(function (AuditEvent $event): void {
            if (!$this->auditAvailable) {
                throw new \RuntimeException('The audit trail is unavailable.');
            }
            $this->events[] = [$event->action, $event->targetId, $event->outcome];
            $this->decisions[] = [$event->actorId, $event->decision];
        });

        return new LegacyIdentityWorker($runner, $audit, $this->session(), $this->requests());
    }

    protected function session(): SharedSession
    {
        $database = $this->createStub(DatabaseConnection::class);
        $database->method('get')->willReturn($this->sessionDatabase());
        $configuration = $this->createStub(LegacyConfiguration::class);
        $configuration->method('values')->willReturn([
            'session_name' => 'Cacti', 'database_sessions' => false, 'url_path' => '/', 'cookie_domain' => '', 'root' => '/srv/kadupul',
        ]);

        return new SharedSession($this->requests(), $configuration, new ReadOnlyDatabaseSessionHandler($database), $database);
    }

    /** The database that the browser session is checked and revoked in. */
    protected function sessionDatabase(): \PDO
    {
        if ($this->sessionDatabase === null) {
            $this->sessionDatabase = new \PDO('sqlite::memory:');
            $this->sessionDatabase->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
            $this->sessionDatabase->exec("INSERT INTO settings VALUES ('force_https', 'on')");
        }

        return $this->sessionDatabase;
    }

    protected function requests(): RequestStack
    {
        return $this->requests ??= new RequestStack();
    }

    /** @param array<string, string> $cookies */
    protected function browserRequest(array $cookies = []): void
    {
        $this->requests()->push(Request::create('https://example.test/', 'POST', [], $cookies, [], ['REMOTE_ADDR' => '192.0.2.7', 'HTTP_USER_AGENT' => 'Probe']));
    }

    /**
     * A browser request with the cookie of a stored native session. The caller
     * runs in a separate process: PHP keeps the session's id for the rest of it.
     *
     * @param \Closure(): void $store fills $_SESSION
     * @return string the session id
     */
    protected function browserSession(\Closure $store): string
    {
        $this->sessionDirectory = (string) realpath(sys_get_temp_dir()) . '/identity-session-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->sessionDirectory, 0700));
        session_save_path($this->sessionDirectory);
        session_name('Cacti');
        session_start(['use_cookies' => false]);
        $_SESSION = ['cacti_cwd' => '/srv/kadupul'];
        $store();
        $id = (string) session_id();
        session_write_close();
        $_COOKIE = ['Cacti' => $id];
        $this->browserRequest($_COOKIE);

        return $id;
    }

    protected function failure(\Closure $call): \Throwable
    {
        try {
            $call();
        } catch (\Throwable $error) {
            return $error;
        }
        self::fail('The call succeeded.');
    }

    #[After]
    protected function removeBrowserSession(): void
    {
        if ($this->sessionDirectory !== null) {
            $_COOKIE = [];
            (new Filesystem())->remove($this->sessionDirectory);
        }
    }
}
