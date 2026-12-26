<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\IdentityAccess\Contract\AuditEvent;
use Kadupul\Platform\Application\Command\InstallationAccessDenied;
use Kadupul\Platform\Application\Command\WidenIdColumns;
use Kadupul\Platform\Application\Port\ColumnCatalog;
use Kadupul\Platform\Application\Port\ColumnWidening;
use Kadupul\Platform\Application\Port\DatabaseTarget;
use Kadupul\Platform\Application\ReadModel\WideningEvent;
use Kadupul\Platform\Domain\Schema\ColumnDefinition;
use Kadupul\Platform\Domain\Schema\IdColumns;
use Kadupul\Tests\Fixtures\MaintenanceOperator;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

abstract class WidenIdColumnsFixture extends TestCase
{
    use MaintenanceOperator;

    /** @var list<string> statements widen() received */
    protected array $sent = [];

    /**
     * Every named column already int(10) unsigned; rrdcheck keeps its mediumint,
     * as cacti.sql has it. Public: WidenIdColumnsCommandTest starts from it too.
     *
     * @return array<string, list<ColumnDefinition>>
     */
    public static function freshSchema(): array
    {
        $schema = [];
        foreach (IdColumns::KNOWN as $table => $columns) {
            $schema[$table] = array_map(
                static fn(string $column): ColumnDefinition => new ColumnDefinition($column, 'int(10) unsigned', false, $column === 'id' ? null : '0', $column === 'id' ? 'auto_increment' : ''),
                $columns,
            );
        }
        $schema['rrdcheck'] = [new ColumnDefinition('local_data_id', 'mediumint(8) unsigned', false, null, '')];

        return $schema;
    }

    protected static function narrow(string $name, ?string $default = '0'): ColumnDefinition
    {
        return new ColumnDefinition($name, 'mediumint(8) unsigned', false, $default, '');
    }

    /** @param array<string, list<ColumnDefinition>> $schema */
    protected function widening(array $schema, bool $ok = true, DatabaseTarget $expected = DatabaseTarget::Local): ColumnWidening&MockObject
    {
        $widening = $this->createMock(ColumnWidening::class);
        // One read of the schema per run: the decisions all come from it.
        $widening->expects(self::once())->method('catalog')->willReturnCallback(static function (DatabaseTarget $target) use ($schema, $expected): ColumnCatalog {
            self::assertSame($expected, $target);

            return new ColumnCatalog($schema);
        });
        $name = static fn(string $table, array $changes): string => $table . ':' . implode(',', array_map(static fn(ColumnDefinition $c): string => $c->name, $changes));
        $widening->method('statement')->willReturnCallback(static fn(DatabaseTarget $target, string $table, array $changes): string => $name($table, $changes));
        $widening->method('widen')->willReturnCallback(function (DatabaseTarget $target, string $table, array $changes) use ($name, $ok, $expected): bool {
            self::assertSame($expected, $target);
            $this->sent[] = $name($table, $changes);

            return $ok;
        });

        return $widening;
    }

    protected function widen(ColumnWidening $widening, bool $collector = false, bool $upgrade = true): WidenIdColumns
    {
        return new WidenIdColumns($this->maintenanceTarget($collector, $upgrade), $widening, $this->recordingAudit());
    }

    /**
     * @param list<array{table: string, column: ?string, event: WideningEvent, statement: ?string}> $steps
     * @return list<string>
     */
    protected static function trace(array $steps): array
    {
        return array_map(static fn(array $s): string => $s['table'] . '.' . ($s['column'] ?? '*') . '=' . $s['event']->value, $steps);
    }
}
