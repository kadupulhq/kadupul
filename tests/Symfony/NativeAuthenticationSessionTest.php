<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\NativeAuthenticationSession;

use ArgumentCountError;
use Kadupul\IdentityAccess\Infrastructure\Legacy\NativeAuthenticationSession;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;

use function Kadupul\Tests\isolated;

dataset('longer ids', function (): iterable {
    yield '48 characters' => [48];
    yield '64 characters' => [64];
});

function configureSidLength(int $length): void
{
    $deprecations = [];
    set_error_handler(static function (int $severity, string $message) use (&$deprecations): bool {
        if ($severity === E_DEPRECATED && str_contains($message, 'session.sid_length')) {
            $deprecations[] = $message;
            return true;
        }
        return false;
    }, E_DEPRECATED);
    try {
        expect(ini_set('session.sid_length', (string) $length))->not->toBeFalse();
    } finally {
        restore_error_handler();
    }
    // PHP 8.4 deprecates changing this existing supported setting.
    expect($deprecations)->toHaveCount(1);
}

dataset('database persistence outcomes', function (): iterable {
    yield 'confirmed insert' => ['valid', true];
    yield 'silent failed insert' => ['silent', false];
    yield 'throwing failed insert' => ['throw', false];
    yield 'unconfirmed zero-row insert' => ['ignored', false];
});

test('actual database session close requires confirmed persistence', function (string $mode, bool $admitted): void {
    isolated(function () use ($mode, $admitted): void {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, $mode === 'silent' ? \PDO::ERRMODE_SILENT : \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE sessions (id TEXT PRIMARY KEY, remote_addr TEXT, access INTEGER, data TEXT, user_id INTEGER, user_agent TEXT)');
        if ($mode !== 'valid') {
            $effect = $mode === 'ignored' ? 'IGNORE' : "ABORT, 'fixture insertion failure'";
            $pdo->exec('CREATE TRIGGER refuse_session BEFORE INSERT ON sessions BEGIN SELECT RAISE(' . $effect . '); END');
        }
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['root' => '/fixture', 'session_name' => 'AboutConfirmedUnit', 'database_sessions' => true, 'url_path' => '/', 'cookie_domain' => '']);
        $database = $this->createMock(DatabaseConnection::class);
        $database->method('get')->willReturn($pdo);
        $sessions = new NativeAuthenticationSession($configuration, $database);
        $request = Request::create('/about');
        try {
            try {
                $id = $sessions->establish(9, $request, '127.0.0.1', hash('sha256', 'fixture-password'));
                expect($admitted)->toBeTrue('Failed native persistence must never publish a credential.')
                    ->and(session_status())->toBe(PHP_SESSION_NONE)
                    ->and((int) $pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn())->toBe(1)
                    ->and((string) $pdo->query('SELECT data FROM sessions')->fetchColumn())->toContain('sess_user_id|i:9;')
                    ->and((string) $pdo->query('SELECT data FROM sessions')->fetchColumn())->toContain('sess_user_credential|s:64:"' . hash('sha256', 'fixture-password') . '";');
                $sessions->publish($id, $request);
                $sessions->revoke($id, $request);
            } catch (\Throwable $failure) {
                if ($admitted || $failure instanceof \PHPUnit\Framework\AssertionFailedError) {
                    throw $failure;
                }
                expect($failure)->toBeInstanceOf(\RuntimeException::class)
                    ->and(session_status())->toBe(PHP_SESSION_NONE);
            }
            expect((int) $pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn())->toBe(0);
        } finally {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_abort();
            }
        }
    });
})->with('database persistence outcomes');

