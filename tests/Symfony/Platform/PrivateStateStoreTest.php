<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform;

use Kadupul\Platform\Infrastructure\Legacy\PrivateStateStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The poller scripts' state directory must be one only this account can
 * write, and a state file is read only when this account owns it and nothing
 * else links to it. The operating system family, the directories and the
 * account id are injected, so both the POSIX and Windows rules run on any host.
 */
final class PrivateStateStoreTest extends TestCase
{
    private string $root = '';

    protected function setUp(): void
    {
        if (!function_exists('posix_geteuid')) {
            self::markTestSkipped('needs POSIX file ownership to build the fixtures');
        }

        $this->root = (string) realpath(sys_get_temp_dir()) . '/private-state-' . bin2hex(random_bytes(8));
        mkdir($this->root, 0700);
    }

    protected function tearDown(): void
    {
        if ($this->root !== '') {
            $this->remove($this->root);
        }
    }

    public function testPosixDirectoryIsCreatedForThisUserOnly(): void
    {
        $path = $this->posix()->directory('kadupul-net-snmp-devio');

        self::assertSame($this->root . '/kadupul-net-snmp-devio-' . posix_geteuid(), $path);
        self::assertSame(0700, fileperms($path) & 0777);
    }

    public function testWithoutPosixTheIdComesFromAProbeFile(): void
    {
        self::assertSame(posix_geteuid(), PrivateStateStore::probeOwner($this->root));
        self::assertSame([], $this->entries($this->root));

        $store = new PrivateStateStore('Linux', $this->root, null, static fn(string $directory): int|false => PrivateStateStore::probeOwner($directory));
        self::assertSame($this->root . '/kadupul-net-snmp-devio-' . posix_geteuid(), $store->directory('kadupul-net-snmp-devio'));
    }

    public function testNoDirectoryWhenTheIdCanNotBeEstablished(): void
    {
        $store = new PrivateStateStore('Linux', $this->root, null, static fn(string $directory): false => false);

        self::assertNull($store->directory('kadupul-net-snmp-devio'));
        self::assertSame([], $this->entries($this->root));
        self::assertFalse(PrivateStateStore::probeOwner($this->root . '/missing/deeper'));
    }

    public function testFromEnvironmentUsesTheRunningSystem(): void
    {
        $store = PrivateStateStore::fromEnvironment();

        self::assertSame($store->read($this->root . '/absent'), null);
    }

    public function testEveryRefusalNamesItsReason(): void
    {
        $store = new PrivateStateStore('Linux', $this->root . '/missing', null);
        self::assertNull($store->directory('state'));
        self::assertStringContainsString('no usable temporary directory', (string) $store->refusalReason());

        $store = new PrivateStateStore('Windows', $this->root, null);
        self::assertNull($store->directory('state'));
        self::assertStringContainsString('LOCALAPPDATA', (string) $store->refusalReason());

        $store = new PrivateStateStore('Linux', $this->root, null, static fn(string $directory): false => false);
        self::assertNull($store->directory('state'));
        self::assertStringContainsString('could not be determined', (string) $store->refusalReason());

        $open = $this->root . '/open';
        mkdir($open);
        chmod($open, 0777);
        $store = new PrivateStateStore('Linux', $open, null);
        self::assertNull($store->directory('state'));
        self::assertStringContainsString('can be changed by other accounts', (string) $store->refusalReason());

        $shared = $this->posix();
        $path   = $this->root . '/state-' . posix_geteuid();
        mkdir($path);
        chmod($path, 0777);
        self::assertNull($shared->directory('state'));
        self::assertStringContainsString('accessible to other accounts', (string) $shared->refusalReason());

        chmod($path, 0700);
        self::assertSame($path, $shared->directory('state'));
        self::assertNull($shared->refusalReason());
    }

    public function testRefusalIsReportedOncePerIntervalAndNeverWithoutOne(): void
    {
        $logged = array();
        $last   = 0;
        $report = static function (PrivateStateStore $store, int $now) use (&$logged, &$last): bool {
            return $store->reportRefusal('script', static function (string $message) use (&$logged): void {
                $logged[] = $message;
            }, static fn(): int => $last, static function (int $when) use (&$last): void {
                $last = $when;
            }, 3600, $now);
        };

        $working = $this->posix();
        $working->directory('state');
        self::assertFalse($report($working, 10000));

        $refused = new PrivateStateStore('Linux', $this->root . '/missing', null);
        $refused->directory('state');
        self::assertTrue($report($refused, 10000));
        self::assertFalse($report($refused, 10100));
        self::assertTrue($report($refused, 13700));
        self::assertCount(2, $logged);
        self::assertStringStartsWith('WARNING: script keeps no previous sample', $logged[0]);
    }

