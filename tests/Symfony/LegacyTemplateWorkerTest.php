<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Infrastructure\Legacy\LegacyTemplateWorker;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The answer checks the template editor gateways share. */
final class LegacyTemplateWorkerTest extends TestCase
{
    private const string REVISION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function testASelectionKeepsOnlyTheVerifiedColumnsInTheOrderAsked(): void
    {
        $rows = [
            ['id' => 3, 'name' => 'Third', 'graphs' => 0, 'revision' => self::REVISION, 'extra' => 'dropped'],
            ['id' => 7, 'name' => '', 'graphs' => 12, 'revision' => self::REVISION],
        ];

        self::assertSame([
            ['id' => 3, 'name' => 'Third', 'graphs' => 0, 'revision' => self::REVISION],
            ['id' => 7, 'name' => '', 'graphs' => 12, 'revision' => self::REVISION],
        ], LegacyTemplateWorker::selected(['templates' => $rows], [3, 7], 'unverified'));
    }

    /** @param array<mixed> $result */
    #[DataProvider('unverifiedSelections')]
    public function testASelectionThatDoesNotMatchTheIdsIsRefusedWithTheCallersMessage(array $result): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Templates could not be verified.');

        LegacyTemplateWorker::selected($result, [3], 'Templates could not be verified.');
    }

    /** @return iterable<string, array{array<mixed>}> */
    public static function unverifiedSelections(): iterable
    {
        $row = ['id' => 3, 'name' => 'Third', 'graphs' => 1, 'revision' => self::REVISION];

        yield 'no templates key' => [[]];
        yield 'templates is not a list' => [['templates' => ['first' => $row]]];
        yield 'fewer rows than ids' => [['templates' => []]];
        yield 'more rows than ids' => [['templates' => [$row, $row]]];
        yield 'a row is not an array' => [['templates' => ['row']]];
        yield 'another id' => [['templates' => [['id' => 4] + $row]]];
        yield 'an id as a string' => [['templates' => [['id' => '3'] + $row]]];
        yield 'a name that is not text' => [['templates' => [['name' => null] + $row]]];
        yield 'a graph count that is not an integer' => [['templates' => [['graphs' => '1'] + $row]]];
        yield 'a negative graph count' => [['templates' => [['graphs' => -1] + $row]]];
        yield 'a revision that is not text' => [['templates' => [['revision' => 1] + $row]]];
        yield 'a revision that is not a SHA-256 hash' => [['templates' => [['revision' => 'abc'] + $row]]];
        yield 'a revision with a trailing newline' => [['templates' => [['revision' => self::REVISION . "\n"] + $row]]];
    }

    public function testAChangeAttemptIsRecordedOnceAndNeitherABadEventNorAFailingTrailSurfaces(): void
    {
        $nonce = str_repeat('a', 32);
        $trail = new class implements AuditTrail {
            /** @var list<AuditEvent> */
            public array $events = [];

            public function record(AuditEvent $event): void
            {
                $this->events[] = $event;
            }
        };
        LegacyTemplateWorker::audit($trail, $nonce, 1, 'graph-template.delete', 'graph-template', '3', AuditEvent::DENIED, AuditEvent::DENIED);
        self::assertCount(1, $trail->events);
        self::assertSame([$nonce, 1, 'graph-template.delete', 'graph-template', '3', AuditEvent::DENIED, AuditEvent::DENIED], [
            $trail->events[0]->correlationId, $trail->events[0]->actorId, $trail->events[0]->action, $trail->events[0]->targetType,
            $trail->events[0]->targetId, $trail->events[0]->decision, $trail->events[0]->outcome,
        ]);

        // An event the contract refuses to build is dropped, as it was when each gateway built it.
        LegacyTemplateWorker::audit($trail, 'not-a-nonce', 1, 'graph-template.delete', 'graph-template', '3', AuditEvent::ALLOWED, AuditEvent::SUCCEEDED);
        self::assertCount(1, $trail->events);

        $failing = new class implements AuditTrail {
            public int $calls = 0;

            public function record(AuditEvent $event): void
            {
                ++$this->calls;
                throw new \RuntimeException('audit store is down');
            }
        };
        LegacyTemplateWorker::audit($failing, $nonce, 1, 'graph-template.delete', 'graph-template', '3', AuditEvent::ALLOWED, AuditEvent::FAILED);
        self::assertSame(1, $failing->calls);
    }
}
