<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform\PrivateStateStore;

use Kadupul\Platform\Infrastructure\Legacy\PrivateStateStore;

// The poller scripts' state directory must be one only this account can
// write, and a state file is read only when this account owns it and nothing
// else links to it. The operating system family, the directories and the
// account id are injected, so both the POSIX and Windows rules run on any host.

beforeEach(function (): void {
    $this->root = '';
    if (!function_exists('posix_geteuid')) {
        $this->markTestSkipped('needs POSIX file ownership to build the fixtures');
    }

    $this->root = (string) realpath(sys_get_temp_dir()) . '/private-state-' . bin2hex(random_bytes(8));
    mkdir($this->root, 0700);
});

afterEach(function (): void {
    if ($this->root !== '') {
        remove($this->root);
    }
});

test('posix directory is created for this user only', function (): void {
    $path = posix()->directory('kadupul-net-snmp-devio');

    expect($path)->toBe($this->root . '/kadupul-net-snmp-devio-' . posix_geteuid())
        ->and(fileperms($path) & 0777)->toBe(0700);
});

test('without posix the id comes from a probe file', function (): void {
    expect(PrivateStateStore::probeOwner($this->root))->toBe(posix_geteuid())
        ->and(entries($this->root))->toBe([]);

    $store = new PrivateStateStore('Linux', $this->root, null, static fn(string $directory): int|false => PrivateStateStore::probeOwner($directory));
    expect($store->directory('kadupul-net-snmp-devio'))->toBe($this->root . '/kadupul-net-snmp-devio-' . posix_geteuid());
});

test('no directory when the id can not be established', function (): void {
    $store = new PrivateStateStore('Linux', $this->root, null, static fn(string $directory): false => false);

    expect($store->directory('kadupul-net-snmp-devio'))->toBeNull()
        ->and(entries($this->root))->toBe([])
        ->and(PrivateStateStore::probeOwner($this->root . '/missing/deeper'))->toBeFalse();
});

test('from environment uses the running system', function (): void {
    $store = PrivateStateStore::fromEnvironment();

    expect(null)->toBe($store->read($this->root . '/absent'));
});

test('every refusal names its reason', function (): void {
    $store = new PrivateStateStore('Linux', $this->root . '/missing', null);
    expect($store->directory('state'))->toBeNull()
        ->and((string) $store->refusalReason())->toContain('no usable temporary directory');

    $store = new PrivateStateStore('Windows', $this->root, null);
    expect($store->directory('state'))->toBeNull()
        ->and((string) $store->refusalReason())->toContain('LOCALAPPDATA');

    $store = new PrivateStateStore('Linux', $this->root, null, static fn(string $directory): false => false);
    expect($store->directory('state'))->toBeNull()
        ->and((string) $store->refusalReason())->toContain('could not be determined');

    $open = $this->root . '/open';
    mkdir($open);
    chmod($open, 0777);
    $store = new PrivateStateStore('Linux', $open, null);
    expect($store->directory('state'))->toBeNull()
        ->and((string) $store->refusalReason())->toContain('can be changed by other accounts');

    $shared = posix();
    $path   = $this->root . '/state-' . posix_geteuid();
    mkdir($path);
    chmod($path, 0777);
    expect($shared->directory('state'))->toBeNull()
        ->and((string) $shared->refusalReason())->toContain('accessible to other accounts');

    chmod($path, 0700);
    expect($shared->directory('state'))->toBe($path)
        ->and($shared->refusalReason())->toBeNull();
});

test('refusal is reported once per interval and never without one', function (): void {
    $logged = array();
    $last   = 0;
    $report = static function (PrivateStateStore $store, int $now) use (&$logged, &$last): bool {
        return $store->reportRefusal('script', static function (string $message) use (&$logged): void {
            $logged[] = $message;
        }, static fn(): int => $last, static function (int $when) use (&$last): void {
            $last = $when;
        }, 3600, $now);
    };

    $working = posix();
    $working->directory('state');
    expect($report($working, 10000))->toBeFalse();

    $refused = new PrivateStateStore('Linux', $this->root . '/missing', null);
    $refused->directory('state');
    expect($report($refused, 10000))->toBeTrue()
        ->and($report($refused, 10100))->toBeFalse()
        ->and($report($refused, 13700))->toBeTrue()
        ->and($logged)->toHaveCount(2)
        ->and($logged[0])->toStartWith('WARNING: script keeps no previous sample');
});

