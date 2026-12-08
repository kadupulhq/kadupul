<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\Navigation\Domain\ExternalLink;
use Kadupul\Navigation\Infrastructure\Legacy\LegacyExternalLinkPages;
use Kadupul\Platform\Contract\BrowserWorkerMode;
use Kadupul\Platform\Contract\BrowserWorkerRunner;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Contract\OperatorLog;
use Kadupul\Platform\Domain\Log\LogFilters;
use Kadupul\Platform\Infrastructure\Legacy\InstallationConfiguration;
use Kadupul\Platform\Infrastructure\Legacy\LegacyLogFiles;
use Kadupul\Platform\Infrastructure\Legacy\LegacyPageErrorReports;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What crosses from the log and link workers is checked before a page uses it. */
final class LogLinkWorkerAdaptersTest extends TestCase
{
    /** @var list<array{string, array<string, mixed>, int, BrowserWorkerMode}> */
    private array $calls = [];

    /** @param array<string, mixed> $result */
    private function runner(array $result): BrowserWorkerRunner
    {
        $runner = $this->createMock(BrowserWorkerRunner::class);
        $runner->method('run')->willReturnCallback(function (string $script, array $entry, int $actor, float $timeout = 60, bool $forward = true, BrowserWorkerMode $mode = BrowserWorkerMode::Read) use ($result): array {
            $this->calls[] = [$script, $entry, $actor, $mode];
            return $result;
        });

        return $runner;
    }

    private function configuration(): LegacyConfiguration
    {
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['url_path' => '/kadupul/']);

