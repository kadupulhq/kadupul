<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\Alerting\Infrastructure\DsstatsBaselineSource;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Logging\Middleware;
use Kadupul\Alerting\Application\Port\BaselinePruneFailed;
use Kadupul\Alerting\Application\Port\BaselineSource;
use Kadupul\Alerting\Application\Port\SeriesObservation;
use Kadupul\Alerting\Domain\Evaluation\Observation;
use Kadupul\Alerting\Domain\Rule\BaselineCalendar;
use Kadupul\Alerting\Domain\Rule\BaselineRule;
use Kadupul\Alerting\Domain\Rule\HourBucket;
use Kadupul\Alerting\Domain\Rule\SeriesKey;
use Kadupul\Alerting\Infrastructure\Dbal\DsstatsBaselineSource;
use Kadupul\Alerting\Infrastructure\Dbal\StoredAlertingRowUnreadable;
use Psr\Log\AbstractLogger;

// The baseline history's SQL on SQLite. The shipped InnoDB table and the
// MariaDB upsert are covered by tests/integration/AlertBaselineDatabaseTest.php.

const ZONE = 'America/New_York';

beforeEach(function (): void {
    // Records each statement's SQL, so a test can count the statements a batch costs.
    $this->log = new class extends AbstractLogger {
        /** @var list<string> */
        public array $statements = [];

        public function log($level, \Stringable|string $message, array $context = []): void
        {
            if (isset($context['sql']) && is_string($context['sql'])) {
                $this->statements[] = $context['sql'];
            }
        }
    };
    $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], (new Configuration())->setMiddlewares([new Middleware($this->log)]));
    $this->database->executeStatement('CREATE TABLE alert_baseline_sample (local_hour INT NOT NULL, local_data_id INT NOT NULL, rrd_name BLOB NOT NULL, sample_count INT NOT NULL, sample_sum REAL NOT NULL, sample_sum_squares REAL NOT NULL, last_observed_at INT NOT NULL, sample_mean REAL NULL, sample_m2 REAL NULL, PRIMARY KEY (local_hour, local_data_id, rrd_name))');
});

function source(): DsstatsBaselineSource
{
    return new DsstatsBaselineSource(test()->database, new \DateTimeZone(ZONE));
}

test('large rates retain their variance through storage', function (): void {
    $source = source();
    $series = new SeriesKey(7, 'traffic_in');
    $now = at('2026-11-09 09:30:00');
    foreach ([1, 2, 3, 4] as $week) {
        $at = weeksBefore($now, $week);
        $source->record([seen($series, 100000000 - 1, $at)]);
        $source->record([seen($series, 100000000 + 1, $at + 300)]);
        $source->record([seen($series, 100000000 + 1, $at + 300)]);
    }
    $rule = new BaselineRule(3, 2, 0.1);
    $band = $rule->band($source->history([seen($series, 100000001, $now)])[$series->id()]);
    expect($band)->not->toBeNull()
        ->and($band->mean)->toBe(100000000.0)
        ->and($band->deviation)->toEqualWithDelta(sqrt(8 / 7), 1e-12)
        ->and($rule->evaluate(100000001, $band))->toBe(\Kadupul\Alerting\Domain\Evaluation\Verdict::Ok)
        ->and($rule->evaluate(100000004, $band))->toBe(\Kadupul\Alerting\Domain\Evaluation\Verdict::Breach);
});

test('old history warms up only on a newer observation', function (): void {
    $source = source();
    $series = new SeriesKey(7, 'traffic_in');
    $now = at('2026-11-09 09:30:00');
    $at = weeksBefore($now, 1);
    $source->record([seen($series, 10, $at)]);
    $this->database->executeStatement('UPDATE alert_baseline_sample SET sample_mean = NULL, sample_m2 = NULL, sample_count = 12');
    expect($source->history([seen($series, 10, $now)]))->toBe([]);
    $source->record([seen($series, 10, $at)]);
    expect($this->database->fetchOne('SELECT sample_mean FROM alert_baseline_sample'))->toBeNull();
    $source->record([seen($series, 20, $at + 300)]);
    expect($source->history([seen($series, 10, $now)]))->toEqual([$series->id() => [new HourBucket(1, 20, 0)]]);
    $source->record([seen($series, 22, $at + 600)]);
    expect($source->history([seen($series, 10, $now)]))->toEqual([$series->id() => [new HourBucket(2, 21, 2)]]);
});

