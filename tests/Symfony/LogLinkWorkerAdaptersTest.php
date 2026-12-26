<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LogLinkWorkerAdapters;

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

// What crosses from the log and link workers is checked before a page uses it.

beforeEach(function (): void {
    $this->calls = [];
});

/** @param array<string, mixed> $result */
function runner(array $result): BrowserWorkerRunner
{
    $runner = test()->createMock(BrowserWorkerRunner::class);
    $runner->method('run')->willReturnCallback(function (string $script, array $entry, int $actor, float $timeout = 60, bool $forward = true, BrowserWorkerMode $mode = BrowserWorkerMode::Read) use ($result): array {
        test()->calls = [...test()->calls, [$script, $entry, $actor, $mode]];
        return $result;
    });

    return $runner;
}

function configuration(): LegacyConfiguration
{
    $configuration = test()->createMock(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['url_path' => '/kadupul/']);

    return $configuration;
}

/** @return array<string, mixed> */
function view(): array
{
    return [
        'files' => ['cacti.log'], 'rows' => [['clogError', 'ERROR: <a href="host.php?id=7">Device[7]</a><script>x</script>']],
        'total' => 1, 'lines_per_page' => 50, 'threshold' => false, 'limited' => true, 'scope' => 'filtered', 'regex_error' => null,
        'filters' => ['page' => 1, 'tail_lines' => 50, 'message_type' => -1, 'filename' => 'cacti.log', 'refresh' => 60, 'reverse' => 1, 'matches' => 1, 'rfilter' => ''],
    ];
}

test('a confirmed log view becomes text and links', function (): void {
    $view = (new LegacyLogFiles(runner(view()), configuration()))->view(new Actor(42, 'operator'), false, LogFilters::fromQuery(['tail_lines' => '50']));
    expect([$this->calls[0][0], $this->calls[0][2], $this->calls[0][3]])->toBe(['legacy-log-view.php', 42, BrowserWorkerMode::Read])
        ->and($this->calls[0][1]['page_path'])->toBe('/kadupul/about.php')
        ->and($this->calls[0][1]['administrator'])->toBeFalse()
        ->and($view->lines[0]->segments)->toBe([['text' => 'ERROR: ', 'href' => null], ['text' => 'Device[7]', 'href' => 'host.php?id=7']])
        ->and($view->limited)->toBeTrue();
});

dataset('malformed views', function (): iterable {
    $view = view();
    yield 'missing files' => [array_diff_key($view, ['files' => 1])];
    yield 'file not text' => [['files' => [7]] + $view];
    yield 'unknown scope' => [['scope' => 'everything'] + $view];
    yield 'row class' => [['rows' => [['onclick', 'x']]] + $view];
    yield 'row shape' => [['rows' => [['even']]] + $view];
    yield 'filter type' => [['filters' => ['page' => '1'] + $view['filters']] + $view];
    yield 'limited missing' => [array_diff_key($view, ['limited' => 1])];
    yield 'regex error type' => [['regex_error' => 3] + $view];
});

test('an unconfirmed log view is refused', function (array $result): void {
    $this->expectExceptionMessage('The log page could not be confirmed.');
    (new LegacyLogFiles(runner($result), configuration()))->view(new Actor(42, 'operator'), true, LogFilters::fromQuery([]));
})->with('malformed views');

test('purge runs as a mutation and needs an outcome', function (): void {
    $files = new LegacyLogFiles(runner(['outcome' => 'clog_purged']), configuration());
    expect($files->purge(new Actor(42, 'operator'), 'cacti.log'))->toBe('clog_purged')
        ->and($this->calls[0])->toBe(['legacy-log-purge.php', ['page_path' => '/kadupul/about.php', 'filename' => 'cacti.log'], 42, BrowserWorkerMode::Mutation]);
    $this->expectExceptionMessage('The log purge outcome could not be confirmed.');
    (new LegacyLogFiles(runner([]), configuration()))->purge(new Actor(42, 'operator'), 'cacti.log');
});

function links(?\PDO $pdo = null, ?OperatorLog $log = null): LegacyExternalLinkPages
{
    $database = test()->createMock(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo ?? new \PDO('sqlite::memory:'));

    return new LegacyExternalLinkPages($database, $log ?? test()->createMock(OperatorLog::class));
}

test('link rows are read and checked before use', function (): void {
    $pdo = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE external_links(id INTEGER, sortorder INTEGER, title TEXT, contentfile TEXT, style TEXT, extendedstyle TEXT, enabled TEXT, refresh INTEGER)');
    $pdo->exec("INSERT INTO external_links VALUES(7, 1, 'Status', 'page.php', 'CONSOLE', '', 'on', 30), (8, 1, NULL, 'x.php', 'TAB', '', '', 0), (10, 2, 'Default', 'basic-example.html', 'CONSOLE', '', 'on', NULL)");
    $links = links($pdo);
    expect($links->find(7))->toEqual(new ExternalLink(7, 1, 'Status', 'page.php', 'CONSOLE', '', true, 30));
    // The column's NULL default means no automatic refresh, not an unreadable row.
    expect($links->find(10))->toEqual(new ExternalLink(10, 2, 'Default', 'basic-example.html', 'CONSOLE', '', true, 0))
        ->and($links->find(9))->toBeNull();
    $this->expectExceptionMessage('The external link could not be read.');
    $links->find(8);
});

dataset('error report answers', function (): iterable {
    yield 'mailed' => [['reported' => true], true];
    yield 'debounced' => [['reported' => false], true];
    yield 'missing' => [[], false];
    yield 'not a flag' => [['reported' => 1], false];
});

test('a help error report runs in the viewers session and needs its answer', function (array $answer, bool $confirmed): void {
    $directory = sys_get_temp_dir() . '/kadupul-help-report-' . bin2hex(random_bytes(8));
    expect(mkdir($directory . '/include', 0700, true))->toBeTrue()
        ->and(file_put_contents($directory . '/include/config.php', "<?php\n\$url_path = '/kadupul/';\n"))->not->toBeFalse();
    try {
        $reports = new LegacyPageErrorReports(runner($answer), new InstallationConfiguration($directory));
        if (!$confirmed) {
            $this->expectExceptionMessage('The page error report could not be confirmed.');
        }
        $reports->report(new Actor(42, 'operator'), 'host.php?id=<b>', 500);
    } finally {
        // help.php's debounce lives in the viewer's session, so the worker
        // runs as that viewer, in read mode, without the page's request.
        expect($this->calls)->toBe([['legacy-help-error.php', ['page_path' => '/kadupul/help.php', 'report_page' => 'host.php?id=<b>', 'report_status' => 500], 42, BrowserWorkerMode::Read]]);
        unlink($directory . '/include/config.php');
        rmdir($directory . '/include');
        rmdir($directory);
    }
})->with('error report answers');

test('a blocked url is a security log entry', function (): void {
    $log = $this->createMock(OperatorLog::class);
    $log->expects($this->once())->method('record')->with('SECURITY', "External Link ID '7' with Title 'Status' attempted to inject an invalid URL and was blocked!");
    links(null, $log)->reportBlockedUrl(new ExternalLink(7, 1, 'Status', 'javascript:x', 'CONSOLE', '', true, 0));
});
