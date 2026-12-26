<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Extensions\SecurityPluginManagementAccess;

use Kadupul\Extensions\Application\Query\PluginManagementAccessDenied;
use Kadupul\Extensions\Infrastructure\Symfony\SecurityPluginManagementAccess;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

// Plugin Management admits only a console actor holding realms 8 and 101.

test('an ended session is unauthenticated before any voter is asked', function (): void {
    $asked = [];
    expect(fn() => access(null, [8, 101], $asked)->authorize())->toThrow(function (PluginManagementAccessDenied $denied): void {
        expect($denied->unauthenticated)->toBeTrue();
    }, message: 'Admitted a request without a console actor.');
    expect($asked)->toBe([]);
});

test('both realms are required', function (): void {
    $actor = new Actor(42, 'admin');
    foreach ([[], [8], [101]] as $granted) {
        $asked = [];
        expect(fn() => access($actor, $granted, $asked)->authorize())->toThrow(function (PluginManagementAccessDenied $denied): void {
            expect($denied->unauthenticated)->toBeFalse();
        }, message: 'Admitted realms ' . json_encode($granted));
    }
    $asked = [];
    expect(access($actor, [8, 101], $asked)->authorize())->toBe($actor)
        ->and($asked)->toBe(['KADUPUL_REALM_8', 'KADUPUL_REALM_101']);
});

/**
 * @param list<int> $granted
 * @param list<mixed> $asked
 */
function access(?Actor $actor, array $granted, array &$asked): SecurityPluginManagementAccess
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