test('string binding preserves all rate digits', function (): void {
    $series = new SeriesKey(7, 'traffic_in');
    $rate = 100000000.12345679;
    source()->record([seen($series, $rate, at('2026-11-09 09:30:00'))]);
    expect((float) $this->database->fetchOne('SELECT sample_mean FROM alert_baseline_sample'))->toBe($rate);
});

function at(string $local): int
{
    return (new \DateTimeImmutable($local, new \DateTimeZone(ZONE)))->getTimestamp();
}

/** The same wall-clock time $weeks weeks earlier; 1 November 2026 ended daylight saving time. */
function weeksBefore(int $instant, int $weeks): int
{
    return (new \DateTimeImmutable('@' . $instant))->setTimezone(new \DateTimeZone(ZONE))->modify('-' . $weeks . ' weeks')->getTimestamp();
}

function seen(SeriesKey $series, float $rate, int $at): SeriesObservation
{
    return new SeriesObservation($series, new Observation($rate, $at, 300));
}

/** @return list<array<string, mixed>> */
function rows(): array
{
    return test()->database->fetchAllAssociative('SELECT local_hour, local_data_id, rrd_name, sample_count, sample_sum, sample_sum_squares, last_observed_at FROM alert_baseline_sample ORDER BY local_hour, local_data_id');
}

test('each sample is added to its wall hour once', function (): void {
    $series = new SeriesKey(7, 'traffic_in');
    $nine = at('2026-11-09 09:00:00');
    $source = source();

    $source->record([seen($series, 10.0, $nine + 300)]);
    $source->record([seen($series, 20.0, $nine + 600)]);
    // The same sample read again, and an older one written late, are not counted.
    $source->record([seen($series, 20.0, $nine + 600)]);
    $source->record([seen($series, 99.0, $nine + 400)]);
    // The next hour is its own bucket.
    $source->record([seen($series, 50.0, $nine + 3600)]);

    $hour = (new BaselineCalendar(new \DateTimeZone(ZONE)))->wallHour($nine);
    expect(rows())->toEqual([
        ['local_hour' => $hour, 'local_data_id' => 7, 'rrd_name' => 'traffic_in', 'sample_count' => 2, 'sample_sum' => 30.0, 'sample_sum_squares' => 500.0, 'last_observed_at' => $nine + 600],
        ['local_hour' => $hour + 1, 'local_data_id' => 7, 'rrd_name' => 'traffic_in', 'sample_count' => 1, 'sample_sum' => 50.0, 'sample_sum_squares' => 2500.0, 'last_observed_at' => $nine + 3600],
    ]);
});

test('history is the same hour of earlier weeks newest first', function (): void {
    $series = new SeriesKey(7, 'traffic_in');
    $now = at('2026-11-09 09:20:00');
    $source = source();
    // Weeks 1 to 3 back at 09:xx, plus noise the band must not read.
    foreach ([1 => 30.0, 2 => 20.0, 3 => 10.0] as $weeks => $rate) {
        $source->record([seen($series, $rate, weeksBefore($now, $weeks))]);
        $source->record([seen($series, $rate + 2.0, weeksBefore($now, $weeks) + 60)]);
    }
    $source->record([seen($series, 500.0, $now - 3600)]); // an hour earlier
    $source->record([seen($series, 600.0, $now - 60)]);   // this week's own hour
    $source->record([seen(new SeriesKey(7, 'Traffic_In'), 700.0, weeksBefore($now, 1))]); // another series, by one byte
    $source->record([seen(new SeriesKey(8, 'traffic_in'), 800.0, weeksBefore($now, 1))]);
    $source->record([seen($series, 900.0, weeksBefore($now, 9))]); // older than the history kept

    $history = $source->history([seen($series, 1.0, $now), seen(new SeriesKey(9, 'traffic_in'), 1.0, $now)]);

    // 30 and 32, 20 and 22, 10 and 12: newest week first; a series with no history is absent.
    expect($history)->toEqual(['7:traffic_in' => [new HourBucket(2, 31.0, 2.0), new HourBucket(2, 21.0, 2.0), new HourBucket(2, 11.0, 2.0)]]);
});