test('posix directory others can access is refused not repaired', function (): void {
    $path = $this->root . '/kadupul-net-snmp-devio-' . posix_geteuid();
    mkdir($path);
    chmod($path, 0777);

    expect(posix()->directory('kadupul-net-snmp-devio'))->toBeNull();
    clearstatcache();
    expect(fileperms($path) & 0777)->toBe(0777);
});

test('posix directory owned by another account is refused', function (): void {
    $other = posix_geteuid() + 1;
    mkdir($this->root . '/kadupul-net-snmp-devio-' . $other, 0700);

    $store = new PrivateStateStore('Linux', $this->root, null, static fn(string $directory): int => $other);

    expect($store->directory('kadupul-net-snmp-devio'))->toBeNull();
});

dataset('temporary directory modes', function (): iterable {
    yield 'shared and sticky' => [01777, true];
    yield 'shared without sticky' => [0777, false];
    yield 'group writable' => [0770, false];
});

test('posix temporary directory others can write needs the sticky bit', function (int $mode, bool $accepted): void {
    chmod($this->root, $mode);

    expect(posix()->directory('kadupul-net-snmp-devio') !== null)->toBe($accepted);
})->with('temporary directory modes');

test('missing base directory is refused', function (): void {
    expect((new PrivateStateStore('Linux', $this->root . '/missing', null))->directory('kadupul-net-snmp-devio'))->toBeNull();
});

dataset('link or file', function (): iterable {
    yield 'link' => [true];
    yield 'file' => [false];
});

test('link or file at the directory name is refused', function (bool $link): void {
    $path = $this->root . '/kadupul-net-snmp-devio-' . posix_geteuid();

    if ($link) {
        mkdir($this->root . '/elsewhere', 0700);
        symlink($this->root . '/elsewhere', $path);
    } else {
        file_put_contents($path, '');
    }

    expect(posix()->directory('kadupul-net-snmp-devio'))->toBeNull();
})->with('link or file');

test('state is replaced whole and read back', function (): void {
    $store     = posix();
    $directory = (string) $store->directory('kadupul-net-snmp-devio');
    file_put_contents($directory . '/7_io', '{"old":1}');

    expect($store->write($directory . '/7_io', '{"dr1":42}'))->toBeTrue()
        ->and($store->read($directory . '/7_io'))->toBe('{"dr1":42}')
        ->and(fileperms($directory . '/7_io') & 0777)->toBe(0600)
        ->and(entries($directory))->toBe(['7_io']);
});

test('write fails without leaving a temporary file', function (): void {
    $store     = posix();
    $directory = (string) $store->directory('kadupul-net-snmp-devio');
    mkdir($directory . '/7_io');

    expect($store->write($directory . '/7_io', '{"dr1":42}'))->toBeFalse()
        ->and(entries($directory))->toBe(['7_io'])
        ->and($store->write($directory . '/missing/7_io', '{"dr1":42}'))->toBeFalse();
});

test('missing state file reads as nothing', function (): void {
    $store     = posix();
    $directory = (string) $store->directory('kadupul-net-snmp-devio');

    expect($store->read($directory . '/7_io'))->toBeNull();
});

dataset('untrusted state files', function (): iterable {
    yield 'hard link' => ['hard link'];
    yield 'symlink' => ['symlink'];
    yield 'another owner' => ['another owner'];
    yield 'unknown owner' => ['unknown owner'];
});

test('untrusted state file is not read', function (string $kind): void {
    $directory = (string) posix()->directory('kadupul-net-snmp-devio');
    $target    = $this->root . '/target';
    file_put_contents($target, '{"dr1":1}');
    $owner = posix_geteuid();

    if ($kind === 'hard link') {
        link($target, $directory . '/7_io');
    } elseif ($kind === 'symlink') {
        symlink($target, $directory . '/7_io');
    } else {
        file_put_contents($directory . '/7_io', '{"dr1":1}');
        $owner = $kind === 'another owner' ? $owner + 1 : false;
    }

    $store = new PrivateStateStore('Linux', $this->root, null, static fn(string $directory): int|false => $owner);

    expect($store->read($directory . '/7_io'))->toBeNull();
})->with('untrusted state files');

