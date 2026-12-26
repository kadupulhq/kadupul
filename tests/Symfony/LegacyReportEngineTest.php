<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyReportEngine;

use Kadupul\Platform\Contract\BrowserWorkerMode;
use Kadupul\Platform\Contract\BrowserWorkerRunner;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Reporting\Domain\ReportScope;
use Kadupul\Reporting\Infrastructure\Legacy\LegacyReportEngine;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

// LegacyReportEngine over a runner double that answers as a worker would.
// A worker answer outside the operation's shape is an unavailable or
// uncertain outcome, never a partial result. ReportWorkerNativeTest runs the
// real workers.

beforeEach(function (): void {
    $this->answer = [];
    $this->runs = [];
    $this->urlPath = '/';
    $this->requests = new RequestStack();
    $this->requests->push(Request::create('/reports/user/1'));
});

test('well formed answers pass through for the actor and scope', function (): void {
    $this->answer = ['html' => '<p>Report</p>'];
    expect(engine()->preview(ReportScope::User, 7, 3))->toBe('<p>Report</p>');
    $this->answer = ['events' => ['2026-12-08 08:00:00 - Tuesday']];
    expect(engine()->events(ReportScope::Admin, 7, 3))->toBe(['2026-12-08 08:00:00 - Tuesday']);
    $this->answer = ['items' => [4 => ['host_id'], 5 => []]];
    expect(engine()->hiddenItemFields(ReportScope::User, 7, 3))->toBe([4 => ['host_id'], 5 => []]);
    $this->answer = ['rejected' => ['branch_id']];
    expect(engine()->rejectedItemFields(ReportScope::User, 7, ['tree_id' => 5, 'branch_id' => 8]))->toBe(['branch_id']);
    $this->answer = ['options' => [['id' => 4, 'label' => 'core']]];
    expect(engine()->options(ReportScope::User, 7, 'hosts', 'co', ['site_id' => 1]))->toBe([['id' => 4, 'label' => 'core']]);
    $this->answer = ['results' => [['report' => 3, 'sent' => true, 'message' => 'Sent', 'extra' => 'dropped'], ['report' => 4, 'sent' => false, 'message' => 'not-owner']]];
    expect(engine()->send(ReportScope::Admin, 7, [3, 4]))->toBe([['report' => 3, 'sent' => true, 'message' => 'Sent'], ['report' => 4, 'sent' => false, 'message' => 'not-owner']]);

    expect($this->runs)->toBe([
        ['legacy-report-user.php', ['page_path' => '/reports_user.php', 'operation' => 'preview', 'reports' => [3], 'kind' => '', 'term' => '', 'filters' => []], 7, 60.0, BrowserWorkerMode::Read],
        ['legacy-report-admin.php', ['page_path' => '/reports_admin.php', 'operation' => 'events', 'reports' => [3], 'kind' => '', 'term' => '', 'filters' => []], 7, 60.0, BrowserWorkerMode::Read],
        ['legacy-report-user.php', ['page_path' => '/reports_user.php', 'operation' => 'hidden', 'reports' => [3], 'kind' => '', 'term' => '', 'filters' => []], 7, 60.0, BrowserWorkerMode::Read],
        ['legacy-report-user.php', ['page_path' => '/reports_user.php', 'operation' => 'check', 'reports' => [], 'kind' => '', 'term' => '', 'filters' => ['tree_id' => 5, 'branch_id' => 8]], 7, 60.0, BrowserWorkerMode::Read],
        ['legacy-report-user.php', ['page_path' => '/reports_user.php', 'operation' => 'options', 'reports' => [], 'kind' => 'hosts', 'term' => 'co', 'filters' => ['site_id' => 1]], 7, 60.0, BrowserWorkerMode::Read],
        // Sending mails, so it is a mutation with the longer budget.
        ['legacy-report-admin.php', ['page_path' => '/reports_admin.php', 'operation' => 'send', 'reports' => [3, 4], 'kind' => '', 'term' => '', 'filters' => []], 7, 300.0, BrowserWorkerMode::Mutation],
    ]);
});

