<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony\Security;

use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * One minimum duration for a complete local login attempt, whatever its
 * outcome or stored hash cost, as auth_local_login_timing_floor() applied it.
 *
 * The authenticator starts the clock before the passport is checked; the
 * response is held after every other login listener has run, so rate
 * limiting, lockout, unknown users, the password check and a rehash all fall
 * inside the floor.
 */
final readonly class LoginTimingFloor implements EventSubscriberInterface
{
    private const string STARTED_ATTRIBUTE = '_kadupul_login_started';
    private const int DEFAULT_MS = 1000;
    private const int MAX_MS = 60000;

    public function __construct(private LegacyConfiguration $configuration) {}

    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            LoginSuccessEvent::class => ['onLogin', -2048],
            LoginFailureEvent::class => ['onLogin', -2048],
            // An error other than an authentication failure, such as a lost
            // database, must not answer faster than a refusal. Before
            // ErrorListener (-128), which sets the response and stops propagation.
            KernelEvents::EXCEPTION => ['onLogin', -64],
        ];
    }

    public function onLogin(LoginSuccessEvent|LoginFailureEvent|ExceptionEvent $event): void
    {
        $this->hold($event->getRequest());
    }

    public function start(Request $request): void
    {
        $request->attributes->set(self::STARTED_ATTRIBUTE, hrtime(true));
    }

    public function hold(Request $request): void
    {
        $started = $request->attributes->get(self::STARTED_ATTRIBUTE);
        if (!is_int($started)) {
            return;
        }
        $request->attributes->remove(self::STARTED_ATTRIBUTE);

        $deadline = $started + $this->floorMilliseconds() * 1000000;
        while (($remaining = $deadline - hrtime(true)) > 0) {
            time_nanosleep(intdiv($remaining, 1000000000), $remaining % 1000000000);
        }
    }

    /** Packagers may raise the floor for slower servers; it never drops below 1000 ms. */
    public function floorMilliseconds(): int
    {
        $configured = filter_var(
            $this->configuration->values()['auth_login_timing_floor_ms'] ?? self::DEFAULT_MS,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => self::DEFAULT_MS, 'max_range' => self::MAX_MS]],
        );

        return $configured === false ? self::DEFAULT_MS : $configured;
    }
}
