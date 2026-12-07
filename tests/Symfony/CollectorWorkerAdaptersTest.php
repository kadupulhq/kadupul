<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Collection\Infrastructure\Legacy\LegacyCollectorSynchronizer;
use Kadupul\Collection\Infrastructure\Network\PdoCollectorConnectionTester;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The Full Sync worker handoff and the Test Connection adapter, without a remote database. */
final class CollectorWorkerAdaptersTest extends TestCase
{
    private const array SETTINGS = ['dbhost' => 'db.example.net', 'dbuser' => 'cactiuser', 'dbdefault' => 'cacti', 'dbport' => 3306, 'dbretries' => 5,
        'dbssl' => false, 'dbsslkey' => '', 'dbsslcert' => '', 'dbsslca' => ''];

    public function testAPartialSynchronizationReportsEachCollector(): void
    {
        $calls = [];
        $runner = $this->runner(['status' => 'ok', 'synchronized' => [2], 'failed' => [3], 'skipped' => [1]], true, $calls);
        self::assertSame(['synchronized' => [2], 'failed' => [3], 'skipped' => [1]], (new LegacyCollectorSynchronizer($runner))->synchronize(7, [1, 2, 3]));
        self::assertSame([['legacy-collector-sync.php', LegacyCollectorSynchronizer::MARKER, ['actor' => 7, 'ids' => [1, 2, 3]], LegacyCollectorSynchronizer::TIMEOUT]], $calls);
    }

    /** @return iterable<string, array{array<string, mixed>, bool, string}> */
    public static function unknownOutcomes(): iterable
    {
        $unknown = 'The synchronization outcome is unknown.';
        yield 'not the primary' => [['status' => 'not_primary', 'synchronized' => [], 'failed' => [], 'skipped' => []], false, 'Data Collector synchronization must be initiated from the main Kadupul server.'];
        yield 'worker failed' => [['status' => 'failed', 'synchronized' => [2], 'failed' => [], 'skipped' => []], false, $unknown];
        yield 'nonzero exit' => [['status' => 'ok', 'synchronized' => [2], 'failed' => [], 'skipped' => []], false, $unknown];
        yield 'no result' => [[], true, $unknown];
        yield 'unselected id' => [['status' => 'ok', 'synchronized' => [9], 'failed' => [], 'skipped' => []], true, $unknown];
        yield 'string id' => [['status' => 'ok', 'synchronized' => ['2'], 'failed' => [], 'skipped' => []], true, $unknown];
        yield 'map instead of list' => [['status' => 'ok', 'synchronized' => [5 => 2], 'failed' => [], 'skipped' => []], true, $unknown];
    }

    /** @param array<string, mixed> $result */
    #[DataProvider('unknownOutcomes')]
    public function testAnUnknownOrRefusedOutcomeIsNeverReportedAsSuccess(array $result, bool $ok, string $message): void
    {
        $calls = [];
        $this->expectExceptionObject(new \RuntimeException($message));
        (new LegacyCollectorSynchronizer($this->runner($result, $ok, $calls)))->synchronize(7, [2]);
    }

    public function testTheConnectionTestCapsRetriesAndUsesTheSubmittedSettings(): void
    {
        $attempts = [];
        $tester = new PdoCollectorConnectionTester(static function (string $dsn, string $user, string $password, array $options) use (&$attempts): object {
            $attempts[] = [$dsn, $user, $password, $options[\PDO::ATTR_TIMEOUT]];
            throw new \PDOException('refused');
        });
        self::assertFalse($tester->connects(self::SETTINGS, 'secret'));
        self::assertCount(PdoCollectorConnectionTester::MAX_ATTEMPTS, $attempts);
        self::assertSame(['mysql:host=db.example.net;port=3306;dbname=cacti;charset=utf8', 'cactiuser', 'secret', 2], $attempts[0]);

        $succeeded = new PdoCollectorConnectionTester(static fn(): object => new \stdClass());
        self::assertTrue($succeeded->connects(self::SETTINGS, ''));
    }

    public function testTheConnectionTestBoundsReadsAndStopsRetryingAfterTheWindow(): void
    {
        $before = ini_get('mysqlnd.net_read_timeout');
        $seen = [];
        $now = 0.0;
        $slow = new PdoCollectorConnectionTester(static function () use (&$seen, &$now): object {
            $seen[] = ini_get('mysqlnd.net_read_timeout');
            // Each attempt uses up the retry window, as a hung server would.
            $now += PdoCollectorConnectionTester::RETRY_WINDOW;
            throw new \PDOException('timed out');
        }, static function () use (&$now): float {
            return $now;
        });
        self::assertFalse($slow->connects(self::SETTINGS, ''));
        self::assertSame([(string) PdoCollectorConnectionTester::TIMEOUT], $seen);
        self::assertSame($before, ini_get('mysqlnd.net_read_timeout'));
    }

    public function testTheConnectionTestNeverReachesALocalSocketOrAddsDsnOptions(): void
    {
        $attempts = 0;
        $tester = new PdoCollectorConnectionTester(static function () use (&$attempts): object {
            $attempts++;
            return new \stdClass();
        });
        self::assertFalse($tester->connects(['dbhost' => 'LocalHost'] + self::SETTINGS, ''));
        foreach (['dbhost' => 'db.example.net;unix_socket=/tmp/mysql.sock', 'dbdefault' => "cacti\0"] as $field => $value) {
            try {
                $tester->connects([$field => $value] + self::SETTINGS, '');
                self::fail($field . ' was accepted.');
            } catch (\InvalidArgumentException) {
            }
        }
        self::assertSame(0, $attempts);
    }

    /**
     * @param array<string, mixed> $result
     * @param list<list<mixed>> $calls
     */
    private function runner(array $result, bool $ok, array &$calls): LegacyWorkerRunner
    {
        return new class ($result, $ok, $calls) implements LegacyWorkerRunner {
            /**
             * @param array<string, mixed> $result
             * @param list<list<mixed>> $calls
             */
            public function __construct(private array $result, private bool $ok, private array &$calls) {}

            public function run(string $script, string $marker, array $command, ?float $timeout, ?\Closure $progress = null): array
            {
                $this->calls[] = [$script, $marker, $command, $timeout];
                return ['output' => '', 'errors' => '', 'ok' => $this->ok, 'result' => $this->result];
            }
        };
    }
}
