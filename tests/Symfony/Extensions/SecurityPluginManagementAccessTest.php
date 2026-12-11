<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Extensions;

use Kadupul\Extensions\Application\Query\PluginManagementAccessDenied;
use Kadupul\Extensions\Infrastructure\Symfony\SecurityPluginManagementAccess;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/** Plugin Management admits only a console actor holding realms 8 and 101. */
final class SecurityPluginManagementAccessTest extends TestCase
{
    public function testAnEndedSessionIsUnauthenticatedBeforeAnyVoterIsAsked(): void
    {
        $asked = [];
        try {
            self::access(null, [8, 101], $asked)->authorize();
            self::fail('Admitted a request without a console actor.');
        } catch (PluginManagementAccessDenied $denied) {
            self::assertTrue($denied->unauthenticated);
        }
        self::assertSame([], $asked);
    }

    public function testBothRealmsAreRequired(): void
    {
        $actor = new Actor(42, 'admin');
        foreach ([[], [8], [101]] as $granted) {
            $asked = [];
            try {
                self::access($actor, $granted, $asked)->authorize();
                self::fail('Admitted realms ' . json_encode($granted));
            } catch (PluginManagementAccessDenied $denied) {
                self::assertFalse($denied->unauthenticated);
            }
        }
        $asked = [];
        self::assertSame($actor, self::access($actor, [8, 101], $asked)->authorize());
        self::assertSame(['KADUPUL_REALM_8', 'KADUPUL_REALM_101'], $asked);
    }

    /**
     * @param list<int> $granted
     * @param list<mixed> $asked
     */
    private static function access(?Actor $actor, array $granted, array &$asked): SecurityPluginManagementAccess
    {
        $console = new class ($actor) implements ConsoleAccess {
            public function __construct(private ?Actor $actor) {}

            public function consoleActor(): ?Actor
            {
                return $this->actor;
            }

            public function canManageDevices(Actor $actor): bool
            {
                return false;
            }
        };
        $authorization = new class ($granted, $asked) implements AuthorizationCheckerInterface {
            /**
             * @param list<int> $granted
             * @param list<mixed> $asked
             */
            public function __construct(private array $granted, private array &$asked) {}

            public function isGranted(mixed $attribute, mixed $subject = null, ?\Symfony\Component\Security\Core\Authorization\AccessDecision $accessDecision = null): bool
            {
                $this->asked[] = $attribute;

                return in_array($attribute, array_map(static fn(int $realm): string => 'KADUPUL_REALM_' . $realm, $this->granted), true);
            }
        };

        return new SecurityPluginManagementAccess($console, $authorization);
    }
}
