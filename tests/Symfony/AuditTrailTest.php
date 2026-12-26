<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\AuditTrail;

use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyAuditTrail;
use Symfony\Component\Process\Process;

test('rejects path replacement despite cached stat', function (): void {
    $root = sys_get_temp_dir() . '/kadupul-audit-' . bin2hex(random_bytes(8));
    mkdir($root . '/log', 0700, true);
    $path = $root . '/log/kadupul-audit.jsonl';
    file_put_contents($path, 'original');
    chmod($path, 0600);
    try {
        $probe = new Process([PHP_BINARY, __DIR__ . '/audit_rotation_probe.php', $root]);
        $probe->mustRun();
        expect($probe->getOutput())->toBe('Audit path is not a private regular file.')
            ->and(file_get_contents($path . '.rotated'))->toBe('original')
            ->and(file_get_contents($path))->toBe('replacement');
    } finally {
        @unlink($path);
        @unlink($path . '.rotated');
        @rmdir($root . '/log');
        @rmdir($root);
    }
});

test('appends private json lines independently of generic logging', function (): void {
    $root = sys_get_temp_dir() . '/kadupul-audit-' . bin2hex(random_bytes(8));
    mkdir($root . '/log', 0700, true);
    try {
        $trail = new LegacyAuditTrail($root);
        foreach (['succeeded', 'failed'] as $outcome) {
            $trail->record(new AuditEvent(
                bin2hex(random_bytes(16)),
                42,
                'inventory.device.edit',
                'device',
                '7',
                AuditEvent::ALLOWED,
                $outcome,
                '2026-09-23T04:00:00Z',
            ));
        }
        $path = $root . '/log/kadupul-audit.jsonl';
        $lines = file($path, FILE_IGNORE_NEW_LINES);
        expect($lines)->toHaveCount(2)
            ->and(array_map(
                static fn(string $line): string => json_decode($line, true, 8, JSON_THROW_ON_ERROR)['outcome'],
                $lines,
            ))->toBe(['succeeded', 'failed'])
            ->and(fileperms($path) & 0777)->toBe(0600);
    } finally {
        @unlink($root . '/log/kadupul-audit.jsonl');
        @rmdir($root . '/log');
        @rmdir($root);
    }
});

test('creates private file without changing the process umask', function (): void {
    $root = sys_get_temp_dir() . '/kadupul-audit-' . bin2hex(random_bytes(8));
    mkdir($root . '/log', 0700, true);
    $path = $root . '/log/kadupul-audit.jsonl';
    $mask = umask(0);
    try {
        (new LegacyAuditTrail($root))->record(new AuditEvent(
            bin2hex(random_bytes(16)),
            42,
            'inventory.device.edit',
            'device',
            '7',
            AuditEvent::ALLOWED,
            'succeeded',
            '2026-09-23T04:00:00Z',
        ));

        expect(fileperms($path) & 0777)->toBe(0600)
            ->and(umask())->toBe(0);
    } finally {
        umask($mask);
        @unlink($path);
        @rmdir($root . '/log');
        @rmdir($root);
    }
});

