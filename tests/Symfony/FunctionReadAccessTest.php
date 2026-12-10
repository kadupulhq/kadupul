<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\GraphDefinition\Application\Port\CdefAccess;
use Kadupul\GraphDefinition\Application\Query\CdefAccessDenied;
use Kadupul\GraphDefinition\Contract\FunctionReadDenied;
use Kadupul\GraphDefinition\Infrastructure\Persistence\DbalFunctionReadAccess;
use Kadupul\IdentityAccess\Contract\Actor;
use PHPUnit\Framework\TestCase;

final class FunctionReadAccessTest extends TestCase
{
    public function testAdmittedFunctionPolicyIsDelegatedWithoutWriteChecks(): void
    {
        $policy = $this->createMock(CdefAccess::class);
        $policy->expects(self::once())->method('authorize')->willReturn(new Actor(42, 'operator'));
        $policy->expects(self::never())->method('assertCurrent');
        self::assertNull((new DbalFunctionReadAccess($policy))->authorize());
    }

    public function testDenialsPreserveTheAuthenticationOutcome(): void
    {
        foreach ([false, true] as $anonymous) {
            $policy = $this->createMock(CdefAccess::class);
            $policy->method('authorize')->willThrowException(new CdefAccessDenied($anonymous));
            try {
                (new DbalFunctionReadAccess($policy))->authorize();
                self::fail('Function denial was swallowed');
            } catch (FunctionReadDenied $error) {
                self::assertSame($anonymous, $error->unauthenticated);
            }
        }
    }

    public function testBackendFailureIsNotConvertedToAnAccessDecision(): void
    {
        $policy = $this->createMock(CdefAccess::class);
        $failure = new \RuntimeException('unavailable');
        $policy->method('authorize')->willThrowException($failure);
        try {
            (new DbalFunctionReadAccess($policy))->authorize();
            self::fail('Backend failure was swallowed');
        } catch (\RuntimeException $error) {
            self::assertSame($failure, $error);
        }
    }
}
