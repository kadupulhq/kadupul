<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

require_once __DIR__ . '/ApplicationWorker.php';

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * A web server that serves bin/ by mistake must not start a worker. The copy has
 * bin/ alone, so a worker that went on to load the application would fail instead.
 */
abstract class WorkerWebRefusalFixture extends TestCase
{
    /** The workers of the account pages say that access is denied; the others do not exist for a browser. */
    protected const array FORBIDDEN = ['bin/legacy-account-profile.php', 'bin/legacy-user-admin.php', 'bin/legacy-user-group-admin.php'];

    protected static string $application = '';

    public static function setUpBeforeClass(): void
    {
        self::$application = (string) realpath(sys_get_temp_dir()) . '/kadupul-worker-web-' . bin2hex(random_bytes(8));
        (new Filesystem())->mirror(dirname(__DIR__, 2) . '/bin', self::$application . '/bin');
    }

    public static function tearDownAfterClass(): void
    {
        (new Filesystem())->remove(self::$application);
    }

    /** @return iterable<string, array{string}> */
    public static function workers(): iterable
    {
        foreach (glob(dirname(__DIR__, 2) . '/bin/*.php') ?: [] as $file) {
            $worker = 'bin/' . basename($file);
            yield $worker => [$worker];
        }
    }
}

pest()->extend(WorkerWebRefusalFixture::class);

dataset('workers', WorkerWebRefusalFixture::workers(...));

test('a worker refuses a web request without a word', function (string $worker): void {
    [$head, $body] = explode("\r\n\r\n", (new ApplicationWorker(self::$application, $worker))->request(), 2);

    self::assertStringStartsWith(in_array($worker, self::FORBIDDEN, true) ? 'HTTP/1.0 403 ' : 'HTTP/1.0 404 ', $head);
    expect($body)->toBe('');
})->with('workers');