test('a daylight saving change keeps the hour of the week', function (): void {
    $series = new SeriesKey(7, 'traffic_in');
    $source = source();
    // Monday 09:30 EST, the week before clocks went forward on 8 March 2026.
    $source->record([seen($series, 42.0, at('2026-03-02 09:30:00'))]);
    // 08:30 EST that day is the UTC hour (13:00) of 09:10 EDT a week later: a UTC calendar would read it instead.
    $source->record([seen($series, 7.0, at('2026-03-02 08:30:00'))]);

    // Monday 09:10 EDT is 167 real hours later, yet the same hour of the week.
    expect($source->history([seen($series, 1.0, at('2026-03-09 09:10:00'))]))->toEqual(['7:traffic_in' => [new HourBucket(1, 42.0, 0.0)]])
        ->and($source->history([seen($series, 1.0, at('2026-03-09 08:10:00'))]))->toEqual(['7:traffic_in' => [new HourBucket(1, 7.0, 0.0)]]);
});

test('an unreadable bucket leaves its series without history', function (): void {
    $bad = new SeriesKey(7, 'traffic_in');
    $good = new SeriesKey(8, 'traffic_in');
    $now = at('2026-11-09 09:20:00');
    $source = source();
    foreach ([1, 2] as $weeks) {
        $source->record([seen($bad, 10.0, weeksBefore($now, $weeks)), seen($good, 10.0, weeksBefore($now, $weeks))]);
    }
    $this->database->executeStatement('UPDATE alert_baseline_sample SET sample_count = 0 WHERE local_data_id = 7 AND last_observed_at = ?', [weeksBefore($now, 2)]);

    $good10 = ['8:traffic_in' => [new HourBucket(1, 10.0, 0.0), new HourBucket(1, 10.0, 0.0)]];
    expect($source->history([seen($bad, 1.0, $now), seen($good, 1.0, $now)]))->toEqual($good10);

    $this->database->executeStatement("UPDATE alert_baseline_sample SET sample_count = 1, sample_mean = 'lots' WHERE local_data_id = 7");
    expect($source->history([seen($bad, 1.0, $now), seen($good, 1.0, $now)]))->toEqual($good10);

    $this->database->executeStatement("UPDATE alert_baseline_sample SET sample_mean = 10, sample_m2 = 'lots' WHERE local_data_id = 7");
    expect($source->history([seen($bad, 1.0, $now), seen($good, 1.0, $now)]))->toEqual($good10);
});

test('a row naming no series is skipped without hiding the series beside', function (): void {
    $series = new SeriesKey(7, 'traffic_in');
    $now = at('2026-11-09 09:20:00');
    $hour = (new BaselineCalendar(new \DateTimeZone(ZONE)))->wallHour(weeksBefore($now, 1));
    source()->record([seen($series, 10.0, weeksBefore($now, 1))]);
    // Rows of the same data source and hour that no SeriesKey can name: not a data source name, and not text.
    insertBucket($hour, 7, 'traffic-in');
    insertBucket($hour, 7, '');
    // With moments they pass the history query's filter, so the adapter itself has to skip them.
    $this->database->executeStatement('UPDATE alert_baseline_sample SET sample_mean = 1.0, sample_m2 = 0.0 WHERE sample_mean IS NULL');
    $this->database->executeStatement('INSERT INTO alert_baseline_sample VALUES (?, 7, 5, 1, 1.0, 1.0, 1, 1.0, 0.0)', [$hour]);
    expect(rows())->toHaveCount(4);

    expect(source()->history([seen($series, 1.0, $now)]))->toEqual(['7:traffic_in' => [new HourBucket(1, 10.0, 0.0)]]);
});