test('private inode before publication and concurrent creation', function (): void {
    foreach (['0', '18'] as $mask) {
        foreach (['create', 'existing', 'concurrent', 'link-failure', 'temp-failure'] as $scenario) {
            $root = sys_get_temp_dir() . '/kadupul-private-' . bin2hex(random_bytes(8));
            mkdir($root . '/log', 0700, true);
            try {
                $coverage = \PHPUnit\Runner\CodeCoverage::instance()->isActive()
                    ? \PHPUnit\Runner\CodeCoverage::instance()->codeCoverage() : null;
                $source = (new \ReflectionClass(LegacyAuditTrail::class))->getFileName();
                $hash = hash_file('sha256', $source);
                $command = [PHP_BINARY, '-d', 'opcache.jit=0', '-d', 'opcache.jit_buffer_size=0', '-d', 'pcov.directory=/'];
                if ($coverage !== null) {
                    file_put_contents($root . '/coverage.php', '<?php define("AUDIT_TRAIL_TEST_COVERAGE", true); define("RRD_TEST_COVERAGE_DIRECTORY", __DIR__); require '
                        . var_export(dirname(__DIR__) . '/Fixtures/rrd-process-coverage.php', true) . ';');
                    $command[] = '-d';
                    $command[] = 'auto_prepend_file=' . $root . '/coverage.php';
                }
                $probe = new Process(array_merge($command, [__DIR__ . '/audit_creation_probe.php', $root, $mask, $scenario]));
                $probe->mustRun();
                $result = json_decode($probe->getOutput(), true, 8, JSON_THROW_ON_ERROR);
                if ($coverage !== null) {
                    $reports = glob($root . '/*.coverage');
                    expect($reports)->toHaveCount(1);
                    $child = unserialize(file_get_contents($reports[0]));
                    expect($child)->toBeInstanceOf(\SebastianBergmann\CodeCoverage\CodeCoverage::class);
                    \PHPUnit\Framework\Assert::assertArrayHasKey($source, $child->getData()->lineCoverage());
                    expect(hash_file('sha256', $source))->toBe($hash);
                    $coverage->merge($child);
                }
                expect($result['violations'])->toBe([])
                    ->and($result['mask'])->toBe((int) $mask)
                    ->and(glob($root . '/log/.kadupul-audit-*'))->toBe([]);
                if (str_ends_with($scenario, 'failure')) {
                    expect($result['error'])->toBe('Audit sink is unavailable.')
                        ->and($root . '/log/kadupul-audit.jsonl')->not->toBeFile();
                } else {
                    expect($result['error'])->toBeNull()
                        ->and($result['lines'])->toBe(in_array($scenario, ['concurrent', 'existing'], true) ? 2 : 1)
                        ->and(fileperms($root . '/log/kadupul-audit.jsonl') & 07777)->toBe(0600);
                }
            } finally {
                foreach (glob($root . '/log/*') as $file) {
                    unlink($file);
                }
                rmdir($root . '/log');
                foreach (glob($root . '/*') as $file) {
                    unlink($file);
                }
                rmdir($root);
            }
        }
    }
});

test('rejects symlink audit path', function (): void {
    $root = sys_get_temp_dir() . '/kadupul-audit-' . bin2hex(random_bytes(8));
    mkdir($root . '/log', 0700, true);
    file_put_contents($root . '/target', 'unchanged');
    symlink($root . '/target', $root . '/log/kadupul-audit.jsonl');
    try {
        $this->expectException(\RuntimeException::class);
        (new LegacyAuditTrail($root))->record(new AuditEvent(
            bin2hex(random_bytes(16)),
            null,
            'inventory.device.edit',
            'device',
            'unknown',
            AuditEvent::DENIED,
            AuditEvent::DENIED,
        ));
    } finally {
        @unlink($root . '/log/kadupul-audit.jsonl');
        @unlink($root . '/target');
        @rmdir($root . '/log');
        @rmdir($root);
    }
});

test('rejects existing audit file with permissive mode', function (): void {
    $root = sys_get_temp_dir() . '/kadupul-audit-' . bin2hex(random_bytes(8));
    mkdir($root . '/log', 0700, true);
    $path = $root . '/log/kadupul-audit.jsonl';
    file_put_contents($path, 'unchanged');
    chmod($path, 0644);
    try {
        $this->expectException(\RuntimeException::class);
        (new LegacyAuditTrail($root))->record(new AuditEvent(
            bin2hex(random_bytes(16)),
            null,
            'inventory.device.edit',
            'device',
            'unknown',
            AuditEvent::DENIED,
            AuditEvent::DENIED,
        ));
    } finally {
        expect(file_get_contents($path))->toBe('unchanged');
        @unlink($path);
        @rmdir($root . '/log');
        @rmdir($root);
    }
});

