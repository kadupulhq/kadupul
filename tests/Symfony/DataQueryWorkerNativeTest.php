<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Kadupul\DataInput\Domain\DataQuerySettings;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Runs the unchanged bin/legacy-data-query.php, with the real include/global.php
 * bootstrap and lib/ code, against a schema loaded from cacti.sql.
 */
require_once __DIR__ . '/DataQueryWorkerNativeFixture.php';

pest()->extend(DataQueryWorkerNativeFixture::class);

test('find returns the stored row revision and query input methods', function (): void {
    [$status, $answer] = $this->worker(9, 'find', 20, []);
    expect($status)->toBe(0);
    expect($answer['status'])->toBe('ok');
    $row = ['id' => 20, 'name' => 'Fixture <query>', 'description' => 'Stored', 'xml_path' => self::XML, 'data_input_id' => 2];
    expect($answer['result']['query'])->toBe($row);
    expect($answer['result']['revision'])->toBe(DataQuerySettings::revision($row));
    expect($answer['result']['xml'])->toBe('found');
    // Only Script Query, SNMP Query and Script Server Query methods, by name.
    expect(array_intersect_key($answer['result']['inputs'], ['2' => true, '90' => true]))->toBe(['90' => 'Fixture Script Query', '2' => 'Get SNMP Data (Indexed)']);
    self::assertArrayNotHasKey('1', $answer['result']['inputs']);
    expect($this->worker(9, 'find', 21, [])[1]['status'])->toBe('not_found');
});

test('a save changes the method of its templates and sources in one transaction', function (): void {
    $before = $this->crc();
    [$status, $answer] = $this->worker(9, 'save', 20, $this->payload(['name' => ' Renamed ', 'data_input_id' => 90]));
    expect($status)->toBe(0, json_encode($answer, JSON_THROW_ON_ERROR));
    expect($answer['result'])->toBe(['id' => 20, 'partial' => false]);
    expect(array_values($this->db->query('SELECT name, description, xml_path, data_input_id, hash FROM snmp_query WHERE id = 20')->fetch(\PDO::FETCH_ASSOC)))->toBe(['Renamed', 'Stored', self::XML, '90', 'e0000000000000000000000000000020']);
    expect($this->db->query('SELECT id, data_input_id FROM data_template_data WHERE id IN (300, 301, 310) ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR))->toBe(['300' => '90', '301' => '90', '310' => '2']);
    self::assertNotSame($before, $this->crc());
});

test('a failure after the push out leaves the primary unchanged', function (): void {
    $before = $this->state();
    // The replication checksum is the last write before the commit.
    $this->db->exec("CREATE TRIGGER fail_crc BEFORE INSERT ON settings FOR EACH ROW
        IF NEW.name = 'poller_replicate_snmp_query_crc' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected'; END IF");
    [$status, $answer] = $this->worker(9, 'save', 20, $this->payload(['name' => 'Renamed', 'data_input_id' => 90]));
    expect([$status, $answer['status']])->toBe([1, 'failed']);
    expect($this->state())->toBe($before);
});

test('refusals write nothing', function (): void {
    $before = $this->state();
    $cases = [
        'stale revision' => [9, $this->payload([], 'stale'), 'conflict'],
        'no Data Queries realm' => [10, $this->payload(), 'denied'],
        'unknown actor' => [77, $this->payload(), 'denied'],
        'XML file outside resource' => [9, $this->payload(['xml_path' => '<path_cacti>/include/config.php']), 'invalid'],
        'missing XML file' => [9, $this->payload(['xml_path' => '<path_cacti>/resource/snmp_queries/missing.xml']), 'invalid'],
        'climbing out of resource' => [9, $this->payload(['xml_path' => '<path_cacti>/resource/../cacti.sql']), 'invalid'],
        'not a query input method' => [9, $this->payload(['data_input_id' => 1]), 'invalid'],
        'name too long' => [9, $this->payload(['name' => str_repeat('n', 101)]), 'invalid'],
        'name not text' => [9, $this->payload(['name' => 7]), 'invalid'],
    ];
    foreach ($cases as $name => [$actor, $payload, $expected]) {
        [$status, $answer] = $this->worker($actor, 'save', 20, $payload);
        expect([$status, $answer['status']])->toBe([1, $expected], $name);
        expect($this->state())->toBe($before, $name);
    }
    [, $answer] = $this->worker(9, 'save', 20, $this->payload(['xml_path' => '/etc/hosts']));
    expect($answer['result']['field'])->toBe('xml_path');
    expect($this->worker(9, 'drop', 20, [])[1]['status'])->toBe('invalid');
    expect($this->worker(9, 'save', 21, $this->payload())[1]['status'])->toBe('not_found');
    expect($this->state())->toBe($before);
});

test('creating assigns a hash and skips the push out', function (): void {
    $templates = $this->db->query('SELECT id, data_input_id FROM data_template_data ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR);
    [$status, $answer] = $this->worker(9, 'save', 0, ['settings' => ['name' => 'New', 'description' => '', 'xml_path' => self::XML, 'data_input_id' => 90], 'revision' => '']);
    expect($status)->toBe(0, json_encode($answer, JSON_THROW_ON_ERROR));
    $id = $answer['result']['id'];
    expect($id)->toBeGreaterThan(20);
    $row = $this->db->query('SELECT hash, name, data_input_id FROM snmp_query WHERE id = ' . (int) $id)->fetch(\PDO::FETCH_ASSOC);
    self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $row['hash']);
    expect([$row['name'], $row['data_input_id']])->toBe(['New', '90']);
    expect($this->db->query('SELECT id, data_input_id FROM data_template_data ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR))->toBe($templates);
});

test('output that cannot be dropped fails the command', function (): void {
    [$status, $answer] = self::withUnremovableBuffer(fn(): array => $this->worker(9, 'find', 20, []));
    expect([$status, $answer['status']])->toBe([1, 'failed']);
});
