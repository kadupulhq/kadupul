<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Platform\LogViewerParts;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\Platform\Application\ReadModel\LogView;
use Kadupul\Platform\Contract\BrowserWorkerMode;
use Kadupul\Platform\Contract\BrowserWorkerRunner;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Domain\Log\LogFilters;
use Kadupul\Platform\Infrastructure\Legacy\LegacyLogFiles;
use Kadupul\Platform\Infrastructure\Legacy\LogLineMarkup;
use Kadupul\Platform\Infrastructure\Legacy\LogPatternBudget;

test('filters keep only the supplied legacy values', function (): void {
    $filters = LogFilters::fromQuery(['tail_lines' => '-1', 'message_type' => '99', 'refresh' => '9999999', 'filename' => 'cacti_stderr.log-20261201', 'rfilter' => 'Device\[7\]', 'clear' => '']);
    expect($filters->values)->toBe(['tail_lines' => '-1', 'message_type' => '99', 'refresh' => '9999999', 'filename' => 'cacti_stderr.log-20261201', 'rfilter' => 'Device\[7\]'])
        ->and($filters->clear)->toBeTrue()
        ->and(LogFilters::fromQuery([])->values)->toBe([]);
    foreach ([['tail_lines' => '010'], ['message_type' => '-2'], ['filename' => 'a/b'], ['filename' => ''], ['filename' => "x\x01"], ['rfilter' => "a\nb"], ['rfilter' => "\xff"], [0 => 'x'], ['page' => '1.5']] as $query) {
        try {
            LogFilters::fromQuery($query);
            $this->fail('Accepted ' . json_encode($query));
        } catch (\InvalidArgumentException) {
            expect(true)->toBeTrue();
        }
    }
});

test('line markup keeps text and safe links only', function (): void {
    expect(LogLineMarkup::segments('ERROR &amp;lt;b&amp;gt; <a class="x" href="host.php?action=edit&amp;id=7">Device[7]</a> and <a href="javascript:alert(1)">bad</a> <a href="//evil.example/">proto</a><a href="https://example.org/x"> </a><span onclick="x()"> tail &lt;i&gt;</span><script>s()</script>'))->toBe([
        ['text' => 'ERROR &lt;b&gt; ', 'href' => null],
        ['text' => 'Device[7]', 'href' => 'host.php?action=edit&id=7'],
        ['text' => ' and bad proto', 'href' => null],
        ['text' => ' ', 'href' => 'https://example.org/x'],
        ['text' => ' tail <i>', 'href' => null],
    ])
        ->and(LogLineMarkup::segments('plain'))->toBe([['text' => 'plain', 'href' => null]])
        ->and(LogLineMarkup::segments(''))->toBe([]);
});

test('a line the parser cannot read is shown as plain text', function (): void {
    $failed = static fn(\DOMDocument $document, string $wrapped): bool => false;
    expect(LogLineMarkup::segments('ERROR &amp;lt;b&amp;gt; <a href="host.php?id=7">Device[7]</a> &amp; more', $failed))->toBe([['text' => 'ERROR &lt;b&gt; Device[7] & more', 'href' => null]]);
    $empty = static fn(\DOMDocument $document, string $wrapped): bool => $document->loadHTML('<p>no wrapper</p>');
    expect(LogLineMarkup::segments('plain', $empty))->toBe([['text' => 'plain', 'href' => null]]);
});

test('catastrophic patterns fail within the budget', function (): void {
    $subject = str_repeat('a', 40) . 'b';
    $started = microtime(true);
    expect(LogPatternBudget::excluded('/(a+)+$/', $subject))->toBeNull();
    $result = LogPatternBudget::within(static fn(): array => [preg_match('/(a+)+$/', $subject), preg_last_error()]);
    expect($result)->toBe([false, PREG_BACKTRACK_LIMIT_ERROR])
        ->and(microtime(true) - $started)->toBeLessThan(2.0)
        ->and(ini_get('pcre.backtrack_limit'))->not->toBe('10000');
});

