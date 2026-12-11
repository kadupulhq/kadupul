<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Kadupul\Platform\Domain\TemplateExchange\ExportType;
use Kadupul\Platform\Infrastructure\Persistence\DbalTemplateExchangeCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The choices the template export and import forms offer, read as templates_export.php and templates_import.php read them. */
final class DbalTemplateExchangeCatalogTest extends TestCase
{
    private Connection $database;
    private DbalTemplateExchangeCatalog $catalog;

    protected function setUp(): void
    {
        $this->database = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach ([
            'CREATE TABLE host_template (id INTEGER PRIMARY KEY, name TEXT)',
            'CREATE TABLE graph_templates (id INTEGER PRIMARY KEY, name TEXT)',
            'CREATE TABLE data_template (id INTEGER PRIMARY KEY, name TEXT)',
            'CREATE TABLE snmp_query (id INTEGER PRIMARY KEY, name TEXT)',
            'CREATE TABLE data_source_profiles (id INTEGER PRIMARY KEY, name TEXT, `default` TEXT)',
            'CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)',
            "INSERT INTO host_template VALUES (5, 'Net-SNMP Device'), (2, 'Cisco Router'), (9, 'Cisco Router')",
            "INSERT INTO graph_templates VALUES (3, 'Interface - Traffic')",
            "INSERT INTO data_template VALUES (4, 'Interface - Traffic'), (1, 'Host MIB - CPU')",
            "INSERT INTO snmp_query VALUES (6, 'SNMP - Interface Statistics')",
        ] as $statement) {
            $this->database->executeStatement($statement);
        }
        $this->catalog = new DbalTemplateExchangeCatalog($this->database);
    }

    public function testEachExportKindListsItsOwnTableByName(): void
    {
        // Two templates with one name both stay choosable, each under its own ID.
        $devices = $this->catalog->exportItems(ExportType::DeviceTemplate);
        self::assertEquals([2 => 'Cisco Router', 9 => 'Cisco Router', 5 => 'Net-SNMP Device'], $devices);
        self::assertSame(5, array_key_last($devices), 'The list is ordered by name');
        self::assertSame([3 => 'Interface - Traffic'], $this->catalog->exportItems(ExportType::GraphTemplate));
        self::assertSame([1 => 'Host MIB - CPU', 4 => 'Interface - Traffic'], $this->catalog->exportItems(ExportType::DataTemplate));
        self::assertSame([6 => 'SNMP - Interface Statistics'], $this->catalog->exportItems(ExportType::DataQuery));

        $this->database->executeStatement('DELETE FROM snmp_query');
        self::assertSame([], $this->catalog->exportItems(ExportType::DataQuery));
    }

    public function testProfilesAreListedByNameAndTheDefaultIsTheMarkedOne(): void
    {
        self::assertSame([], $this->catalog->dataSourceProfiles());
        self::assertNull($this->catalog->defaultProfile(), 'No profile exists to default to');

        $this->database->executeStatement("INSERT INTO data_source_profiles VALUES (4, 'System Default', ''), (7, 'High Collection Rate', '')");
        self::assertSame([7 => 'High Collection Rate', 4 => 'System Default'], $this->catalog->dataSourceProfiles());
        self::assertSame(4, $this->catalog->defaultProfile(), 'Without a marked default the first profile is used');

        $this->database->executeStatement("UPDATE data_source_profiles SET `default` = 'on' WHERE id = 7");
        self::assertSame(7, $this->catalog->defaultProfile());
    }

    public function testGraphDefaultsFallBackWhenNothingIsConfigured(): void
    {
        self::assertSame(['image_format' => 1, 'graph_width' => 700, 'graph_height' => 200], $this->catalog->graphDefaults());
    }

    /** @return iterable<string, array{array<string, string>, array{image_format: int, graph_width: int, graph_height: int}}> */
    public static function configuredDefaults(): iterable
    {
        yield 'configured values' => [
            ['default_image_format' => '3', 'default_graph_width' => '900', 'default_graph_height' => '120', 'default_graphs_new_dropdown' => '5'],
            ['image_format' => 3, 'graph_width' => 900, 'graph_height' => 120],
        ];
        yield 'a format the import no longer offers' => [['default_image_format' => '2'], ['image_format' => 1, 'graph_width' => 700, 'graph_height' => 200]];
        yield 'sizes out of range' => [
            ['default_graph_width' => '0', 'default_graph_height' => '100000'],
            ['image_format' => 1, 'graph_width' => 700, 'graph_height' => 200],
        ];
        yield 'values that are not integers' => [
            ['default_image_format' => 'svg', 'default_graph_width' => '7e2', 'default_graph_height' => ''],
            ['image_format' => 1, 'graph_width' => 700, 'graph_height' => 200],
        ];
        yield 'the largest size' => [['default_graph_width' => '99999', 'default_graph_height' => '1'], ['image_format' => 1, 'graph_width' => 99999, 'graph_height' => 1]];
    }

    /**
     * @param array<string, string> $settings
     * @param array{image_format: int, graph_width: int, graph_height: int} $expected
     */
    #[DataProvider('configuredDefaults')]
    public function testGraphDefaultsComeFromSettingsWhenTheyAreUsable(array $settings, array $expected): void
    {
        foreach ($settings as $name => $value) {
            $this->database->insert('settings', ['name' => $name, 'value' => $value]);
        }

        self::assertSame($expected, $this->catalog->graphDefaults());
    }

    public function testValuesTheDriverReturnsAsOtherTypesAreNormalised(): void
    {
        // SQLite keeps a value's own type in an untyped column, as a driver with native types would return it.
        $this->database->executeStatement('CREATE TABLE loose (id, name)');
        $this->database->executeStatement("INSERT INTO loose VALUES ('12', 34), (NULL, NULL)");
        $this->database->executeStatement('DROP TABLE snmp_query');
        $this->database->executeStatement('ALTER TABLE loose RENAME TO snmp_query');

        // A numeric string is its integer and an integer name its text; an absent ID is 0 and an absent name empty.
        self::assertSame([0 => '', 12 => '34'], $this->catalog->exportItems(ExportType::DataQuery));
    }
}
