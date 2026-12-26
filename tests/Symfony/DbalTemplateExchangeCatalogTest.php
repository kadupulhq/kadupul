<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DbalTemplateExchangeCatalog;

use Doctrine\DBAL\DriverManager;
use Kadupul\Platform\Domain\TemplateExchange\ExportType;
use Kadupul\Platform\Infrastructure\Persistence\DbalTemplateExchangeCatalog;

// The choices the template export and import forms offer, read as templates_export.php and templates_import.php read them.

beforeEach(function (): void {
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
});

test('each export kind lists its own table by name', function (): void {
    // Two templates with one name both stay choosable, each under its own ID.
    $devices = $this->catalog->exportItems(ExportType::DeviceTemplate);
    expect($devices)->toEqual([2 => 'Cisco Router', 9 => 'Cisco Router', 5 => 'Net-SNMP Device'])
        ->and(array_key_last($devices))->toBe(5, 'The list is ordered by name')
        ->and($this->catalog->exportItems(ExportType::GraphTemplate))->toBe([3 => 'Interface - Traffic'])
        ->and($this->catalog->exportItems(ExportType::DataTemplate))->toBe([1 => 'Host MIB - CPU', 4 => 'Interface - Traffic'])
        ->and($this->catalog->exportItems(ExportType::DataQuery))->toBe([6 => 'SNMP - Interface Statistics']);

    $this->database->executeStatement('DELETE FROM snmp_query');
    expect($this->catalog->exportItems(ExportType::DataQuery))->toBe([]);
});

test('profiles are listed by name and the default is the marked one', function (): void {
    expect($this->catalog->dataSourceProfiles())->toBe([])
        ->and($this->catalog->defaultProfile())->toBeNull('No profile exists to default to');

    $this->database->executeStatement("INSERT INTO data_source_profiles VALUES (4, 'System Default', ''), (7, 'High Collection Rate', '')");
    expect($this->catalog->dataSourceProfiles())->toBe([7 => 'High Collection Rate', 4 => 'System Default'])
        ->and($this->catalog->defaultProfile())->toBe(4, 'Without a marked default the first profile is used');

    $this->database->executeStatement("UPDATE data_source_profiles SET `default` = 'on' WHERE id = 7");
    expect($this->catalog->defaultProfile())->toBe(7);
});

test('graph defaults fall back when nothing is configured', function (): void {
    expect($this->catalog->graphDefaults())->toBe(['image_format' => 1, 'graph_width' => 700, 'graph_height' => 200]);
});

dataset('configured defaults', function (): iterable {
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
});

test('graph defaults come from settings when they are usable', function (array $settings, array $expected): void {
    foreach ($settings as $name => $value) {
        $this->database->insert('settings', ['name' => $name, 'value' => $value]);
    }

    expect($this->catalog->graphDefaults())->toBe($expected);
})->with('configured defaults');

test('values the driver returns as other types are normalised', function (): void {
    // SQLite keeps a value's own type in an untyped column, as a driver with native types would return it.
    $this->database->executeStatement('CREATE TABLE loose (id, name)');
    $this->database->executeStatement("INSERT INTO loose VALUES ('12', 34), (NULL, NULL)");
    $this->database->executeStatement('DROP TABLE snmp_query');
    $this->database->executeStatement('ALTER TABLE loose RENAME TO snmp_query');

    // A numeric string is its integer and an integer name its text; an absent ID is 0 and an absent name empty.
    expect($this->catalog->exportItems(ExportType::DataQuery))->toBe([0 => '', 12 => '34']);
});
