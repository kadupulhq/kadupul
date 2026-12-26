<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\InstallerRuntimeComparison;

use Kadupul\Platform\Infrastructure\Legacy\InstallerRuntimeComparison;
use Kadupul\Platform\Infrastructure\Legacy\InstallerRuntimeSnapshot;
use Symfony\Component\Filesystem\Filesystem;

beforeEach(function (): void {
    $this->directory = sys_get_temp_dir() . '/installer-comparison-' . bin2hex(random_bytes(12));
    $this->secret = bin2hex(random_bytes(32));
    $this->oldSecret = getenv('APP_SECRET', true);
    $this->hadEnvironment = array_key_exists('APP_SECRET', $_ENV);
    $this->oldEnvironment = $_ENV['APP_SECRET'] ?? null;
    $filesystem = new Filesystem();
    $filesystem->mkdir([$this->directory . '/bin', $this->directory . '/src/Platform/Infrastructure/Legacy']);
    $filesystem->mkdir(array_map(fn(string $path): string => $this->directory . '/' . $path, InstallerRuntimeSnapshot::DIRECTORIES));
    $root = dirname(__DIR__, 2);
    copy($root . '/bin/installer-runtime.php', $this->directory . '/bin/installer-runtime.php');
    copy($root . '/src/Platform/Infrastructure/Legacy/InstallerRuntimeSnapshot.php', $this->directory . '/src/Platform/Infrastructure/Legacy/InstallerRuntimeSnapshot.php');
    file_put_contents($this->directory . '/composer.json', '{"require":{"php":">=8.4","ext-json":"*"}}');
    putenv('APP_SECRET=' . $this->secret);
});

afterEach(function (): void {
    putenv($this->oldSecret === false ? 'APP_SECRET' : 'APP_SECRET=' . $this->oldSecret);
    if ($this->hadEnvironment) {
        $_ENV['APP_SECRET'] = $this->oldEnvironment;
    } else {
        unset($_ENV['APP_SECRET']);
    }
    (new Filesystem())->remove($this->directory);
});

test('actual child confirms private evidence without writing or exporting it', function (): void {
    $before = files();
    $checks = (new InstallerRuntimeComparison($this->directory, $this->secret))->compare(PHP_BINARY);
    expect($checks)->toHaveCount(6)
        ->and(array_column($checks, 'ok'))->not->toContain(false)
        ->and($checks[5]['status'])->toBe('verified')
        ->and(files())->toBe($before);
    assertRedacted($checks);
});

test('symfony environment overlay cannot mask missing or different inherited secret', function (): void {
    foreach ([false, 'private-worker-secret-' . str_repeat('x', 40)] as $secret) {
        putenv($secret === false ? 'APP_SECRET' : 'APP_SECRET=' . $secret);
        $_ENV['APP_SECRET'] = $this->secret;
        $checks = (new InstallerRuntimeComparison($this->directory, $this->secret))->compare(PHP_BINARY);
        expect($checks[0]['name'])->toBe('Shared application secret')
            ->and($checks[0]['ok'])->toBeFalse();
        assertRedacted($checks);
    }
});

test('actual production manifest and extension producer formats are accepted', function (): void {
    copy(dirname(__DIR__, 2) . '/composer.json', $this->directory . '/composer.json');
    $checks = (new InstallerRuntimeComparison($this->directory, $this->secret))->compare(PHP_BINARY);
    expect($checks)->toHaveCount(6)
        ->and($checks[5]['name'])->toBe('Shared application secret')
        ->and($checks[5]['ok'])->toBeTrue();
    assertRedacted($checks);
});

test('missing web secret never launches even an invalid interpreter', function (): void {
    $checks = (new InstallerRuntimeComparison($this->directory, 'short'))->compare('/missing/private-interpreter');
    expect($checks[0]['name'])->toBe('Shared application secret')
        ->and($checks[0]['ok'])->toBeFalse();
    assertRedacted($checks);
});

test('malformed and oversized child output remain unconfirmed and private', function (): void {
    foreach (['<?php echo "private-child-output";', '<?php echo str_repeat("private-child-output", 4000);'] as $source) {
        file_put_contents($this->directory . '/bin/installer-runtime.php', $source);
        $checks = (new InstallerRuntimeComparison($this->directory, $this->secret))->compare(PHP_BINARY);
        expect($checks[0]['name'])->toBe('Runtime comparison')
            ->and($checks[0]['ok'])->toBeFalse();
        assertRedacted($checks);
    }
});

test('fixed entrypoint cannot be replaced by a symlink', function (): void {
    $entry = $this->directory . '/bin/installer-runtime.php';
    unlink($entry);
    foreach (['/bin/other.php', '/other.php'] as $relative) {
        $target = $this->directory . $relative;
        file_put_contents($target, '<?php echo "private-child-output";');
        symlink($target, $entry);
        try {
            $checks = (new InstallerRuntimeComparison($this->directory, $this->secret))->compare(PHP_BINARY);
            expect($checks[0]['ok'])->toBeFalse();
            assertRedacted($checks);
        } finally {
            unlink($entry);
        }
    }
});

