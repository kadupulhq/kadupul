<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

namespace Kadupul\Tests;

use Kadupul\Inventory\Infrastructure\Legacy\ConfirmedRows;
use Kadupul\Inventory\Infrastructure\Legacy\DeviceWriteAuthorization;
use Kadupul\Inventory\Infrastructure\Legacy\LegacyDeviceCollectorAssignments;
use Kadupul\Inventory\Infrastructure\Legacy\LegacyDeviceTemplateAssignments;
use Kadupul\Inventory\Infrastructure\Legacy\LegacyDeviceVisibility;
use Kadupul\Platform\Contract\DatabaseConnection;
use PHPUnit\Framework\TestCase;

/** A connection in silent mode answers false where it would otherwise throw. */
final class DeviceUnreadableResultTest extends TestCase
{
    public function testAFetchedValueThatIsNotARowIsRefused(): void
    {
        self::assertSame([['id' => 1]], ConfirmedRows::confirm([['id' => 1]], 'Read could not be confirmed.'));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Read could not be confirmed.');
        ConfirmedRows::confirm([['id' => 1], false], 'Read could not be confirmed.');
    }

    public function testUnreadableGrantsDoNotAllowTheWrite(): void
    {
        $pdo = $this->createMock(\PDO::class);
        $pdo->method('query')->willReturn(false);
        $pdo->expects(self::never())->method('prepare');

        self::assertFalse((new DeviceWriteAuthorization())->allows($pdo, 7));
    }

    public function testUnreadableChoiceListsAreEmpty(): void
    {
        $pdo = $this->createMock(\PDO::class);
        $pdo->method('query')->willReturn(false);
        $database = $this->database($pdo);
        $visibility = new LegacyDeviceVisibility($database);

        self::assertSame([], (new LegacyDeviceCollectorAssignments($database, $visibility, __DIR__))->collectors());
        self::assertSame([], (new LegacyDeviceTemplateAssignments($database, $visibility, __DIR__))->templates());
    }

    public function testUnreadableExceptionsNeverWidenAWriteCondition(): void
    {
        $mode = $this->createMock(\PDOStatement::class);
        $mode->method('fetchColumn')->willReturn('1');
        $policy = $this->createMock(\PDOStatement::class);
        $policy->method('execute')->willReturn(true);
        $policy->method('fetchAll')->willReturn([['id' => 7, 'kind' => 'user', 'policy_graphs' => 1, 'policy_hosts' => 1, 'policy_graph_templates' => 1]]);
        $pdo = $this->createMock(\PDO::class);
        $pdo->method('inTransaction')->willReturn(true);
        $pdo->method('query')->willReturnCallback(static fn(string $sql): \PDOStatement|false => str_contains($sql, 'graph_auth_method') ? $mode : false);
        $pdo->method('prepare')->willReturn($policy);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Visibility exceptions unavailable.');
        (new LegacyDeviceVisibility($this->database($pdo)))->predicate(7, true);
    }

    private function database(\PDO $pdo): DatabaseConnection
    {
        $database = $this->createMock(DatabaseConnection::class);
        $database->method('get')->willReturn($pdo);

        return $database;
    }
}
