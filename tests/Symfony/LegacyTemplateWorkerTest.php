<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\LegacyTemplateWorker;

use Kadupul\Graphing\Infrastructure\Legacy\LegacyTemplateWorker;
use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;

// The answer checks the template editor gateways share.

const REVISION = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

test('a selection keeps only the verified columns in the order asked', function (): void {
    $rows = [
        ['id' => 3, 'name' => 'Third', 'graphs' => 0, 'revision' => REVISION, 'extra' => 'dropped'],
        ['id' => 7, 'name' => '', 'graphs' => 12, 'revision' => REVISION],
    ];

    expect(LegacyTemplateWorker::selected(['templates' => $rows], [3, 7], 'unverified'))->toBe([
        ['id' => 3, 'name' => 'Third', 'graphs' => 0, 'revision' => REVISION],
        ['id' => 7, 'name' => '', 'graphs' => 12, 'revision' => REVISION],
    ]);
});

test('a selection that does not match the ids is refused with the callers message', function (array $result): void {
    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Templates could not be verified.');

    LegacyTemplateWorker::selected($result, [3], 'Templates could not be verified.');
})->with('unverified selections');

dataset('unverified selections', function (): iterable {
    $row = ['id' => 3, 'name' => 'Third', 'graphs' => 1, 'revision' => REVISION];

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
    yield 'a revision with a trailing newline' => [['templates' => [['revision' => REVISION . "\n"] + $row]]];
});

test('a change attempt is recorded once and neither a bad event nor a failing trail surfaces', function (): void {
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
    expect($trail->events)->toHaveCount(1)
        ->and([
            $trail->events[0]->correlationId, $trail->events[0]->actorId, $trail->events[0]->action, $trail->events[0]->targetType,
            $trail->events[0]->targetId, $trail->events[0]->decision, $trail->events[0]->outcome,
        ])->toBe([$nonce, 1, 'graph-template.delete', 'graph-template', '3', AuditEvent::DENIED, AuditEvent::DENIED]);

    // An event the contract refuses to build is dropped, as it was when each gateway built it.
    LegacyTemplateWorker::audit($trail, 'not-a-nonce', 1, 'graph-template.delete', 'graph-template', '3', AuditEvent::ALLOWED, AuditEvent::SUCCEEDED);
    expect($trail->events)->toHaveCount(1);

    $failing = new class implements AuditTrail {
        public int $calls = 0;

        public function record(AuditEvent $event): void
        {
            ++$this->calls;
            throw new \RuntimeException('audit store is down');
        }
    };
    LegacyTemplateWorker::audit($failing, $nonce, 1, 'graph-template.delete', 'graph-template', '3', AuditEvent::ALLOWED, AuditEvent::FAILED);
    expect($failing->calls)->toBe(1);
});
