<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DbalSettingsAccess;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\Platform\Application\Port\RrdCheckAccess;
use Kadupul\Platform\Application\Query\RrdCheckAccessDenied;
use Kadupul\Platform\Application\Query\SettingsAccessDenied;
use Kadupul\Platform\Infrastructure\Persistence\DbalSettingsAccess;

// Settings reuse the reviewed realm 15 policy of the RRD check. A refusal
// keeps its kind, so the controller still answers 401 or 403 as that policy decided.

test('the configuration policy decides settings access', function (): void {
    $actor = new Actor(7, 'admin');
    expect((new DbalSettingsAccess(policy(static fn(): Actor => $actor)))->authorize())->toBe($actor);

    foreach ([true, false] as $unauthenticated) {
        expect(fn() => (new DbalSettingsAccess(policy(static fn(): Actor => throw new RrdCheckAccessDenied($unauthenticated))))->authorize())->toThrow(function (SettingsAccessDenied $error) use (&$unauthenticated): void {
            expect($error->unauthenticated)->toBe($unauthenticated);
        }, message: 'A refused actor was admitted.');
    }
});

test('other policy failures are not turned into a refusal', function (): void {
    $this->expectException(\LogicException::class);
    (new DbalSettingsAccess(policy(static fn(): Actor => throw new \LogicException('database unavailable'))))->authorize();
});

/** @param \Closure(): Actor $authorize */
function policy(\Closure $authorize): RrdCheckAccess
{
    return new class ($authorize) implements RrdCheckAccess {
        /** @param \Closure(): Actor $authorize */
        public function __construct(private \Closure $authorize) {}

        public function authorize(): Actor
        {
            return ($this->authorize)();
        }

        public function assertCurrent(int $actorId): void
        {
            throw new \LogicException('Settings never recheck through this port.');
        }
    };
}