test('an answer outside its shape is refused', function (): void {
    $refused = [
        'preview' => [[], ['html' => 5]],
        'events' => [[], ['events' => 'x'], ['events' => [1 => 'a']], ['events' => ['a', 2]]],
        'hidden' => [[], ['items' => 'x'], ['items' => [0 => []]], ['items' => ['a' => []]], ['items' => [4 => 'host_id']], ['items' => [4 => [1 => 'host_id']]], ['items' => [4 => ['site_id']]]],
        'check' => [[], ['rejected' => 'x'], ['rejected' => [1 => 'tree_id']], ['rejected' => [5]], ['rejected' => ['host_id']]],
        'options' => [['options' => ['x']], ['options' => [['id' => '4', 'label' => 'core']]], ['options' => [['id' => 4]]]],
        // A missing, extra, reordered or malformed outcome leaves the send uncertain.
        'send' => [[], ['results' => [['report' => 3, 'sent' => true, 'message' => 'Sent']]], ['results' => [['report' => 4, 'sent' => true, 'message' => ''], ['report' => 3, 'sent' => true, 'message' => '']]],
            ['results' => [['report' => 3, 'sent' => 'yes', 'message' => ''], ['report' => 4, 'sent' => true, 'message' => '']]], ['results' => ['x', 'y']]],
    ];
    foreach ($refused as $operation => $answers) {
        foreach ($answers as $answer) {
            $this->answer = $answer;
            expect(fn() => match ($operation) {
                'preview' => engine()->preview(ReportScope::User, 7, 3),
                'events' => engine()->events(ReportScope::User, 7, 3),
                'hidden' => engine()->hiddenItemFields(ReportScope::User, 7, 3),
                'check' => engine()->rejectedItemFields(ReportScope::User, 7, ['tree_id' => 5]),
                'options' => engine()->options(ReportScope::User, 7, 'hosts', '', []),
                default => engine()->send(ReportScope::User, 7, [3, 4]),
            })->toThrow(function (\RuntimeException $error) use (&$operation, &$answer): void {
                expect($error->getMessage())->toInclude($operation === 'send' ? 'uncertain' : 'unavailable', json_encode($answer));
            }, message: $operation . ' accepted ' . json_encode($answer));
        }
    }
    // A check that rejects nothing, and an empty choice list, are answers.
    $this->answer = ['rejected' => []];
    expect(engine()->rejectedItemFields(ReportScope::User, 7, ['tree_id' => 5]))->toBe([]);
    $this->answer = ['options' => []];
    expect(engine()->options(ReportScope::User, 7, 'hosts', '', []))->toBe([]);
});

test('the installation path must be a local absolute path', function (): void {
    $this->answer = ['html' => ''];
    $this->urlPath = '/cacti/';
    engine()->preview(ReportScope::User, 7, 3);
    expect($this->runs[0][1]['page_path'])->toBe('/cacti/reports_user.php');
    foreach (['cacti/', '//evil.example/', "/ca cti/", '/cacti?x=1/', '/cacti\\'] as $path) {
        $this->urlPath = $path;
        expect(fn() => engine()->preview(ReportScope::User, 7, 3))->toThrow(function (\RuntimeException $error): void {
            expect($error->getMessage())->toBe('Invalid installation path.');
        }, message: 'Accepted installation path ' . $path);
    }
    expect($this->runs)->toHaveCount(1);
});

function engine(): LegacyReportEngine
{
    $runner = test()->createStub(BrowserWorkerRunner::class);
    $runner->method('run')->willReturnCallback(function (string $script, array $entry, int $actor, float $timeout, bool $forward, BrowserWorkerMode $mode): array {
        test()->runs = [...test()->runs, [$script, $entry, $actor, $timeout, $mode]];
        return ['status' => 'ok', 'actor' => $actor] + test()->answer;
    });
    $configuration = test()->createStub(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['url_path' => test()->urlPath]);

    return new LegacyReportEngine($runner, $configuration, test()->requests);
}