test('rejects existing audit file with special mode bits', function (): void {
    $root = sys_get_temp_dir() . '/kadupul-audit-' . bin2hex(random_bytes(8));
    mkdir($root . '/log', 0700, true);
    $path = $root . '/log/kadupul-audit.jsonl';
    file_put_contents($path, 'unchanged');
    try {
        $chmodWorked = chmod($path, 04600);
        clearstatcache(true, $path);
        if (!$chmodWorked || (fileperms($path) & 07777) !== 04600) {
            $this->markTestSkipped('The temporary filesystem does not preserve special permission bits.');
        }
        $this->expectException(\RuntimeException::class);
        (new LegacyAuditTrail($root))->record(new AuditEvent(
            bin2hex(random_bytes(16)),
            null,
            'inventory.device.edit',
            'device',
            'unknown',
            AuditEvent::DENIED,
            AuditEvent::DENIED,
        ));
    } finally {
        expect(file_get_contents($path))->toBe('unchanged');
        @unlink($path);
        @rmdir($root . '/log');
        @rmdir($root);
    }
});

test('reports audit publication failure with its cause', function (): void {
    assertOpenFailurePreservesHandler(false);
});

test('existing file open failure preserves its cause and handler', function (): void {
    if (PHP_OS_FAMILY === 'Windows' || (function_exists('posix_geteuid') && posix_geteuid() === 0)) {
        $this->markTestSkipped('This permission refusal requires an unprivileged POSIX user.');
    }
    assertOpenFailurePreservesHandler(true);
});

function assertOpenFailurePreservesHandler(bool $existing): void
{
    $root = sys_get_temp_dir() . '/kadupul-audit-' . bin2hex(random_bytes(8));
    mkdir($root . '/log', 0700, true);
    $path = $root . '/log/kadupul-audit.jsonl';
    if ($existing) {
        file_put_contents($path, 'unchanged');
        chmod($path, 0000);
    } else {
        mkdir($path, 0700);
    }
    $warnings = [];
    $sentinel = static function (int $severity, string $message) use (&$warnings): bool {
        $warnings[] = [$severity, $message];
        return true;
    };
    set_error_handler($sentinel);
    try {
        try {
            (new LegacyAuditTrail($root))->record(event());
            test()->fail('Expected opening the audit path to fail.');
        } catch (\RuntimeException $error) {
            expect($error->getMessage())->toBe('Audit sink is unavailable.');
            $cause = $error->getPrevious();
            expect($cause)->toBeInstanceOf(\ErrorException::class)
                ->and($cause->getMessage())->toContain($existing ? 'Failed to open stream' : 'link(')
                ->and($cause->getSeverity())->toBe(E_WARNING);
        }
        $active = set_error_handler(null);
        restore_error_handler();
        expect($active)->toBe($sentinel)
            ->and($warnings)->toBe([]);
    } finally {
        restore_error_handler();
        if ($existing) {
            chmod($path, 0600);
            expect(file_get_contents($path))->toBe('unchanged');
            unlink($path);
        } else {
            rmdir($path);
        }
        rmdir($root . '/log');
        rmdir($root);
    }
}

test('successful create and append restore the handler without warnings', function (): void {
    $root = sys_get_temp_dir() . '/kadupul-audit-' . bin2hex(random_bytes(8));
    mkdir($root . '/log', 0700, true);
    $warnings = [];
    $sentinel = static function (int $severity, string $message) use (&$warnings): bool {
        $warnings[] = [$severity, $message];
        return true;
    };
    set_error_handler($sentinel);
    try {
        $trail = new LegacyAuditTrail($root);
        foreach ([1, 2] as $expectedLines) {
            $trail->record(event());
            $active = set_error_handler(null);
            restore_error_handler();
            expect($active)->toBe($sentinel)
                ->and($warnings)->toBe([])
                ->and(file($root . '/log/kadupul-audit.jsonl', FILE_IGNORE_NEW_LINES))->toHaveCount($expectedLines);
        }
    } finally {
        restore_error_handler();
        unlink($root . '/log/kadupul-audit.jsonl');
        rmdir($root . '/log');
        rmdir($root);
    }
});

function event(): AuditEvent
{
    return new AuditEvent(bin2hex(random_bytes(16)), null, 'inventory.device.edit', 'device', 'unknown', AuditEvent::DENIED, AuditEvent::DENIED);
}
