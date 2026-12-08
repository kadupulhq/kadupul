<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\Platform\Application\ReadModel\LogView;
use Kadupul\Platform\Contract\BrowserWorkerMode;
use Kadupul\Platform\Contract\BrowserWorkerRunner;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Domain\Log\LogFilters;
use Kadupul\Platform\Infrastructure\Legacy\LegacyLogFiles;
use Kadupul\Platform\Infrastructure\Legacy\LogLineMarkup;
use Kadupul\Platform\Infrastructure\Legacy\LogPatternBudget;
use PHPUnit\Framework\TestCase;

final class LogViewerPartsTest extends TestCase
{
    public function testFiltersKeepOnlyTheSuppliedLegacyValues(): void
    {
        $filters = LogFilters::fromQuery(['tail_lines' => '-1', 'message_type' => '99', 'refresh' => '9999999', 'filename' => 'cacti_stderr.log-20261201', 'rfilter' => 'Device\[7\]', 'clear' => '']);
        self::assertSame(['tail_lines' => '-1', 'message_type' => '99', 'refresh' => '9999999', 'filename' => 'cacti_stderr.log-20261201', 'rfilter' => 'Device\[7\]'], $filters->values);
        self::assertTrue($filters->clear);
        self::assertSame([], LogFilters::fromQuery([])->values);
        foreach ([['tail_lines' => '010'], ['message_type' => '-2'], ['filename' => 'a/b'], ['filename' => ''], ['filename' => "x\x01"], ['rfilter' => "a\nb"], ['rfilter' => "\xff"], [0 => 'x'], ['page' => '1.5']] as $query) {
            try {
                LogFilters::fromQuery($query);
                self::fail('Accepted ' . json_encode($query));
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function testLineMarkupKeepsTextAndSafeLinksOnly(): void
    {
        self::assertSame([
            ['text' => 'ERROR &lt;b&gt; ', 'href' => null],
            ['text' => 'Device[7]', 'href' => 'host.php?action=edit&id=7'],
            ['text' => ' and bad proto', 'href' => null],
            ['text' => ' ', 'href' => 'https://example.org/x'],
            ['text' => ' tail <i>', 'href' => null],
        ], LogLineMarkup::segments('ERROR &amp;lt;b&amp;gt; <a class="x" href="host.php?action=edit&amp;id=7">Device[7]</a> and <a href="javascript:alert(1)">bad</a> <a href="//evil.example/">proto</a><a href="https://example.org/x"> </a><span onclick="x()"> tail &lt;i&gt;</span><script>s()</script>'));
        self::assertSame([['text' => 'plain', 'href' => null]], LogLineMarkup::segments('plain'));
        self::assertSame([], LogLineMarkup::segments(''));
    }

    public function testALineTheParserCannotReadIsShownAsPlainText(): void
    {
        $failed = static fn(\DOMDocument $document, string $wrapped): bool => false;
        self::assertSame([['text' => 'ERROR &lt;b&gt; Device[7] & more', 'href' => null]], LogLineMarkup::segments('ERROR &amp;lt;b&amp;gt; <a href="host.php?id=7">Device[7]</a> &amp; more', $failed));
        $empty = static fn(\DOMDocument $document, string $wrapped): bool => $document->loadHTML('<p>no wrapper</p>');
        self::assertSame([['text' => 'plain', 'href' => null]], LogLineMarkup::segments('plain', $empty));
    }

    public function testCatastrophicPatternsFailWithinTheBudget(): void
    {
        $subject = str_repeat('a', 40) . 'b';
        $started = microtime(true);
        self::assertNull(LogPatternBudget::excluded('/(a+)+$/', $subject));
        $result = LogPatternBudget::within(static fn(): array => [preg_match('/(a+)+$/', $subject), preg_last_error()]);
        self::assertSame([false, PREG_BACKTRACK_LIMIT_ERROR], $result);
        self::assertLessThan(2.0, microtime(true) - $started);
        self::assertNotSame('10000', ini_get('pcre.backtrack_limit'));
    }

    public function testABudgetThatCannotBeAppliedRunsNothingAndRestoresWhatItSet(): void
    {
        $before = ini_get('pcre.backtrack_limit');
        $ran = false;
        try {
            LogPatternBudget::within(static function () use (&$ran): void {
                $ran = true;
            }, ['pcre.backtrack_limit' => '123', 'kadupul.no_such_setting' => '1']);
            self::fail('A setting that cannot be applied must refuse the work.');
        } catch (\RuntimeException $error) {
            self::assertSame('The log pattern budget could not be applied.', $error->getMessage());
        }
        self::assertFalse($ran);
        self::assertSame($before, ini_get('pcre.backtrack_limit'));
    }

    public function testExclusionPatternsMatchAndFailClosed(): void
    {
        self::assertTrue(LogPatternBudget::excluded('/secret/i', 'A SECRET line'));
        self::assertFalse(LogPatternBudget::excluded('#secret#', 'public'));
        foreach (['', 'secret', '\\secret\\', '/unterminated', '/(/'] as $pattern) {
            self::assertNull(LogPatternBudget::excluded($pattern, 'secret'), $pattern);
        }
    }

    public function testWorkerResultsAreCheckedBeforeTheyReachTheTemplate(): void
    {
        $valid = [
            'files' => ['cacti.log'], 'rows' => [['clogError', 'ERROR <a href="host.php?id=1">Device[1]</a>']], 'total' => 1, 'lines_per_page' => 50,
            'filters' => ['page' => 1, 'tail_lines' => 50, 'message_type' => -1, 'filename' => 'cacti.log', 'refresh' => 60, 'reverse' => 1, 'matches' => 1, 'rfilter' => ''],
            'threshold' => false, 'scope' => 'unfiltered', 'regex_error' => null, 'limited' => false,
        ];
        $view = $this->files($valid)->view(new Actor(5, 'viewer'), false, LogFilters::fromQuery(['page' => '1']));
        self::assertInstanceOf(LogView::class, $view);
        self::assertSame([['text' => 'ERROR ', 'href' => null], ['text' => 'Device[1]', 'href' => 'host.php?id=1']], $view->lines[0]->segments);
        foreach ([['rows' => [['<b>', 'x']]], ['scope' => 'everything'], ['filters' => ['page' => '1'] + $valid['filters']], ['total' => '1'], ['files' => [1]]] as $broken) {
            try {
                $this->files($broken + $valid)->view(new Actor(5, 'viewer'), false, LogFilters::fromQuery([]));
                self::fail('Accepted ' . json_encode($broken));
            } catch (\RuntimeException) {
                self::assertTrue(true);
            }
        }
        self::assertSame('clog_remove', $this->files(['outcome' => 'clog_remove'], BrowserWorkerMode::Mutation)->purge(new Actor(5, 'admin'), 'cacti.log-1'));
        $this->expectException(\RuntimeException::class);
        $this->files([], BrowserWorkerMode::Mutation)->purge(new Actor(5, 'admin'), 'cacti.log');
    }

    /** @param array<string, mixed> $result */
    private function files(array $result, BrowserWorkerMode $mode = BrowserWorkerMode::Read): LegacyLogFiles
    {
        $runner = $this->createMock(BrowserWorkerRunner::class);
        $runner->expects(self::once())->method('run')->willReturnCallback(static function (string $script, array $entry, int $actor, float $timeout, bool $forward, BrowserWorkerMode $used = BrowserWorkerMode::Read) use ($result, $mode): array {
            self::assertSame(5, $actor);
            self::assertFalse($forward);
            self::assertSame($mode, $used);
            self::assertSame('/cacti/about.php', $entry['page_path']);
            return $result;
        });
        $configuration = $this->createMock(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['url_path' => '/cacti/']);

        return new LegacyLogFiles($runner, $configuration);
    }
}
