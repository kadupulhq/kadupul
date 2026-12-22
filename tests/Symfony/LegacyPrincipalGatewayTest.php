<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Domain\EditRejected;
use Kadupul\IdentityAccess\Domain\SelectionPartlyChanged;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyIdentityWorker;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyUserAdminGateway;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyUserGroupGateway;
use Kadupul\IdentityAccess\Infrastructure\Legacy\ReadOnlyDatabaseSessionHandler;
use Kadupul\IdentityAccess\Infrastructure\Legacy\SharedSession;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\RequestStack;

final class LegacyPrincipalGatewayTest extends TestCase
{
    private const array REVISIONS = [7 => 'a', 42 => 'b', 43 => 'c'];

    /** @var array<string, mixed> */
    private array $answer = ['status' => 'ok'];
    /** @var list<array{string, string, string}> action, target, outcome */
    private array $events = [];

    /** Each record of a selection has its own audit event, and a skipped one is denied. */
    public function testABulkActionIsAuditedForEveryRecord(): void
    {
        $skipped = [['id' => 7, 'name' => 'operator', 'message' => 'You are not allowed to disable the current login account.']];
        $this->answer = ['status' => 'ok', 'skipped' => $skipped];
        self::assertSame($skipped, new LegacyUserAdminGateway($this->worker())->apply(7, 'disable', self::REVISIONS));
        self::assertSame([
            ['user_admin.disable', '7', AuditEvent::DENIED],
            ['user_admin.disable', '42', AuditEvent::SUCCEEDED],
            ['user_admin.disable', '43', AuditEvent::SUCCEEDED],
        ], $this->events);

        $this->events = [];
        $this->answer = ['status' => 'ok'];
        new LegacyUserGroupGateway($this->worker())->apply(7, 'delete', [5 => 'a', 6 => 'b']);
        self::assertSame([['user_group.delete', '5', AuditEvent::SUCCEEDED], ['user_group.delete', '6', AuditEvent::SUCCEEDED]], $this->events);
    }

    public function testABulkActionThatDoesNotSucceedIsAuditedForEveryRecord(): void
    {
        foreach (['rejected' => [EditRejected::class, AuditEvent::DENIED], 'failed' => [\RuntimeException::class, AuditEvent::FAILED]] as $status => [$error, $outcome]) {
            $this->events = [];
            $this->answer = ['status' => $status];
            try {
                new LegacyUserAdminGateway($this->worker())->apply(7, 'batch-copy', self::REVISIONS);
                self::fail($status . ' was accepted.');
            } catch (\Throwable $caught) {
                self::assertInstanceOf($error, $caught);
            }
            self::assertSame([['user_admin.batch_copy', '7', $outcome], ['user_admin.batch_copy', '42', $outcome], ['user_admin.batch_copy', '43', $outcome]], $this->events);
        }
    }

    /** The records changed before a bulk action stopped are not audited as failed, and the page can name them. */
    public function testAStoppedBulkActionIsAuditedByWhatItDid(): void
    {
        $skipped = [['id' => 7, 'name' => 'operator', 'message' => 'You are not allowed to delete the current login account.']];
        foreach (['failed' => [\RuntimeException::class, AuditEvent::FAILED], 'rejected' => [EditRejected::class, AuditEvent::DENIED]] as $status => [$reason, $outcome]) {
            $this->events = [];
            $this->answer = ['status' => $status, 'changed' => [42], 'skipped' => $skipped];
            try {
                new LegacyUserAdminGateway($this->worker())->apply(7, 'delete', self::REVISIONS);
                self::fail($status . ' was accepted.');
            } catch (SelectionPartlyChanged $stopped) {
                self::assertSame([[42], $skipped], [$stopped->changed, $stopped->skipped]);
                self::assertInstanceOf($reason, $stopped->reason);
            }
            self::assertSame([['user_admin.delete', '7', AuditEvent::DENIED], ['user_admin.delete', '42', AuditEvent::SUCCEEDED], ['user_admin.delete', '43', $outcome]], $this->events);
        }

        $this->events = [];
        $this->answer = ['status' => 'failed', 'changed' => [5], 'skipped' => []];
        try {
            new LegacyUserGroupGateway($this->worker())->apply(7, 'disable', [5 => 'a', 6 => 'b']);
            self::fail('A stopped action was accepted.');
        } catch (SelectionPartlyChanged) {
        }
        self::assertSame([['user_group.disable', '5', AuditEvent::SUCCEEDED], ['user_group.disable', '6', AuditEvent::FAILED]], $this->events);
    }

    private function worker(): LegacyIdentityWorker
    {
        $runner = $this->createStub(LegacyWorkerRunner::class);
        $runner->method('run')->willReturn(['output' => '', 'errors' => '', 'ok' => $this->answer['status'] === 'ok', 'result' => $this->answer]);
        $audit = $this->createStub(AuditTrail::class);
        $audit->method('record')->willReturnCallback(function (AuditEvent $event): void {
            $this->events[] = [$event->action, $event->targetId, $event->outcome];
        });
        $database = $this->createStub(DatabaseConnection::class);
        $requests = new RequestStack();

        return new LegacyIdentityWorker($runner, $audit, new SharedSession($requests, $this->createStub(LegacyConfiguration::class), new ReadOnlyDatabaseSessionHandler($database), $database), $requests);
    }
}
