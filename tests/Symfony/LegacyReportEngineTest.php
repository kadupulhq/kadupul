<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Platform\Contract\BrowserWorkerMode;
use Kadupul\Platform\Contract\BrowserWorkerRunner;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Reporting\Infrastructure\Legacy\LegacyReportEngine;
use Kadupul\Reporting\Domain\ReportScope;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * LegacyReportEngine over a runner double that answers as a worker would.
 * A worker answer outside the operation's shape is an unavailable or
 * uncertain outcome, never a partial result. ReportWorkerNativeTest runs the
 * real workers.
 */
final class LegacyReportEngineTest extends TestCase
{
    /** @var array<string, mixed> the worker answer for the next run */
    private array $answer = [];
    /** @var list<array{string, array<string, mixed>, int, float, BrowserWorkerMode}> */
    private array $runs = [];
    private string $urlPath = '/';
    private RequestStack $requests;

    protected function setUp(): void
    {
        $this->requests = new RequestStack();
        $this->requests->push(Request::create('/reports/user/1'));
    }

    public function testWellFormedAnswersPassThroughForTheActorAndScope(): void
    {
        $this->answer = ['html' => '<p>Report</p>'];
        self::assertSame('<p>Report</p>', $this->engine()->preview(ReportScope::User, 7, 3));
        $this->answer = ['events' => ['2026-12-08 08:00:00 - Tuesday']];
        self::assertSame(['2026-12-08 08:00:00 - Tuesday'], $this->engine()->events(ReportScope::Admin, 7, 3));
        $this->answer = ['items' => [4 => ['host_id'], 5 => []]];
        self::assertSame([4 => ['host_id'], 5 => []], $this->engine()->hiddenItemFields(ReportScope::User, 7, 3));
        $this->answer = ['rejected' => ['branch_id']];
        self::assertSame(['branch_id'], $this->engine()->rejectedItemFields(ReportScope::User, 7, ['tree_id' => 5, 'branch_id' => 8]));
        $this->answer = ['options' => [['id' => 4, 'label' => 'core']]];
        self::assertSame([['id' => 4, 'label' => 'core']], $this->engine()->options(ReportScope::User, 7, 'hosts', 'co', ['site_id' => 1]));
        $this->answer = ['results' => [['report' => 3, 'sent' => true, 'message' => 'Sent', 'extra' => 'dropped'], ['report' => 4, 'sent' => false, 'message' => 'not-owner']]];
        self::assertSame([['report' => 3, 'sent' => true, 'message' => 'Sent'], ['report' => 4, 'sent' => false, 'message' => 'not-owner']], $this->engine()->send(ReportScope::Admin, 7, [3, 4]));

        self::assertSame([
            ['legacy-report-user.php', ['page_path' => '/reports_user.php', 'operation' => 'preview', 'reports' => [3], 'kind' => '', 'term' => '', 'filters' => []], 7, 60.0, BrowserWorkerMode::Read],
            ['legacy-report-admin.php', ['page_path' => '/reports_admin.php', 'operation' => 'events', 'reports' => [3], 'kind' => '', 'term' => '', 'filters' => []], 7, 60.0, BrowserWorkerMode::Read],
            ['legacy-report-user.php', ['page_path' => '/reports_user.php', 'operation' => 'hidden', 'reports' => [3], 'kind' => '', 'term' => '', 'filters' => []], 7, 60.0, BrowserWorkerMode::Read],
            ['legacy-report-user.php', ['page_path' => '/reports_user.php', 'operation' => 'check', 'reports' => [], 'kind' => '', 'term' => '', 'filters' => ['tree_id' => 5, 'branch_id' => 8]], 7, 60.0, BrowserWorkerMode::Read],
            ['legacy-report-user.php', ['page_path' => '/reports_user.php', 'operation' => 'options', 'reports' => [], 'kind' => 'hosts', 'term' => 'co', 'filters' => ['site_id' => 1]], 7, 60.0, BrowserWorkerMode::Read],
            // Sending mails, so it is a mutation with the longer budget.
            ['legacy-report-admin.php', ['page_path' => '/reports_admin.php', 'operation' => 'send', 'reports' => [3, 4], 'kind' => '', 'term' => '', 'filters' => []], 7, 300.0, BrowserWorkerMode::Mutation],
        ], $this->runs);
    }

    public function testAnAnswerOutsideItsShapeIsRefused(): void
    {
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
                try {
                    match ($operation) {
                        'preview' => $this->engine()->preview(ReportScope::User, 7, 3),
                        'events' => $this->engine()->events(ReportScope::User, 7, 3),
                        'hidden' => $this->engine()->hiddenItemFields(ReportScope::User, 7, 3),
                        'check' => $this->engine()->rejectedItemFields(ReportScope::User, 7, ['tree_id' => 5]),
                        'options' => $this->engine()->options(ReportScope::User, 7, 'hosts', '', []),
                        default => $this->engine()->send(ReportScope::User, 7, [3, 4]),
                    };
                    self::fail($operation . ' accepted ' . json_encode($answer));
                } catch (\RuntimeException $error) {
                    self::assertStringContainsString($operation === 'send' ? 'uncertain' : 'unavailable', $error->getMessage(), json_encode($answer));
                }
            }
        }
        // A check that rejects nothing, and an empty choice list, are answers.
        $this->answer = ['rejected' => []];
        self::assertSame([], $this->engine()->rejectedItemFields(ReportScope::User, 7, ['tree_id' => 5]));
        $this->answer = ['options' => []];
        self::assertSame([], $this->engine()->options(ReportScope::User, 7, 'hosts', '', []));
    }

    public function testTheInstallationPathMustBeALocalAbsolutePath(): void
    {
        $this->answer = ['html' => ''];
        $this->urlPath = '/cacti/';
        $this->engine()->preview(ReportScope::User, 7, 3);
        self::assertSame('/cacti/reports_user.php', $this->runs[0][1]['page_path']);
        foreach (['cacti/', '//evil.example/', "/ca cti/", '/cacti?x=1/', '/cacti\\'] as $path) {
            $this->urlPath = $path;
            try {
                $this->engine()->preview(ReportScope::User, 7, 3);
                self::fail('Accepted installation path ' . $path);
            } catch (\RuntimeException $error) {
                self::assertSame('Invalid installation path.', $error->getMessage());
            }
        }
        self::assertCount(1, $this->runs);
    }

    private function engine(): LegacyReportEngine
    {
        $runner = $this->createStub(BrowserWorkerRunner::class);
        $runner->method('run')->willReturnCallback(function (string $script, array $entry, int $actor, float $timeout, bool $forward, BrowserWorkerMode $mode): array {
            $this->runs[] = [$script, $entry, $actor, $timeout, $mode];
            return ['status' => 'ok', 'actor' => $actor] + $this->answer;
        });
        $configuration = $this->createStub(LegacyConfiguration::class);
        $configuration->method('values')->willReturn(['url_path' => $this->urlPath]);

        return new LegacyReportEngine($runner, $configuration, $this->requests);
    }
}