test('a budget that cannot be applied runs nothing and restores what it set', function (): void {
    $before = ini_get('pcre.backtrack_limit');
    $ran = false;
    try {
        LogPatternBudget::within(static function () use (&$ran): void {
            $ran = true;
        }, ['pcre.backtrack_limit' => '123', 'kadupul.no_such_setting' => '1']);
        $this->fail('A setting that cannot be applied must refuse the work.');
    } catch (\RuntimeException $error) {
        expect($error->getMessage())->toBe('The log pattern budget could not be applied.');
    }
    expect($ran)->toBeFalse()
        ->and(ini_get('pcre.backtrack_limit'))->toBe($before);
});

test('exclusion patterns match and fail closed', function (): void {
    expect(LogPatternBudget::excluded('/secret/i', 'A SECRET line'))->toBeTrue()
        ->and(LogPatternBudget::excluded('#secret#', 'public'))->toBeFalse();
    foreach (['', 'secret', '\\secret\\', '/unterminated', '/(/'] as $pattern) {
        expect(LogPatternBudget::excluded($pattern, 'secret'))->toBeNull($pattern);
    }
});

test('worker results are checked before they reach the template', function (): void {
    $valid = [
        'files' => ['cacti.log'], 'rows' => [['clogError', 'ERROR <a href="host.php?id=1">Device[1]</a>']], 'total' => 1, 'lines_per_page' => 50,
        'filters' => ['page' => 1, 'tail_lines' => 50, 'message_type' => -1, 'filename' => 'cacti.log', 'refresh' => 60, 'reverse' => 1, 'matches' => 1, 'rfilter' => ''],
        'threshold' => false, 'scope' => 'unfiltered', 'regex_error' => null, 'limited' => false,
    ];
    $view = files($valid)->view(new Actor(5, 'viewer'), false, LogFilters::fromQuery(['page' => '1']));
    expect($view)->toBeInstanceOf(LogView::class)
        ->and($view->lines[0]->segments)->toBe([['text' => 'ERROR ', 'href' => null], ['text' => 'Device[1]', 'href' => 'host.php?id=1']]);
    foreach ([['rows' => [['<b>', 'x']]], ['scope' => 'everything'], ['filters' => ['page' => '1'] + $valid['filters']], ['total' => '1'], ['files' => [1]]] as $broken) {
        try {
            files($broken + $valid)->view(new Actor(5, 'viewer'), false, LogFilters::fromQuery([]));
            $this->fail('Accepted ' . json_encode($broken));
        } catch (\RuntimeException) {
            expect(true)->toBeTrue();
        }
    }
    expect(files(['outcome' => 'clog_remove'], BrowserWorkerMode::Mutation)->purge(new Actor(5, 'admin'), 'cacti.log-1'))->toBe('clog_remove');
    $this->expectException(\RuntimeException::class);
    files([], BrowserWorkerMode::Mutation)->purge(new Actor(5, 'admin'), 'cacti.log');
});

/** @param array<string, mixed> $result */
function files(array $result, BrowserWorkerMode $mode = BrowserWorkerMode::Read): LegacyLogFiles
{
    $runner = test()->createMock(BrowserWorkerRunner::class);
    $runner->expects(test()->once())->method('run')->willReturnCallback(static function (string $script, array $entry, int $actor, float $timeout, bool $forward, BrowserWorkerMode $used = BrowserWorkerMode::Read) use ($result, $mode): array {
        expect($actor)->toBe(5)
            ->and($forward)->toBeFalse()
            ->and($used)->toBe($mode)
            ->and($entry['page_path'])->toBe('/cacti/about.php');
        return $result;
    });
    $configuration = test()->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['url_path' => '/cacti/']);

    return new LegacyLogFiles($runner, $configuration);
}