test('long configured file id persists publishes and revokes', function (int $length): void {
    isolated(function () use ($length): void {
        configureSidLength($length);
        $directory = sys_get_temp_dir() . '/about-long-sid-' . bin2hex(random_bytes(8));
        mkdir($directory);
        session_save_path($directory);
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['root' => $directory, 'session_name' => 'AboutLongUnit', 'database_sessions' => false, 'url_path' => '/', 'cookie_domain' => '']);
        $database = $this->createMock(DatabaseConnection::class);
        $database->expects($this->never())->method('get');
        $sessions = new NativeAuthenticationSession($configuration, $database);
        $request = Request::create('/about');
        try {
            $id = $sessions->establish(9, $request, '127.0.0.1', hash('sha256', 'fixture-password'));
            expect(strlen($id))->toBe($length)
                ->and(file_get_contents($directory . '/sess_' . $id))->toContain('sess_user_id|i:9;')
                ->and(file_get_contents($directory . '/sess_' . $id))->toContain('sess_user_credential|s:64:"' . hash('sha256', 'fixture-password') . '";');
            $sessions->publish($id, $request);
            $sessions->revoke($id, $request);
            expect(glob($directory . '/sess_*'))->toBe([]);
        } finally {
            foreach (glob($directory . '/sess_*') as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    });
})->with('longer ids');

test('database capacity refuses long configuration before persistence', function (int $length): void {
    isolated(function () use ($length): void {
        configureSidLength($length);
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['database_sessions' => true]);
        $database = $this->createMock(DatabaseConnection::class);
        $database->expects($this->never())->method('get');
        expect(fn() => (new NativeAuthenticationSession($configuration, $database))->establish(9, Request::create('/about'), '127.0.0.1', hash('sha256', 'fixture-password')))->toThrow(function (RuntimeException $failure): void {
            expect($failure->getMessage())->toBe('Configured authentication session ID exceeds storage capacity.')
                ->and(session_status())->toBe(PHP_SESSION_NONE)
                ->and(session_id())->toBe('');
        }, message: 'A configured ID larger than VARCHAR(32) must be refused.');
    });
})->with('longer ids');

dataset('invalid credentials', function (): iterable {
    yield 'empty' => [''];
    yield 'short' => ['generation'];
    yield 'uppercase' => [str_repeat('A', 64)];
    yield 'nonhexadecimal' => [str_repeat('g', 64)];
    yield 'trailing whitespace' => [str_repeat('a', 64) . ' '];
});

test('malformed credential is refused before any session write', function (string $credential): void {
    isolated(function () use ($credential): void {
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->expects($this->never())->method('values');
        $database = $this->createMock(DatabaseConnection::class);
        $database->expects($this->never())->method('get');
        expect(fn() => (new NativeAuthenticationSession($configuration, $database))->establish(9, Request::create('/about'), '127.0.0.1', $credential))->toThrow(function (RuntimeException $failure): void {
            expect($failure->getMessage())->toBe('Authentication session cannot be established.')
                ->and(session_status())->toBe(PHP_SESSION_NONE)
                ->and(session_id())->toBe('');
        }, message: 'A malformed generation must not initialize or write a session.');
    });
})->with('invalid credentials');

test('omitted credential cannot use the former session api', function (): void {
    isolated(function (): void {
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->expects($this->never())->method('values');
        $database = $this->createMock(DatabaseConnection::class);
        $database->expects($this->never())->method('get');
        try {
            (new NativeAuthenticationSession($configuration, $database))->establish(9, Request::create('/about'), '127.0.0.1');
            $this->fail('An omitted generation must not initialize or write a session.');
        } catch (ArgumentCountError) {
            expect(session_status())->toBe(PHP_SESSION_NONE)
                ->and(session_id())->toBe('');
        }
    });
});

test('an installation without a session name starts no session', function (): void {
    isolated(function (): void {
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['root' => sys_get_temp_dir(), 'database_sessions' => false, 'url_path' => '/', 'cookie_domain' => '']);
        $database = $this->createMock(DatabaseConnection::class);
        $database->expects($this->never())->method('get');
        configureSidLength(48);

        expect(fn() => (new NativeAuthenticationSession($configuration, $database))->establish(9, Request::create('/about'), '127.0.0.1', str_repeat('a', 64)))->toThrow(function (RuntimeException $failure): void {
            expect($failure->getMessage())->toBe('Authentication session name is not configured.')
                ->and(session_status())->toBe(PHP_SESSION_NONE);
        }, message: 'A session was started under no name.');
    });
});