test('child timeout is bounded and does not become a success', function (): void {
    file_put_contents($this->directory . '/bin/installer-runtime.php', '<?php sleep(20);');
    $start = microtime(true);
    $checks = (new InstallerRuntimeComparison($this->directory, $this->secret))->compare(PHP_BINARY);
    expect(microtime(true) - $start)->toBeLessThan(8.0)
        ->and($checks[0]['ok'])->toBeFalse();
    assertRedacted($checks);
});

test('supported version account and permission differences are advisory', function (): void {
    $web = InstallerRuntimeSnapshot::capture($this->directory);
    $worker = $web;
    $worker['php'] = '8.4.99';
    $worker['version_id'] = 80499;
    $worker['extensions']['json'] = '8.4.99';
    $worker['uid'] = 123456;
    $worker['directories']['log']['writable'] = !$web['directories']['log']['writable'];
    $nonce = bin2hex(random_bytes(32));
    $method = new \ReflectionMethod(InstallerRuntimeComparison::class, 'assess');
    $checks = $method->invoke(
        new InstallerRuntimeComparison($this->directory, $this->secret),
        $web,
        $worker,
        InstallerRuntimeSnapshot::proof($worker, $nonce, $this->secret),
        $nonce
    );
    expect(array_column($checks, 'status'))->toBe(['advisory', 'advisory', 'advisory', 'advisory', 'verified', 'verified'])
        ->and(array_column($checks, 'ok'))->not->toContain(false)
        ->and($checks[1]['value'])->toContain('json:');
    assertRedacted($checks);
});

// The oldest supported release is 8.4.1; 8.4.0 is refused on either side.
test('a php release below the floor is refused for the web service and the worker', function (): void {
    $supported = InstallerRuntimeSnapshot::capture($this->directory);
    $supported['php'] = '8.4.1';
    $supported['version_id'] = 80401;
    $tooOld = array_replace($supported, ['php' => '8.4.0', 'version_id' => 80400]);
    $nonce = bin2hex(random_bytes(32));
    $method = new \ReflectionMethod(InstallerRuntimeComparison::class, 'assess');
    $admitted = fn(array $web, array $worker): bool => $method->invoke(
        new InstallerRuntimeComparison($this->directory, $this->secret),
        $web,
        $worker,
        InstallerRuntimeSnapshot::proof($worker, $nonce, $this->secret),
        $nonce,
    )[0]['ok'];

    expect($admitted($supported, $supported))->toBeTrue()
        ->and($admitted($tooOld, $supported))->toBeFalse()
        ->and($admitted($supported, $tooOld))->toBeFalse();
});

test('identical missing directories cannot become verified access', function (): void {
    foreach (['log', 'cache/boost'] as $relative) {
        $path = $this->directory . '/' . $relative;
        rmdir($path);
        try {
            $checks = (new InstallerRuntimeComparison($this->directory, $this->secret))->compare(PHP_BINARY);
            expect($checks[3]['ok'])->toBeFalse()
                ->and($checks[3]['status'])->toBe('action_required')
                ->and($checks[4]['status'])->toBe('action_required')
                ->and($checks[5]['status'])->toBe('verified');
        } finally {
            mkdir($path);
        }
    }
});

test('an extension missing from both runtimes remains actionable', function (): void {
    file_put_contents($this->directory . '/composer.json', '{"require":{"ext-json":"*","ext-kadupul_missing_fixture":"*"}}');
    $checks = (new InstallerRuntimeComparison($this->directory, $this->secret))->compare(PHP_BINARY);
    expect($checks[1]['ok'])->toBeFalse()
        ->and($checks[1]['status'])->toBe('action_required')
        ->and($checks[1]['value'])->toContain('kadupul_missing_fixture: missing / missing');
});

test('tampered snapshot shape is rejected before any evidence is published', function (): void {
    $source = '<?php echo json_encode(["protocol"=>1,"snapshot"=>["php"=>"private-child-output"],"proof"=>str_repeat("a",64)]);';
    file_put_contents($this->directory . '/bin/installer-runtime.php', $source);
    $checks = (new InstallerRuntimeComparison($this->directory, $this->secret))->compare(PHP_BINARY);
    expect($checks[0]['ok'])->toBeFalse()
        ->and($checks[0]['status'])->toBe('not_assessed');
    assertRedacted($checks);
});

function files(): array
{
    $files = [];
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(test()->directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
        $files[$file->getPathname()] = hash_file('sha256', $file->getPathname());
    }
    ksort($files);
    return $files;
}

function assertRedacted(array $checks): void
{
    $json = json_encode($checks, JSON_THROW_ON_ERROR);
    foreach ([test()->secret, test()->directory, 'private-child-output', 'private-worker-secret', '"uid"', '"gid"', '"proof"', '"snapshot"'] as $private) {
        expect($json)->not->toContain($private);
    }
    expect($json)->not->toMatch('/[a-f0-9]{64}/');
}
