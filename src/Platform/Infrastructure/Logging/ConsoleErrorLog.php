<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Platform\Infrastructure\Logging;

use Psr\Log\LoggerInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleErrorEvent;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Replaces Symfony's console.error_listener, which logs the whole command line
 * and the exception message. Option and argument values can carry passwords
 * or keys, so only the command name, the exception class and its location are
 * logged.
 */
final readonly class ConsoleErrorLog implements EventSubscriberInterface
{
    public function __construct(private LoggerInterface $logger) {}

    public function onConsoleError(ConsoleErrorEvent $event): void
    {
        $this->logger->critical('Error thrown while running command "{command}".', [
            'command' => $event->getCommand()?->getName() ?? 'unknown',
            'exception' => $event->getError(),
        ]);
    }

    public function onConsoleTerminate(ConsoleTerminateEvent $event): void
    {
        if ($event->getExitCode() !== 0) {
            $this->logger->debug('Command "{command}" exited with code {code}.', [
                'command' => $event->getCommand()?->getName() ?? 'unknown',
                'code' => $event->getExitCode(),
            ]);
        }
    }

    /** The priority Symfony's listener uses, after other listeners have handled the error. */
    #[\Override]
    public static function getSubscribedEvents(): array
    {
        return [
            ConsoleEvents::ERROR => ['onConsoleError', -128],
            ConsoleEvents::TERMINATE => ['onConsoleTerminate', -128],
        ];
    }
}
