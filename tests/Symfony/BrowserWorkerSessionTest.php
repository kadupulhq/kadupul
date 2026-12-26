<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\BrowserWorkerSession;

use Kadupul\Platform\Infrastructure\Legacy\BrowserWorkerSession;
use Kadupul\Tests\NativeCoverageStack;

use function Kadupul\Tests\inIsolatedProcess;
use function Kadupul\Tests\isolated;

beforeEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    $this->directory = sys_get_temp_dir() . '/browser-worker-session-' . bin2hex(random_bytes(8));
    expect(mkdir($this->directory, 0700))->toBeTrue();
    session_save_path($this->directory);
    session_id(bin2hex(random_bytes(16)));
    ini_set('session.use_cookies', '0');
});

afterEach(function (): void {
    if (!inIsolatedProcess()) {
        return;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_abort();
    }
    if (is_dir($this->directory . '/coverage')) {
        foreach (glob($this->directory . '/coverage/*') ?: [] as $report) unlink($report);
        rmdir($this->directory . '/coverage');
    }
    foreach (glob($this->directory . '/*') ?: [] as $file) {
        unlink($file);
    }
    rmdir($this->directory);
});

dataset('previous results', function (): iterable {
    yield 'explicit handled' => [true];
    yield 'legacy null handled' => [null];
});

test('close persists through native handler and restores and delegates the error handler', function (?bool $result): void {
    isolated(function () use ($result): void {
        session_set_save_handler(new class extends \SessionHandler {
            public function write(string $id, string $data): bool
            {
                trigger_error('Unrelated native fixture notice', E_USER_NOTICE);
                return parent::write($id, $data);
            }
        }, true);
        $noticed = 0;
        $handler = static function (int $severity) use (&$noticed, $result): ?bool {
            if ($severity === E_USER_NOTICE) {
                $noticed++;
                return $result;
            }
            return false;
        };
        set_error_handler($handler);
        try {
            expect(session_start())->toBeTrue();
            $_SESSION = ['state' => 'kept'];
            $id = session_id();
            BrowserWorkerSession::close();
            expect(session_status())->toBe(PHP_SESSION_NONE)
                ->and($noticed)->toBe(1)
                ->and(file_get_contents($this->directory . '/sess_' . $id))->toBe('state|s:4:"kept";');
            $restored = set_error_handler(static fn() => false);
            restore_error_handler();
            expect($restored)->toBe($handler);
        } finally {
            restore_error_handler();
        }
    });
})->with('previous results');

test('inactive session is refused and restores the previous error handler', function (): void {
    isolated(function (): void {
        expect(session_status())->toBe(PHP_SESSION_NONE);
        $handler = static fn(): bool => false;
        set_error_handler($handler);
        try {
            $failure = null;
            try {
                BrowserWorkerSession::close();
            } catch (\RuntimeException $error) {
                $failure = $error;
            }
            expect($failure)->not->toBeNull()
                ->and($failure->getMessage())->toBe('Native session close could not be confirmed.')
                ->and(session_status())->toBe(PHP_SESSION_NONE);
            $restored = set_error_handler(static fn(): bool => false);
            restore_error_handler();
            expect($restored)->toBe($handler);
        } finally {
            restore_error_handler();
        }
    });
});

test('unavailable native close aborts the real session without publishing changed state', function (): void {
    isolated(function (): void {
        expect(session_start())->toBeTrue();
        $_SESSION = ['state' => 'kept'];
        $identity = session_id();
        expect(session_write_close())->toBeTrue();
        $root = dirname(__DIR__, 2);
        $environment = [];
        $stack = null;
        if (\PHPUnit\Runner\CodeCoverage::instance()->isActive()) {
            require_once __DIR__ . '/NativeCoverageStack.php';
            $stack = NativeCoverageStack::capture($root);
            expect(mkdir($this->directory . '/coverage', 0700))->toBeTrue();
            $environment['KADUPUL_SESSION_CLOSE_COVERAGE_STACK'] = json_encode($stack, JSON_THROW_ON_ERROR);
        }
        $child = new \Symfony\Component\Process\Process([PHP_BINARY,'-d','auto_prepend_file=','-d','pcov.directory=' . $root,'-d','disable_functions=' . trim((string) ini_get('disable_functions') . ',session_write_close', ','),$root . '/tests/Fixtures/browser-session-close-unavailable.php'], null, $environment, json_encode(['directory' => $this->directory,'id' => $identity], JSON_THROW_ON_ERROR));
        $child->mustRun();
        expect($child->getErrorOutput())->toBe('')
            ->and(json_decode($child->getOutput(), true, 8, JSON_THROW_ON_ERROR))->toBe(['available' => false,'failure' => \Error::class,'status' => PHP_SESSION_NONE,'unchanged' => true])
            ->and(file_get_contents($this->directory . '/sess_' . $identity))->toBe('state|s:4:"kept";')
            ->and($child->getOutput())->not->toContain('PRIVATE-');
        if ($stack !== null) {
            require_once $root . '/tests/Helpers/NativeChildCoverageEvidence.php';
            $reports = glob($this->directory . '/coverage/*.coverage');
            expect($reports)->toBeArray()
                ->toHaveCount(1);
            $sources = ['composer.lock','tests/composer.lock','tests/Symfony/NativeCoverageStack.php','tests/Fixtures/rrd-process-coverage.php','tests/Helpers/NativeChildCoverageEvidence.php','tests/Symfony/BrowserWorkerSessionTest.php','src/Platform/Infrastructure/Legacy/BrowserWorkerSession.php'];
            $producer = 'tests/Fixtures/browser-session-close-unavailable.php';
            $markers = ['native-close-refusal-and-persisted-state-observed'];
            $helper = 'src/Platform/Infrastructure/Legacy/BrowserWorkerSession.php';
            $coverage = \NativeChildCoverageEvidence::load($reports[0], $root, $producer, 'disabled-native-close', $sources, $markers, [$helper], $stack);
            expect(\NativeChildCoverageEvidence::verifyRejections($reports[0], $root, $producer, 'disabled-native-close', $sources, $markers, [$helper], $helper, $stack))->toBe(count($sources) + count($markers) + 15);
            $abort = array_keys(array_map('trim', file($root . '/' . $helper, FILE_IGNORE_NEW_LINES)), 'session_abort();', true);
            expect($abort)->toHaveCount(1)
                ->and($coverage->getData()->lineCoverage()[realpath($root . '/' . $helper)][$abort[0] + 1])->not->toBeEmpty();
            \PHPUnit\Runner\CodeCoverage::instance()->codeCoverage()->merge($coverage);
        }
    });
});

test('handler write failure does not become a confirmed close', function (): void {
    isolated(function (): void {
        session_set_save_handler(new class extends \SessionHandler {
            public function write(string $id, string $data): bool
            {
                return false;
            }
        }, true);
        expect(session_start())->toBeTrue();
        $_SESSION = ['private_canary' => 'never echo this'];
        $failure = null;
        try {
            BrowserWorkerSession::close();
        } catch (\RuntimeException $error) {
            $failure = $error;
        }
        expect($failure)->not->toBeNull()
            ->and($failure->getMessage())->toBe('Native session handler write could not be confirmed.')
            ->and(session_status())->toBe(PHP_SESSION_NONE);
    });
});
