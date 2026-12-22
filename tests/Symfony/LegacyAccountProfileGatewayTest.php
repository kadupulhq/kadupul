<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyAccountProfileGateway;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyIdentityWorker;
use Kadupul\IdentityAccess\Infrastructure\Legacy\ReadOnlyDatabaseSessionHandler;
use Kadupul\IdentityAccess\Infrastructure\Legacy\SharedSession;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;

final class LegacyAccountProfileGatewayTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, bool, bool, string}> worker result, ok, revoked, outcome */
    public static function logouts(): iterable
    {
        yield 'revoked' => [['status' => 'ok', 'revoked' => true], true, true, AuditEvent::SUCCEEDED];
        yield 'not revoked' => [['status' => 'ok', 'revoked' => false], true, false, AuditEvent::FAILED];
        yield 'worker failure' => [['status' => 'failed'], false, false, AuditEvent::FAILED];
    }

    /** @param array<string, mixed> $result */
    #[DataProvider('logouts')]
    public function testEveryLogoutEverywhereIsAudited(array $result, bool $ok, bool $revoked, string $outcome): void
    {
        $runner = $this->createStub(LegacyWorkerRunner::class);
        $runner->method('run')->willReturn(['output' => '', 'errors' => '', 'ok' => $ok, 'result' => $result]);
        $events = [];
        $audit = $this->createStub(AuditTrail::class);
        $audit->method('record')->willReturnCallback(static function (AuditEvent $event) use (&$events): void {
            $events[] = [$event->actorId, $event->action, $event->targetId, $event->decision, $event->outcome];
        });
        $database = $this->createStub(DatabaseConnection::class);
        $requests = new RequestStack();
        $session = new SharedSession($requests, $this->createStub(LegacyConfiguration::class), new ReadOnlyDatabaseSessionHandler($database), $database);
        $gateway = new LegacyAccountProfileGateway(new LegacyIdentityWorker($runner, $audit, $session, $requests), $session);

        self::assertSame($revoked, $gateway->logoutEverywhere(19));
        self::assertSame([[19, 'account_profile.logout_everywhere', '19', AuditEvent::ALLOWED, $outcome]], $events);
    }
}
