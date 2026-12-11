<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\Graphing\Application\Port\DataSourceProfileAccess;
use Kadupul\Graphing\Application\Query\DataSourceProfileAccessDenied;
use Kadupul\Graphing\Contract\ProfileReadDenied;
use Kadupul\Graphing\Infrastructure\Persistence\DbalProfileReadAccess;
use Kadupul\IdentityAccess\Contract\Actor;
use PHPUnit\Framework\TestCase;

final class ProfileReadAccessTest extends TestCase
{
    public function testAdmittedProfilePolicyIsDelegatedWithoutWriteChecks(): void
    {
        $policy = $this->createMock(DataSourceProfileAccess::class);
        $policy->expects(self::once())->method('authorize')->willReturn(new Actor(42, 'operator'));
        $policy->expects(self::never())->method('assertCurrent');
        self::assertNull((new DbalProfileReadAccess($policy))->authorize());
    }

    public function testDenialsPreserveTheAuthenticationOutcome(): void
    {
        foreach ([false, true] as $anonymous) {
            $policy = $this->createMock(DataSourceProfileAccess::class);
            $policy->method('authorize')->willThrowException(new DataSourceProfileAccessDenied($anonymous));
            try {
                (new DbalProfileReadAccess($policy))->authorize();
                self::fail('Profile denial was swallowed');
            } catch (ProfileReadDenied $error) {
                self::assertSame($anonymous, $error->unauthenticated);
            }
        }
    }

    public function testBackendFailureIsNotConvertedToAnAccessDecision(): void
    {
        $policy = $this->createMock(DataSourceProfileAccess::class);
        $failure = new \RuntimeException('unavailable');
        $policy->method('authorize')->willThrowException($failure);
        try {
            (new DbalProfileReadAccess($policy))->authorize();
            self::fail('Backend failure was swallowed');
        } catch (\RuntimeException $error) {
            self::assertSame($failure, $error);
        }
    }
}
