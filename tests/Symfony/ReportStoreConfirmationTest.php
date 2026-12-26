<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ReportStoreConfirmation;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Kadupul\Reporting\Domain\ReportOperation;
use Kadupul\Reporting\Infrastructure\Persistence\DbalReportStore;
use Kadupul\Tests\ReportSchema;

// An insert whose new id the driver does not confirm rolls the whole write
// back. A driver middleware withholds the id after the row was written.

beforeEach(function (): void {
    $this->driver = (object) ['confirms' => true];
    $driver = $this->driver;
    $middleware = new class ($driver) implements Middleware {
        public function __construct(private \stdClass $state) {}

        public function wrap(Driver $driver): Driver
        {
            return new class ($driver, $this->state) extends AbstractDriverMiddleware {
                public function __construct(Driver $driver, private \stdClass $state)
                {
                    parent::__construct($driver);
                }

                public function connect(#[\SensitiveParameter] array $params): DriverConnection
                {
                    return new class (parent::connect($params), $this->state) extends AbstractConnectionMiddleware {
                        public function __construct(DriverConnection $connection, private \stdClass $state)
                        {
                            parent::__construct($connection);
                        }

                        public function lastInsertId(): int|string
                        {
                            return $this->state->confirms ? parent::lastInsertId() : 0;
                        }
                    };
                }
            };
        }
    };
    $this->database = ReportSchema::connection((new Configuration())->setMiddlewares([$middleware]));
    $this->store = new DbalReportStore($this->database);
});

test('an unconfirmed report is not kept', function (): void {
    $this->driver->confirms = false;
    expectUnconfirmed('Report creation was not confirmed.', fn(): int => $this->store->save(null, 7, ['name' => 'Daily', 'from_name' => '', 'from_email' => '', 'email' => '', 'bcc' => '']));
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM reports'))->toBe(0);
});

test('an unconfirmed item is not kept', function (): void {
    $report = ReportSchema::report($this->database, 7, 'Daily');
    $this->driver->confirms = false;
    expectUnconfirmed('Report item creation was not confirmed.', fn(): int => $this->store->saveItem($report, null, ['item_text' => 'one']));
    expect((int) $this->database->fetchOne('SELECT COUNT(*) FROM reports_items'))->toBe(0);
});

test('an unconfirmed copy undoes the whole batch', function (): void {
    $daily = ReportSchema::report($this->database, 7, 'Daily');
    $weekly = ReportSchema::report($this->database, 7, 'Weekly');
    ReportSchema::item($this->database, $daily, 1, ['item_text' => 'one']);
    $this->driver->confirms = false;
    expectUnconfirmed('Report duplication was not confirmed.', fn() => $this->store->apply(ReportOperation::Duplicate, [$weekly, $daily], 3, '<name> (copy)'));
    expect($this->database->fetchFirstColumn('SELECT name FROM reports ORDER BY id'))->toBe(['Daily', 'Weekly'])
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM reports_items'))->toBe(1);
});

function expectUnconfirmed(string $message, \Closure $write): void
{
    expect(fn() => $write())->toThrow(function (\RuntimeException $error) use (&$message): void {
        expect($error->getMessage())->toBe($message);
    }, message: 'An unconfirmed write was reported as done.');
}