test('recording nothing writes nothing', function (): void {
    $this->log->statements = [];

    source()->record([]);

    expect($this->log->statements)->toBe([])
        ->and(rows())->toBe([]);
});

function insertBucket(int $hour, int $localDataId, string $rrdName = 'traffic_in'): void
{
    test()->database->insert('alert_baseline_sample', ['local_hour' => $hour, 'local_data_id' => $localDataId, 'rrd_name' => $rrdName, 'sample_count' => 1, 'sample_sum' => 1.0, 'sample_sum_squares' => 1.0, 'last_observed_at' => 1]);
}

test('recording removes nothing', function (): void {
    $now = at('2026-11-09 09:20:00');
    $calendar = new BaselineCalendar(new \DateTimeZone(ZONE));
    insertBucket($calendar->oldestKept($calendar->wallHour($now)) - DsstatsBaselineSource::GRACE_HOURS - 5, 7);

    source()->record([seen(new SeriesKey(7, 'traffic_in'), 5.0, $now)]);

    expect(rows())->toHaveCount(2, 'Pruning belongs to the run, not to record().');
});

test('prune removes only buckets no band can read oldest first within the bound', function (): void {
    $now = at('2026-11-09 09:20:00');
    $calendar = new BaselineCalendar(new \DateTimeZone(ZONE));
    expect($calendar->priorWeeks($calendar->wallHour($now))[BaselineRule::HISTORY_WEEKS - 1])->toBe($calendar->oldestKept($calendar->wallHour($now)));
    // A rate observed in the previous hour may still be fresh; its band reads the hour before the oldest one at $now.
    $oldest = $calendar->oldestKept($calendar->wallHour($now)) - DsstatsBaselineSource::GRACE_HOURS;
    // 3 old wall hours x 2,000 data sources (one with a second RRD name), plus the oldest hour kept.
    for ($id = 1; $id <= 2000; ++$id) {
        foreach ([$oldest - 3, $oldest - 2, $oldest - 1, $oldest] as $hour) {
            insertBucket($hour, $id);
        }
    }
    insertBucket($oldest - 3, 1, 'traffic_out');
    $source = source();
    $this->log->statements = [];

    expect($source->prune($now))->toBe(5001, 'At most 5,000 (hour, data source) pairs; both names of data source 1 go.')
        ->and(count(array_filter($this->log->statements, static fn(string $sql): bool => str_starts_with($sql, 'SELECT'))))->toBe(10, 'Chunks of 500 pairs.')
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM alert_baseline_sample WHERE local_hour = ?', [$oldest - 3]))->toBe(0, 'Oldest hour first.')
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM alert_baseline_sample WHERE local_hour = ?', [$oldest - 2]))->toBe(0)
        ->and((int) $this->database->fetchOne('SELECT COUNT(*) FROM alert_baseline_sample WHERE local_hour = ?', [$oldest - 1]))->toBe(1000, 'The bound stops part way through an hour.');

    expect($source->prune($now))->toBe(1000, 'The next run finishes it.')
        ->and($source->prune($now))->toBe(0, 'Nothing left to remove.')
        ->and(array_values(array_unique(array_map('intval', array_column(rows(), 'local_hour')))))->toBe([$oldest], 'The oldest hour kept stays.')
        ->and(BaselineSource::PRUNE_LIMIT)->toBe(5000);
});