test('windows state lives under local app data whatever the temporary directory allows', function (): void {
    /* PHP on Windows reports folders as writable by everyone with no sticky bit */
    chmod($this->root, 0777);
    $store    = windows();
    $expected = $this->root . '/profile/kadupul/kadupul-net-snmp-devio-' . posix_geteuid();

    $path = $store->directory('kadupul-net-snmp-devio');

    expect($path)->toBe($expected)
        ->and($store->write($expected . '/7_io', '{"dr1":42}'))->toBeTrue()
        ->and($store->read($expected . '/7_io'))->toBe('{"dr1":42}')
        ->and(entries($this->root))->toBe(['profile']);
});

dataset('missing local app data', function (): iterable {
    yield 'unset' => [null];
    yield 'empty' => [''];
    yield 'missing directory' => ['/nonexistent-profile'];
});

test('windows never falls back to the shared temporary directory', function (?string $local): void {
    $store = new PrivateStateStore('Windows', $this->root, $local);

    expect($store->directory('kadupul-net-snmp-devio'))->toBeNull()
        ->and(entries($this->root))->toBe([]);
})->with('missing local app data');

test('windows directory owned by another account is refused', function (): void {
    mkdir($this->root . '/profile', 0700);
    $calls = 0;
    /* the base probe answers this account; the probe inside the planted directory answers another */
    $store = new PrivateStateStore('Windows', $this->root, $this->root . '/profile', static function (string $directory) use (&$calls): int {
        return $calls++ === 0 ? posix_geteuid() : posix_geteuid() + 1;
    });

    expect($store->directory('kadupul-net-snmp-devio'))->toBeNull();
});

test('windows directory is refused when ownership can not be confirmed', function (): void {
    mkdir($this->root . '/profile', 0700);
    $store = new PrivateStateStore('Windows', $this->root, $this->root . '/profile', static fn(string $directory): false => false);

    expect($store->directory('kadupul-net-snmp-devio'))->toBeNull();
});

dataset('windows links', function (): iterable {
    yield 'linked directory' => ['directory'];
    yield 'hard-linked file' => ['hard link'];
    yield 'symlinked file' => ['symlink'];
});

test('windows links are refused', function (string $slot): void {
    $store   = windows();
    $outside = $this->root . '/elsewhere';
    mkdir($outside, 0700);
    file_put_contents($outside . '/7_io', '{"dr1":1}');

    if ($slot === 'directory') {
        mkdir($this->root . '/profile/kadupul', 0700);
        symlink($outside, $this->root . '/profile/kadupul/kadupul-net-snmp-devio-' . posix_geteuid());

        expect($store->directory('kadupul-net-snmp-devio'))->toBeNull();

        return;
    }

    $directory = (string) $store->directory('kadupul-net-snmp-devio');
    $slot === 'hard link' ? link($outside . '/7_io', $directory . '/7_io') : symlink($outside . '/7_io', $directory . '/7_io');

    expect($store->read($directory . '/7_io'))->toBeNull();
})->with('windows links');

function posix(): PrivateStateStore
{
    return new PrivateStateStore('Linux', test()->root, null);
}

function windows(): PrivateStateStore
{
    if (!is_dir(test()->root . '/profile')) {
        mkdir(test()->root . '/profile', 0700);
    }

    return new PrivateStateStore('Windows', test()->root . '/elsewhere-temp', test()->root . '/profile');
}

/** @return list<string> */
function entries(string $directory): array
{
    $entries = scandir($directory);

    return $entries === false ? [] : array_values(array_diff($entries, ['.', '..']));
}

function remove(string $path): void
{
    if (is_link($path) || is_file($path)) {
        unlink($path);

        return;
    }

    if (is_dir($path)) {
        chmod($path, 0700);
        foreach (entries($path) as $entry) {
            remove($path . '/' . $entry);
        }
        rmdir($path);
    }
}