        return $configuration;
    }

    /** @return array<string, mixed> */
    private static function view(): array
    {
        return [
            'files' => ['cacti.log'], 'rows' => [['clogError', 'ERROR: <a href="host.php?id=7">Device[7]</a><script>x</script>']],
            'total' => 1, 'lines_per_page' => 50, 'threshold' => false, 'limited' => true, 'scope' => 'filtered', 'regex_error' => null,
            'filters' => ['page' => 1, 'tail_lines' => 50, 'message_type' => -1, 'filename' => 'cacti.log', 'refresh' => 60, 'reverse' => 1, 'matches' => 1, 'rfilter' => ''],
        ];
    }

    public function testAConfirmedLogViewBecomesTextAndLinks(): void
    {
        $view = (new LegacyLogFiles($this->runner(self::view()), $this->configuration()))->view(new Actor(42, 'operator'), false, LogFilters::fromQuery(['tail_lines' => '50']));
        self::assertSame(['legacy-log-view.php', 42, BrowserWorkerMode::Read], [$this->calls[0][0], $this->calls[0][2], $this->calls[0][3]]);
        self::assertSame('/kadupul/about.php', $this->calls[0][1]['page_path']);
        self::assertFalse($this->calls[0][1]['administrator']);
        self::assertSame([['text' => 'ERROR: ', 'href' => null], ['text' => 'Device[7]', 'href' => 'host.php?id=7']], $view->lines[0]->segments);
        self::assertTrue($view->limited);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function malformedViews(): iterable
    {
        $view = self::view();
        yield 'missing files' => [array_diff_key($view, ['files' => 1])];
        yield 'file not text' => [['files' => [7]] + $view];
        yield 'unknown scope' => [['scope' => 'everything'] + $view];
        yield 'row class' => [['rows' => [['onclick', 'x']]] + $view];
        yield 'row shape' => [['rows' => [['even']]] + $view];
        yield 'filter type' => [['filters' => ['page' => '1'] + $view['filters']] + $view];
        yield 'limited missing' => [array_diff_key($view, ['limited' => 1])];
        yield 'regex error type' => [['regex_error' => 3] + $view];
    }

    #[DataProvider('malformedViews')]
    public function testAnUnconfirmedLogViewIsRefused(array $result): void
    {
        $this->expectExceptionMessage('The log page could not be confirmed.');
        (new LegacyLogFiles($this->runner($result), $this->configuration()))->view(new Actor(42, 'operator'), true, LogFilters::fromQuery([]));
    }

    public function testPurgeRunsAsAMutationAndNeedsAnOutcome(): void
    {
        $files = new LegacyLogFiles($this->runner(['outcome' => 'clog_purged']), $this->configuration());
        self::assertSame('clog_purged', $files->purge(new Actor(42, 'operator'), 'cacti.log'));
        self::assertSame(['legacy-log-purge.php', ['page_path' => '/kadupul/about.php', 'filename' => 'cacti.log'], 42, BrowserWorkerMode::Mutation], $this->calls[0]);
        $this->expectExceptionMessage('The log purge outcome could not be confirmed.');
        (new LegacyLogFiles($this->runner([]), $this->configuration()))->purge(new Actor(42, 'operator'), 'cacti.log');
    }

    private function links(array $result, ?\PDO $pdo = null, ?OperatorLog $log = null): LegacyExternalLinkPages
    {
        $database = $this->createMock(DatabaseConnection::class);
        $database->method('get')->willReturn($pdo ?? new \PDO('sqlite::memory:'));

        return new LegacyExternalLinkPages($database, $this->runner($result), $this->configuration(), $log ?? $this->createMock(OperatorLog::class));
    }

    public function testLinkRowsAreReadAndCheckedBeforeUse(): void
    {
        $pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE external_links(id INTEGER, sortorder INTEGER, title TEXT, contentfile TEXT, style TEXT, extendedstyle TEXT, enabled TEXT, refresh INTEGER)');
        $pdo->exec("INSERT INTO external_links VALUES(7, 1, 'Status', 'page.php', 'CONSOLE', '', 'on', 30), (8, 1, NULL, 'x.php', 'TAB', '', '', 0), (10, 2, 'Default', 'basic-example.html', 'CONSOLE', '', 'on', NULL)");
        $links = $this->links([], $pdo);
        self::assertEquals(new ExternalLink(7, 1, 'Status', 'page.php', 'CONSOLE', '', true, 30), $links->find(7));
        // The column's NULL default means no automatic refresh, not an unreadable row.
        self::assertEquals(new ExternalLink(10, 2, 'Default', 'basic-example.html', 'CONSOLE', '', true, 0), $links->find(10));
        self::assertNull($links->find(9));
        $this->expectExceptionMessage('The external link could not be read.');
        $links->find(8);
    }

    public function testContentCrossesOnlyAsConfirmedText(): void
    {
        self::assertSame('<p>ok</p>', $this->links(['found' => true, 'html' => '<p>ok</p>'])->content(new Actor(42, 'operator'), 7));
        self::assertSame(['legacy-external-link.php', ['page_path' => '/kadupul/about.php', 'link_id' => 7], 42, BrowserWorkerMode::Read], $this->calls[0]);
        self::assertNull($this->links(['found' => false, 'html' => ''])->content(new Actor(42, 'operator'), 7));
        $this->expectExceptionMessage('The external link content could not be confirmed.');
        $this->links(['found' => 'yes', 'html' => ''])->content(new Actor(42, 'operator'), 7);
    }

    /** @return iterable<string, array{array<string, mixed>, bool}> worker answer, confirmed */
    public static function errorReportAnswers(): iterable
    {
        yield 'mailed' => [['reported' => true], true];
        yield 'debounced' => [['reported' => false], true];
        yield 'missing' => [[], false];
        yield 'not a flag' => [['reported' => 1], false];
    }

    #[DataProvider('errorReportAnswers')]
    public function testAHelpErrorReportRunsInTheViewersSessionAndNeedsItsAnswer(array $answer, bool $confirmed): void
    {
        $directory = sys_get_temp_dir() . '/kadupul-help-report-' . bin2hex(random_bytes(8));
        self::assertTrue(mkdir($directory . '/include', 0700, true));
        self::assertNotFalse(file_put_contents($directory . '/include/config.php', "<?php\n\$url_path = '/kadupul/';\n"));
        try {
            $reports = new LegacyPageErrorReports($this->runner($answer), new InstallationConfiguration($directory));
            if (!$confirmed) {
                $this->expectExceptionMessage('The page error report could not be confirmed.');
            }
            $reports->report(new Actor(42, 'operator'), 'host.php?id=<b>', 500);
        } finally {
            // help.php's debounce lives in the viewer's session, so the worker
            // runs as that viewer, in read mode, without the page's request.
            self::assertSame([['legacy-help-error.php', ['page_path' => '/kadupul/help.php', 'report_page' => 'host.php?id=<b>', 'report_status' => 500], 42, BrowserWorkerMode::Read]], $this->calls);
            unlink($directory . '/include/config.php');
            rmdir($directory . '/include');
            rmdir($directory);
        }
    }

    public function testABlockedUrlIsASecurityLogEntry(): void
    {
        $log = $this->createMock(OperatorLog::class);
        $log->expects($this->once())->method('record')->with('SECURITY', "External Link ID '7' with Title 'Status' attempted to inject an invalid URL and was blocked!");
        $this->links([], null, $log)->reportBlockedUrl(new ExternalLink(7, 1, 'Status', 'javascript:x', 'CONSOLE', '', true, 0));
    }
}