test('prune keeps the history of a rate still fresh from the previous hour', function (): void {
    $series = new SeriesKey(7, 'traffic_in');
    $now = at('2026-11-09 09:05:00');
    $source = source();
    // Observed at 08:55 with a 300 s step, still fresh at 09:05: its band's oldest week is one hour older than 09:xx's.
    $observed = $now - 600;
    $source->record([seen($series, 40.0, weeksBefore($observed, BaselineRule::HISTORY_WEEKS))]);

    expect($source->prune($now))->toBe(0)
        ->and($source->history([seen($series, 1.0, $observed)]))->toEqual(['7:traffic_in' => [new HourBucket(1, 40.0, 0.0)]]);
});

test('the grace ends at exactly 24 hours of observation age', function (): void {
    $series = new SeriesKey(7, 'traffic_in');
    $now = at('2026-11-09 09:20:00');
    $source = source();
    // A rate observed exactly 24 hours before the prune, and one observed in the hour before that.
    $day = $now - 86400;
    $older = $day - 3600;
    $source->record([seen($series, 24.0, weeksBefore($day, BaselineRule::HISTORY_WEEKS))]);
    $source->record([seen($series, 25.0, weeksBefore($older, BaselineRule::HISTORY_WEEKS))]);

    expect($source->prune($now))->toBe(1, 'Only the bucket read by the older observation goes.')
        ->and($source->history([seen($series, 1.0, $day)]))->toEqual(['7:traffic_in' => [new HourBucket(1, 24.0, 0.0)]], 'The oldest week of a 24-hour-old rate is kept.')
        ->and($source->history([seen($series, 1.0, $older)]))->toBe([]);
});

test('a prune that cannot read a row fails as the alerting port exception', function (): void {
    $now = at('2026-11-09 09:20:00');
    $calendar = new BaselineCalendar(new \DateTimeZone(ZONE));
    $old = $calendar->oldestKept($calendar->wallHour($now)) - DsstatsBaselineSource::GRACE_HOURS - 1;
    $this->database->insert('alert_baseline_sample', ['local_hour' => $old, 'local_data_id' => 'seven', 'rrd_name' => 'traffic_in', 'sample_count' => 1, 'sample_sum' => 1.0, 'sample_sum_squares' => 1.0, 'last_observed_at' => 1]);

    expect(fn() => source()->prune($now))->toThrow(function (BaselinePruneFailed $failure): void {
        expect($failure->getPrevious())->toBeInstanceOf(StoredAlertingRowUnreadable::class);
    }, message: 'An unreadable row must fail the prune.');
    expect(rows())->toHaveCount(1, 'The row stays for the next run.');
});

test('a prune database failure fails as the alerting port exception', function (): void {
    $this->database->executeStatement('DROP TABLE alert_baseline_sample');

    expect(fn() => source()->prune(at('2026-11-09 09:20:00')))->toThrow(function (BaselinePruneFailed $failure): void {
        expect($failure->getPrevious())->toBeInstanceOf(\Doctrine\DBAL\Exception::class);
    }, message: 'A failed statement must fail the prune.');
});

test('a batch is read and written in bounded statements', function (): void {
    $now = at('2026-11-09 09:20:00');
    $series = [];
    for ($id = 1; $id <= 1201; ++$id) {
        $series[] = new SeriesKey($id, 'traffic_in');
    }
    $source = source();
    $source->record(array_map(fn(SeriesKey $key): SeriesObservation => seen($key, (float) $key->localDataId, weeksBefore($now, 1)), $series));
    $writes = $this->log->statements;
    $this->log->statements = [];

    $history = $source->history(array_map(fn(SeriesKey $key): SeriesObservation => seen($key, 1.0, $now), $series));

    expect($history)->toHaveCount(1201)
        ->and($history['1201:traffic_in'])->toEqual([new HourBucket(1, 1201.0, 0.0)])
        ->and(array_filter($writes, static fn(string $sql): bool => str_starts_with($sql, 'INSERT')))->toHaveCount(3, '500 series per insert.')
        ->and($this->log->statements)->toHaveCount(3, 'One read per 500 series of one hour, never one per series.');
});