    public function testPosixDirectoryOthersCanAccessIsRefusedNotRepaired(): void
    {
        $path = $this->root . '/kadupul-net-snmp-devio-' . posix_geteuid();
        mkdir($path);
        chmod($path, 0777);

        self::assertNull($this->posix()->directory('kadupul-net-snmp-devio'));
        clearstatcache();
        self::assertSame(0777, fileperms($path) & 0777);
    }

    public function testPosixDirectoryOwnedByAnotherAccountIsRefused(): void
    {
        $other = posix_geteuid() + 1;
        mkdir($this->root . '/kadupul-net-snmp-devio-' . $other, 0700);

        $store = new PrivateStateStore('Linux', $this->root, null, static fn(string $directory): int => $other);

        self::assertNull($store->directory('kadupul-net-snmp-devio'));
    }

    /** @return iterable<string, array{int, bool}> */
    public static function temporaryDirectoryModes(): iterable
    {
        yield 'shared and sticky' => [01777, true];
        yield 'shared without sticky' => [0777, false];
        yield 'group writable' => [0770, false];
    }

    #[DataProvider('temporaryDirectoryModes')]
    public function testPosixTemporaryDirectoryOthersCanWriteNeedsTheStickyBit(int $mode, bool $accepted): void
    {
        chmod($this->root, $mode);

        self::assertSame($accepted, $this->posix()->directory('kadupul-net-snmp-devio') !== null);
    }

    public function testMissingBaseDirectoryIsRefused(): void
    {
        self::assertNull((new PrivateStateStore('Linux', $this->root . '/missing', null))->directory('kadupul-net-snmp-devio'));
    }

    /** @return iterable<string, array{bool}> */
    public static function linkOrFile(): iterable
    {
        yield 'link' => [true];
        yield 'file' => [false];
    }

    #[DataProvider('linkOrFile')]
    public function testLinkOrFileAtTheDirectoryNameIsRefused(bool $link): void
    {
        $path = $this->root . '/kadupul-net-snmp-devio-' . posix_geteuid();

        if ($link) {
            mkdir($this->root . '/elsewhere', 0700);
            symlink($this->root . '/elsewhere', $path);
        } else {
            file_put_contents($path, '');
        }

        self::assertNull($this->posix()->directory('kadupul-net-snmp-devio'));
    }

    public function testStateIsReplacedWholeAndReadBack(): void
    {
        $store     = $this->posix();
        $directory = (string) $store->directory('kadupul-net-snmp-devio');
        file_put_contents($directory . '/7_io', '{"old":1}');

        self::assertTrue($store->write($directory . '/7_io', '{"dr1":42}'));
        self::assertSame('{"dr1":42}', $store->read($directory . '/7_io'));
        self::assertSame(0600, fileperms($directory . '/7_io') & 0777);
        self::assertSame(['7_io'], $this->entries($directory));
    }

    public function testWriteFailsWithoutLeavingATemporaryFile(): void
    {
        $store     = $this->posix();
        $directory = (string) $store->directory('kadupul-net-snmp-devio');
        mkdir($directory . '/7_io');

        self::assertFalse($store->write($directory . '/7_io', '{"dr1":42}'));
        self::assertSame(['7_io'], $this->entries($directory));
        self::assertFalse($store->write($directory . '/missing/7_io', '{"dr1":42}'));
    }

    public function testMissingStateFileReadsAsNothing(): void
    {
        $store     = $this->posix();
        $directory = (string) $store->directory('kadupul-net-snmp-devio');

        self::assertNull($store->read($directory . '/7_io'));
    }

    /** @return iterable<string, array{string}> */
    public static function untrustedStateFiles(): iterable
    {
        yield 'hard link' => ['hard link'];
        yield 'symlink' => ['symlink'];
        yield 'another owner' => ['another owner'];
        yield 'unknown owner' => ['unknown owner'];
    }

