<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\Platform\Application\Port\RrdCheckAccess;
use Kadupul\Platform\Application\Query\RrdCheckAccessDenied;
use Kadupul\Platform\Application\Query\SettingsAccessDenied;
use Kadupul\Platform\Infrastructure\Persistence\DbalSettingsAccess;
use PHPUnit\Framework\TestCase;

/**
 * Settings reuse the reviewed realm 15 policy of the RRD check. A refusal
 * keeps its kind, so the controller still answers 401 or 403 as that policy decided.
 */
final class DbalSettingsAccessTest extends TestCase
{
    public function testTheConfigurationPolicyDecidesSettingsAccess(): void
    {
        $actor = new Actor(7, 'admin');
        self::assertSame($actor, (new DbalSettingsAccess(self::policy(static fn(): Actor => $actor)))->authorize());

        foreach ([true, false] as $unauthenticated) {
            try {
                (new DbalSettingsAccess(self::policy(static fn(): Actor => throw new RrdCheckAccessDenied($unauthenticated))))->authorize();
                self::fail('A refused actor was admitted.');
            } catch (SettingsAccessDenied $error) {
                self::assertSame($unauthenticated, $error->unauthenticated);
            }
        }
    }

    public function testOtherPolicyFailuresAreNotTurnedIntoARefusal(): void
    {
        $this->expectException(\LogicException::class);
        (new DbalSettingsAccess(self::policy(static fn(): Actor => throw new \LogicException('database unavailable'))))->authorize();
    }

    /** @param \Closure(): Actor $authorize */
    private static function policy(\Closure $authorize): RrdCheckAccess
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
}