    #[DataProvider('untrustedStateFiles')]
    public function testUntrustedStateFileIsNotRead(string $kind): void
    {
        $directory = (string) $this->posix()->directory('kadupul-net-snmp-devio');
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

        self::assertNull($store->read($directory . '/7_io'));
    }

    public function testWindowsStateLivesUnderLocalAppDataWhateverTheTemporaryDirectoryAllows(): void
    {
        /* PHP on Windows reports folders as writable by everyone with no sticky bit */
        chmod($this->root, 0777);
        $store    = $this->windows();
        $expected = $this->root . '/profile/kadupul/kadupul-net-snmp-devio-' . posix_geteuid();

        $path = $store->directory('kadupul-net-snmp-devio');

        self::assertSame($expected, $path);
        self::assertTrue($store->write($expected . '/7_io', '{"dr1":42}'));
        self::assertSame('{"dr1":42}', $store->read($expected . '/7_io'));
        self::assertSame(['profile'], $this->entries($this->root));
    }

    /** @return iterable<string, array{?string}> */
    public static function missingLocalAppData(): iterable
    {
        yield 'unset' => [null];
        yield 'empty' => [''];
        yield 'missing directory' => ['/nonexistent-profile'];
    }

    #[DataProvider('missingLocalAppData')]
    public function testWindowsNeverFallsBackToTheSharedTemporaryDirectory(?string $local): void
    {
        $store = new PrivateStateStore('Windows', $this->root, $local);

        self::assertNull($store->directory('kadupul-net-snmp-devio'));
        self::assertSame([], $this->entries($this->root));
    }

    public function testWindowsDirectoryOwnedByAnotherAccountIsRefused(): void
    {
        mkdir($this->root . '/profile', 0700);
        $calls = 0;
        /* the base probe answers this account; the probe inside the planted directory answers another */
        $store = new PrivateStateStore('Windows', $this->root, $this->root . '/profile', static function (string $directory) use (&$calls): int {
            return $calls++ === 0 ? posix_geteuid() : posix_geteuid() + 1;
        });

        self::assertNull($store->directory('kadupul-net-snmp-devio'));
    }

    public function testWindowsDirectoryIsRefusedWhenOwnershipCanNotBeConfirmed(): void
    {
        mkdir($this->root . '/profile', 0700);
        $store = new PrivateStateStore('Windows', $this->root, $this->root . '/profile', static fn(string $directory): false => false);

        self::assertNull($store->directory('kadupul-net-snmp-devio'));
    }

    /** @return iterable<string, array{string}> */
    public static function windowsLinks(): iterable
    {
        yield 'linked directory' => ['directory'];
        yield 'hard-linked file' => ['hard link'];
        yield 'symlinked file' => ['symlink'];
    }

    #[DataProvider('windowsLinks')]
    public function testWindowsLinksAreRefused(string $slot): void
    {
        $store   = $this->windows();
        $outside = $this->root . '/elsewhere';
        mkdir($outside, 0700);
        file_put_contents($outside . '/7_io', '{"dr1":1}');

        if ($slot === 'directory') {
            mkdir($this->root . '/profile/kadupul', 0700);
            symlink($outside, $this->root . '/profile/kadupul/kadupul-net-snmp-devio-' . posix_geteuid());

            self::assertNull($store->directory('kadupul-net-snmp-devio'));

            return;
        }

        $directory = (string) $store->directory('kadupul-net-snmp-devio');
        $slot === 'hard link' ? link($outside . '/7_io', $directory . '/7_io') : symlink($outside . '/7_io', $directory . '/7_io');

        self::assertNull($store->read($directory . '/7_io'));
    }

    private function posix(): PrivateStateStore
    {
        return new PrivateStateStore('Linux', $this->root, null);
    }

    private function windows(): PrivateStateStore
    {
        if (!is_dir($this->root . '/profile')) {
            mkdir($this->root . '/profile', 0700);
        }

        return new PrivateStateStore('Windows', $this->root . '/elsewhere-temp', $this->root . '/profile');
    }

    /** @return list<string> */
    private function entries(string $directory): array
    {
        $entries = scandir($directory);

        return $entries === false ? [] : array_values(array_diff($entries, ['.', '..']));
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }

        if (is_dir($path)) {
            chmod($path, 0700);
            foreach ($this->entries($path) as $entry) {
                $this->remove($path . '/' . $entry);
            }
            rmdir($path);
        }
    }
}
