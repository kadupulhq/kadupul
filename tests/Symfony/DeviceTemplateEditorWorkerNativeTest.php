<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

require_once __DIR__ . '/ApplicationWorker.php';
require_once __DIR__ . '/UnremovableWorkerBuffer.php';

use Kadupul\Inventory\Domain\DeviceTemplateSettings;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Runs the unchanged bin/legacy-device-template-editor.php, with the real include/global.php
 * bootstrap and lib/ code, against a schema loaded from cacti.sql.
 */
final class DeviceTemplateEditorWorkerNativeTest extends TestCase
{
    use UnremovableWorkerBuffer;

    private static ?\PDO $administrator = null;
    private static string $candidate = '';
    private static string $directory = '';
    private static string $dsn = '';
    private ?\PDO $db = null;
    private string $schema = '';

    public static function setUpBeforeClass(): void
    {
        $dsn = getenv('KADUPUL_TEST_MYSQL_DSN');
        if (!is_string($dsn) || !str_starts_with($dsn, 'mysql:')) {
            return;
        }
        self::$dsn = $dsn;
        self::$administrator = new \PDO($dsn, getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root', getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '', [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $root = dirname(__DIR__, 2);
        self::$directory = sys_get_temp_dir() . '/device-template-native-' . bin2hex(random_bytes(8));
        self::$candidate = self::$directory . '/source';
        $filesystem = new Filesystem();
        $tracked = new Process(['git', 'ls-files', '-z', '--cached', '--others', '--exclude-standard'], $root);
        self::assertSame(0, $tracked->run(), $tracked->getErrorOutput());
        foreach (explode("\0", trim($tracked->getOutput(), "\0")) as $path) {
            if (is_file($root . '/' . $path) && !is_link($root . '/' . $path)) {
                $filesystem->copy($root . '/' . $path, self::$candidate . '/' . $path, true);
            }
        }
        // The worker resolves include/ and lib/ through __DIR__, so they are
        // copies; the vendored classes are the same source either way.
        $filesystem->symlink($root . '/include/vendor', self::$candidate . '/include/vendor');
        $filesystem->mkdir([self::$candidate . '/log', self::$candidate . '/cache', self::$candidate . '/rra'], 0700);
        $filesystem->copy(self::$candidate . '/tests/Fixtures/device-template-runtime-config.php', self::$candidate . '/include/config.php', true);
        self::assertSame(hash_file('sha256', $root . '/bin/legacy-device-template-editor.php'), hash_file('sha256', self::$candidate . '/bin/legacy-device-template-editor.php'));
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$directory !== '') {
            (new Filesystem())->remove(self::$directory);
        }
        self::$administrator = null;
    }

    protected function setUp(): void
    {
        if (self::$administrator === null) {
            self::markTestSkipped('Native MySQL/MariaDB DSN is required.');
        }
        $this->schema = 'kadupul_device_template_' . bin2hex(random_bytes(8));
        self::$administrator->exec('CREATE DATABASE `' . $this->schema . '`');
        $this->db = new \PDO(
            rtrim((string) preg_replace('/dbname=[^;]*/', '', self::$dsn), ';') . ';dbname=' . $this->schema,
            getenv('KADUPUL_TEST_MYSQL_USER') ?: 'root',
            getenv('KADUPUL_TEST_MYSQL_PASSWORD') ?: '',
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::MYSQL_ATTR_MULTI_STATEMENTS => true, \PDO::ATTR_STRINGIFY_FETCHES => true]
        );
        // Legacy install DDL contains historical zero timestamp defaults.
        $this->db->exec("SET SESSION sql_mode = ''");
        foreach (self::statements((string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql')) as $statement) {
            $this->db->exec($statement);
        }
        $this->db->exec("INSERT INTO user_auth (id, username, password, realm, full_name, enabled) VALUES (9, 'operator', '', 0, 'Operator', 'on');
            INSERT INTO user_auth_realm (user_id, realm_id) VALUES (9, 8), (9, 12);
            INSERT INTO user_auth (id, username, password, realm, full_name, enabled) VALUES (10, 'queries', '', 0, 'Queries', 'on');
            INSERT INTO user_auth_realm (user_id, realm_id) VALUES (10, 8), (10, 13);
            INSERT INTO host_template (id, hash, name, class) VALUES (1, '11111111111111111111111111111111', 'Alpha <b>', 'router'), (2, '22222222222222222222222222222222', 'Beta', 'switch');
            INSERT INTO graph_templates (id, hash, name) VALUES (10, 'a0000000000000000000000000000010', 'Traffic'), (11, 'a0000000000000000000000000000011', 'CPU'), (12, 'a0000000000000000000000000000012', 'Query graph');
            INSERT INTO snmp_query (id, hash, xml_path, name, description, graph_template_id, data_input_id) VALUES (20, 'e0000000000000000000000000000020', 'x', 'Interfaces', '', 0, 2), (21, 'e0000000000000000000000000000021', 'x', 'Disks', '', 0, 2);
            INSERT INTO snmp_query_graph (id, hash, snmp_query_id, name, graph_template_id) VALUES (30, 'b0000000000000000000000000000030', 20, 'In/Out', 12);
            INSERT INTO host_template_graph (host_template_id, graph_template_id) VALUES (1, 10), (2, 10);
            INSERT INTO host_template_snmp_query (host_template_id, snmp_query_id) VALUES (1, 20);
            INSERT INTO host (id, description, hostname, host_template_id, deleted, status, poller_id) VALUES (100, 'up on 1', 'a', 1, '', 3, 1), (101, 'up on 2', 'b', 2, '', 3, 1), (102, 'removed on 1', 'c', 1, 'on', 3, 1),
                (103, 'down on 2', 'd', 2, '', 1, 1), (104, 'remote on 2', 'e', 2, '', 3, 2);");
    }

    protected function tearDown(): void
    {
        if ($this->schema !== '') {
            self::$administrator?->exec('DROP DATABASE IF EXISTS `' . $this->schema . '`');
        }
        $this->db = null;
    }

    public function testFindReturnsTheTemplateItsLinksAndTheCandidatesTheLegacyEditorOffered(): void
    {
        [$status, $answer] = $this->worker(9, 'find', 1, []);
        self::assertSame(0, $status);
        $result = $answer['result'];
        self::assertSame(['id' => 1, 'name' => 'Alpha <b>', 'class' => 'router'], $result['template']);
        self::assertSame(DeviceTemplateSettings::revision(['id' => 1, 'hash' => '11111111111111111111111111111111', 'name' => 'Alpha <b>', 'class' => 'router']), $result['revision']);
        self::assertSame([['id' => 10, 'name' => 'Traffic']], $result['graph_templates']);
        self::assertSame([['id' => 20, 'name' => 'Interfaces']], $result['data_queries']);
        // A graph template that belongs to a data query is not offered, as in host_templates.php.
        self::assertSame([['id' => 11, 'name' => 'CPU']], $result['available_graph_templates']);
        self::assertSame([['id' => 21, 'name' => 'Disks']], $result['available_data_queries']);
        self::assertSame('Network Router', $result['classes']['router']);
        self::assertSame('not_found', $this->worker(9, 'find', 9, [])[1]['status']);
    }

    public function testFindForANewTemplateOffersOnlyTheClasses(): void
    {
        [$status, $answer] = $this->worker(9, 'find', 0, []);
        self::assertSame(0, $status);
        self::assertNull($answer['result']['template']);
        self::assertSame(['', [], [], [], []], [$answer['result']['revision'], $answer['result']['graph_templates'], $answer['result']['data_queries'], $answer['result']['available_graph_templates'], $answer['result']['available_data_queries']]);
        self::assertArrayHasKey('switch', $answer['result']['classes']);
    }

    public function testASaveRenamesTheTemplateAndKeepsItsIdentity(): void
    {
        [$status, $answer] = $this->worker(9, 'save', 1, $this->payload(['name' => ' Renamed ', 'class' => 'switch']));
        self::assertSame(0, $status, json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame(['id' => 1], $answer['result']);
        self::assertSame(['Renamed', 'switch', '11111111111111111111111111111111'], array_values($this->db->query('SELECT name, class, hash FROM host_template WHERE id = 1')->fetch(\PDO::FETCH_ASSOC)));
        self::assertSame('Beta', $this->db->query('SELECT name FROM host_template WHERE id = 2')->fetchColumn());
    }

    public function testCreatingAssignsAHashAndNoLinks(): void
    {
        [$status, $answer] = $this->worker(9, 'save', 0, ['settings' => ['name' => 'New', 'class' => 'linux'], 'revision' => '']);
        self::assertSame(0, $status, json_encode($answer, JSON_THROW_ON_ERROR));
        $id = $answer['result']['id'];
        self::assertGreaterThan(2, $id);
        $row = $this->db->query('SELECT hash, name, class FROM host_template WHERE id = ' . (int) $id)->fetch(\PDO::FETCH_ASSOC);
        self::assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $row['hash']);
        self::assertSame(['New', 'linux'], [$row['name'], $row['class']]);
        self::assertSame('0', $this->db->query('SELECT COUNT(*) FROM host_template_graph WHERE host_template_id = ' . (int) $id)->fetchColumn());
    }

    public function testAFailureWhileSavingLeavesTheTemplateUnchanged(): void
    {
        $before = $this->state();
        $this->db->exec("CREATE TRIGGER fail_save BEFORE UPDATE ON host_template FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected'");
        [$status, $answer] = $this->worker(9, 'save', 1, $this->payload(['name' => 'Renamed']));
        self::assertSame([1, 'failed'], [$status, $answer['status']]);
        self::assertSame($before, $this->state());
    }

    public function testRefusalsWriteNothing(): void
    {
        $before = $this->state();
        $cases = [
            'stale revision' => [9, 'save', 1, $this->payload([], 'stale'), 'conflict'],
            'revision not text' => [9, 'save', 1, ['settings' => $this->payload()['settings'], 'revision' => 7], 'conflict'],
            'no Device Templates realm' => [10, 'save', 1, $this->payload(), 'denied'],
            'unknown actor' => [77, 'save', 1, $this->payload(), 'denied'],
            'empty name' => [9, 'save', 1, $this->payload(['name' => ' ']), 'invalid'],
            'name too long' => [9, 'save', 1, $this->payload(['name' => str_repeat('n', 101)]), 'invalid'],
            'name not text' => [9, 'save', 1, $this->payload(['name' => 7]), 'invalid'],
            'multi-line name' => [9, 'save', 1, $this->payload(['name' => "a\nb"]), 'invalid'],
            'empty class' => [9, 'save', 1, $this->payload(['class' => '']), 'invalid'],
            'class not offered' => [9, 'save', 1, $this->payload(['class' => 'nonesuch']), 'invalid'],
            'missing template' => [9, 'save', 9, $this->payload(), 'not_found'],
            'unknown action' => [9, 'drop', 1, [], 'invalid'],
            'link without a payload' => [9, 'link', 1, [], 'invalid'],
            'link of an unknown kind' => [9, 'link', 1, ['kind' => 'host', 'item' => 11], 'invalid'],
            'link of a non-integer item' => [9, 'link', 1, ['kind' => 'graph-template', 'item' => '11'], 'invalid'],
            'link of a missing graph template' => [9, 'link', 1, ['kind' => 'graph-template', 'item' => 99], 'not_found'],
            'link of a missing data query' => [9, 'link', 1, ['kind' => 'data-query', 'item' => 99], 'not_found'],
            'link to a missing template' => [9, 'link', 9, ['kind' => 'graph-template', 'item' => 11], 'not_found'],
            'link without the realm' => [10, 'link', 1, ['kind' => 'graph-template', 'item' => 11], 'denied'],
            'unlink of an unlinked item' => [9, 'unlink', 1, ['kind' => 'graph-template', 'item' => 11], 'conflict'],
            'unlink without the realm' => [10, 'unlink', 1, ['kind' => 'graph-template', 'item' => 10], 'denied'],
            'find without the realm' => [10, 'find', 1, [], 'denied'],
        ];
        foreach ($cases as $name => [$actor, $action, $id, $payload, $expected]) {
            [$status, $answer] = $this->worker($actor, $action, $id, $payload);
            self::assertSame([1, $expected], [$status, $answer['status']], $name);
            self::assertSame($before, $this->state(), $name);
        }
        [, $answer] = $this->worker(9, 'save', 1, $this->payload(['class' => 'nonesuch']));
        self::assertSame('class', $answer['result']['field']);
    }

    public function testLinkingAndUnlinkingChangeOnlyThatPair(): void
    {
        self::assertSame(0, $this->worker(9, 'link', 1, ['kind' => 'graph-template', 'item' => 11])[0]);
        self::assertSame(0, $this->worker(9, 'link', 1, ['kind' => 'graph-template', 'item' => 11])[0], 'linking twice is a no-op');
        self::assertSame(0, $this->worker(9, 'link', 1, ['kind' => 'data-query', 'item' => 21])[0]);
        self::assertSame([[1, 10], [1, 11], [2, 10]], $this->pairs('host_template_graph'));
        self::assertSame([[1, 20], [1, 21]], $this->pairs('host_template_snmp_query'));
        self::assertSame(0, $this->worker(9, 'unlink', 1, ['kind' => 'graph-template', 'item' => 10])[0]);
        self::assertSame(0, $this->worker(9, 'unlink', 1, ['kind' => 'data-query', 'item' => 20])[0]);
        self::assertSame([[1, 11], [2, 10]], $this->pairs('host_template_graph'));
        self::assertSame([[1, 21]], $this->pairs('host_template_snmp_query'));
    }

    public function testAFailureWhileLinkingLeavesTheLinksUnchanged(): void
    {
        $before = $this->state();
        $this->db->exec("CREATE TRIGGER fail_link BEFORE INSERT ON host_template_graph FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected'");
        [$status, $answer] = $this->worker(9, 'link', 1, ['kind' => 'graph-template', 'item' => 11]);
        self::assertSame([1, 'failed'], [$status, $answer['status']]);
        self::assertSame($before, $this->state());
    }

    public function testAFailureWhileUnlinkingLeavesTheLinksUnchanged(): void
    {
        $before = $this->state();
        $this->db->exec("CREATE TRIGGER fail_unlink BEFORE DELETE ON host_template_graph FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected'");
        [$status, $answer] = $this->worker(9, 'unlink', 1, ['kind' => 'graph-template', 'item' => 10]);
        self::assertSame([1, 'failed'], [$status, $answer['status']]);
        self::assertSame($before, $this->state());
    }

    public function testSelectReportsTheDevicesThatReferenceEachTemplate(): void
    {
        [$status, $answer] = $this->worker(9, 'select', 0, ['ids' => [1, 2]]);
        self::assertSame(0, $status, json_encode($answer, JSON_THROW_ON_ERROR));
        $templates = $answer['result']['templates'];
        // Every host row counts, as in the page's "Devices Using" column, including one already marked deleted.
        self::assertSame([[1, 'Alpha <b>', 'router', 2], [2, 'Beta', 'switch', 3]], array_map(static fn(array $row): array => [$row['id'], $row['name'], $row['class'], $row['devices']], $templates));
        self::assertSame(DeviceTemplateSettings::revision(['id' => 2, 'hash' => '22222222222222222222222222222222', 'name' => 'Beta', 'class' => 'switch'], 3), $templates[1]['revision']);
        foreach ([[], [1, 1], [0], [1.5], [1, 99]] as $ids) {
            [$status, $answer] = $this->worker(9, 'select', 0, ['ids' => $ids]);
            self::assertSame([1, $ids === [1, 99] ? 'not_found' : 'invalid'], [$status, $answer['status']], json_encode($ids));
        }
        self::assertSame('denied', $this->worker(10, 'select', 0, ['ids' => [1]])[1]['status']);
    }

    public function testDeleteRemovesTemplatesNoDeviceReferencesWithTheirLinks(): void
    {
        $this->unusedTemplates();
        [$status, $answer] = $this->worker(9, 'delete', 0, $this->bulk([3, 4]));
        self::assertSame(0, $status, json_encode($answer, JSON_THROW_ON_ERROR));
        self::assertSame([1, 2, 5], array_map('intval', $this->db->query('SELECT id FROM host_template ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN)));
        self::assertSame([[1, 10], [2, 10]], $this->pairs('host_template_graph'));
        self::assertSame([[1, 20]], $this->pairs('host_template_snmp_query'));
        // Devices are untouched.
        self::assertSame(['100' => '1', '101' => '2', '102' => '1', '103' => '2', '104' => '2', '105' => '5'], $this->db->query('SELECT id, host_template_id FROM host ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR));
    }

    public function testATemplateInUseKeepsTheWholeSelection(): void
    {
        $this->unusedTemplates();
        $before = $this->bulkState();
        // Template 1 has devices; 3 has none; 5 is referenced only by a device already marked deleted.
        foreach ([[1, 3], [3, 5], [5], [1, 2]] as $ids) {
            [$status, $answer] = $this->worker(9, 'delete', 0, $this->bulk($ids));
            self::assertSame([1, 'invalid', 'Device Templates in use cannot be Deleted.  In use is defined as being referenced by a Device.', null], [$status, $answer['status'], $answer['result']['message'], $answer['result']['field']], json_encode($ids));
            self::assertSame($before, $this->bulkState(), json_encode($ids));
        }
    }

    public function testBulkActionsRefuseAStaleSelectionAndWriteNothing(): void
    {
        $before = $this->bulkState();
        $stale = $this->bulk([1, 2]);
        $stale['revisions'][2] = str_repeat('a', 64);
        // A device attached after the confirmation changes what the page showed.
        $attached = $this->bulk([2]);
        $this->db->exec("INSERT INTO host (id, description, hostname, host_template_id, deleted, status) VALUES (110, 'late', 'z', 2, '', 3)");
        $before = $this->bulkState();
        foreach (['delete', 'duplicate', 'sync'] as $action) {
            $extra = $action === 'duplicate' ? ['title_format' => '<template_title> (copy)'] : [];
            self::assertSame([1, 'conflict'], $this->outcome($this->worker(9, $action, 0, $stale + $extra)), $action);
            self::assertSame([1, 'conflict'], $this->outcome($this->worker(9, $action, 0, $attached + $extra)), $action);
            self::assertSame([1, 'not_found'], $this->outcome($this->worker(9, $action, 0, ['revisions' => [99 => str_repeat('a', 64)]] + $extra)), $action);
            self::assertSame([1, 'denied'], $this->outcome($this->worker(10, $action, 0, $this->bulk([1]) + $extra)), $action);
            self::assertSame($before, $this->bulkState(), $action);
        }
        // A device that references a template after its delete was confirmed keeps the template.
        $this->unusedTemplates();
        $unused = $this->bulk([3]);
        $this->db->exec("INSERT INTO host (id, description, hostname, host_template_id, deleted, status) VALUES (111, 'later', 'y', 3, '', 3)");
        $before = $this->bulkState();
        self::assertSame([1, 'conflict'], $this->outcome($this->worker(9, 'delete', 0, $unused)));
        self::assertSame($before, $this->bulkState());
    }

    public function testMalformedSelectionsAreRefusedBeforeAnyWrite(): void
    {
        $before = $this->bulkState();
        $good = str_repeat('a', 64);
        $cases = [
            'no revisions' => ['revisions' => []],
            'revisions not an object' => ['revisions' => 'x'],
            'revision not a hash' => ['revisions' => [1 => 'zz']],
            'id out of range' => ['revisions' => [16777216 => $good]],
            'more than 100' => ['revisions' => array_fill_keys(range(1, 101), $good)],
        ];
        foreach (['delete', 'duplicate', 'sync'] as $action) {
            foreach ($cases as $name => $payload) {
                self::assertSame([1, 'invalid'], $this->outcome($this->worker(9, $action, 0, $payload + ['title_format' => 'x'])), "$action $name");
            }
            self::assertSame([1, 'invalid'], $this->outcome($this->worker(9, $action, 1, $this->bulk([1]) + ['title_format' => 'x'])), "$action with an id");
        }
        self::assertSame($before, $this->bulkState());
    }

    public function testDuplicateCopiesEachTemplateWithItsLinksUnderANewIdentityAndTitle(): void
    {
        [$status, $answer] = $this->worker(9, 'duplicate', 0, $this->bulk([1, 2]) + ['title_format' => ' <template_title> (copy) ']);
        self::assertSame(0, $status, json_encode($answer, JSON_THROW_ON_ERROR));
        $ids = $answer['result']['ids'];
        self::assertCount(2, $ids);
        $rows = $this->db->query('SELECT id, hash, name, class FROM host_template WHERE id > 2 ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
        self::assertSame($ids, array_map(static fn(array $row): int => (int) $row['id'], $rows));
        self::assertSame([['Alpha <b> (copy)', 'router'], ['Beta (copy)', 'switch']], array_map(static fn(array $row): array => [$row['name'], $row['class']], $rows));
        foreach ($rows as $row) {
            self::assertMatchesRegularExpression('/\A[0-9a-f]{32}\z/', $row['hash']);
            self::assertNotContains($row['hash'], ['11111111111111111111111111111111', '22222222222222222222222222222222']);
        }
        self::assertSame([[1, 10], [2, 10], [$ids[0], 10], [$ids[1], 10]], $this->pairs('host_template_graph'));
        self::assertSame([[1, 20], [$ids[0], 20]], $this->pairs('host_template_snmp_query'));
        // The sources and their devices are untouched.
        self::assertSame(['100' => '1', '101' => '2', '102' => '1', '103' => '2', '104' => '2'], $this->db->query('SELECT id, host_template_id FROM host ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR));
    }

    public function testDuplicateRefusesAnInvalidTitleFormatBeforeWritingAnything(): void
    {
        $before = $this->bulkState();
        foreach (['' => 'Enter a value.', "a\nb" => 'Enter single-line text.', str_repeat('x', 256) => 'Enter single-line text.', str_repeat('x', 96) . '<template_title>' => 'Each new name may have at most %count% characters.'] as $format => $message) {
            [$status, $answer] = $this->worker(9, 'duplicate', 0, $this->bulk([1, 2]) + ['title_format' => (string) $format]);
            self::assertSame([1, 'invalid', $message, 'title_format'], [$status, $answer['status'], $answer['result']['message'], $answer['result']['field']], (string) $format);
        }
        self::assertSame([1, 'invalid'], $this->outcome($this->worker(9, 'duplicate', 0, $this->bulk([1]) + ['title_format' => 7])));
        self::assertSame([1, 'invalid'], $this->outcome($this->worker(9, 'duplicate', 0, $this->bulk([1]))));
        self::assertSame($before, $this->bulkState());
    }

    public function testAFailureWhileDuplicatingRollsEveryCopyBack(): void
    {
        $before = $this->bulkState();
        // The second copy's links fail after the first copy was written.
        $this->db->exec("CREATE TRIGGER fail_copy BEFORE INSERT ON host_template_snmp_query FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected'");
        [$status, $answer] = $this->worker(9, 'duplicate', 0, $this->bulk([2, 1]) + ['title_format' => '<template_title> (copy)']);
        self::assertSame([1, 'failed'], [$status, $answer['status']]);
        self::assertSame($before, $this->bulkState());
    }

    public function testAFailureWhileDeletingLeavesEverythingInPlace(): void
    {
        $this->unusedTemplates();
        $before = $this->bulkState();
        // The links of the second template fail after the first template's row went.
        $this->db->exec("CREATE TRIGGER fail_unlinks BEFORE DELETE ON host_template_snmp_query FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected'");
        [$status, $answer] = $this->worker(9, 'delete', 0, $this->bulk([3, 4]));
        self::assertSame([1, 'failed'], [$status, $answer['status']]);
        self::assertSame($before, $this->bulkState());
    }

    public function testSyncPushesEachTemplateOutThroughTheLibraryToItsUpDevices(): void
    {
        [$status, $answer] = $this->worker(9, 'sync', 0, $this->bulk([2]));
        self::assertSame(0, $status, json_encode($answer, JSON_THROW_ON_ERROR));
        // Devices that are up get the template's graph template; a down device is skipped, as api_device_template_sync_template() does.
        self::assertSame([[101, 10], [104, 10]], array_map(static fn(array $row): array => array_map('intval', array_values($row)), $this->db->query('SELECT host_id, graph_template_id FROM host_graph ORDER BY host_id')->fetchAll(\PDO::FETCH_ASSOC)));
        // The collector-down warning of the device on poller 2 is reported, not hidden.
        self::assertSame(['warnings' => 1], $answer['result']);
        self::assertSame(['100' => '1', '101' => '2', '102' => '1', '103' => '2', '104' => '2'], $this->db->query('SELECT id, host_template_id FROM host ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR));
    }

    public function testAFailureWhileSyncingIsReportedAndWritesNoGraphTemplate(): void
    {
        $before = $this->bulkState();
        $this->db->exec("CREATE TRIGGER fail_push BEFORE INSERT ON host_graph FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'injected'");
        [$status, $answer] = $this->worker(9, 'sync', 0, $this->bulk([2]));
        self::assertSame([1, 'failed'], [$status, $answer['status']]);
        self::assertSame($before, $this->bulkState());
    }

    /** Template 3 has links and no device; 4 has links and no device; 5 is referenced by a device already marked deleted. */
    private function unusedTemplates(): void
    {
        $this->db->exec("INSERT INTO host_template (id, hash, name, class) VALUES (3, '33333333333333333333333333333333', 'Gamma', 'router'), (4, '44444444444444444444444444444444', 'Delta', ''), (5, '55555555555555555555555555555555', 'Epsilon', '');
            INSERT INTO host_template_graph (host_template_id, graph_template_id) VALUES (3, 11), (4, 10);
            INSERT INTO host_template_snmp_query (host_template_id, snmp_query_id) VALUES (3, 21), (4, 21);
            INSERT INTO host (id, description, hostname, host_template_id, deleted, status) VALUES (105, 'removed on 5', 'f', 5, 'on', 3);");
    }

    /**
     * @param list<int> $ids
     * @return array{revisions: array<int, string>}
     */
    private function bulk(array $ids): array
    {
        [, $answer] = $this->worker(9, 'select', 0, ['ids' => $ids]);

        return ['revisions' => array_column($answer['result']['templates'], 'revision', 'id')];
    }

    /** @return array<string, mixed> */
    private function bulkState(): array
    {
        return $this->state() + [
            'devices' => $this->db->query('SELECT id, host_template_id FROM host ORDER BY id')->fetchAll(\PDO::FETCH_KEY_PAIR),
            'host_graph' => $this->pairs('host_graph'),
        ];
    }

    /**
     * @param array{int, array<string, mixed>} $answer
     * @return array{int, string}
     */
    private function outcome(array $answer): array
    {
        return [$answer[0], $answer[1]['status']];
    }

    public function testASecondaryCollectorRefusesEveryOperation(): void
    {
        $before = $this->state();
        foreach ([['find', 1, []], ['save', 1, $this->payload()], ['link', 1, ['kind' => 'graph-template', 'item' => 11]], ['unlink', 1, ['kind' => 'graph-template', 'item' => 10]],
            ['select', 0, ['ids' => [1]]], ['delete', 0, ['revisions' => [1 => str_repeat('a', 64)]]], ['duplicate', 0, ['revisions' => [1 => str_repeat('a', 64)], 'title_format' => 'x']], ['sync', 0, ['revisions' => [1 => str_repeat('a', 64)]]]] as [$action, $id, $payload]) {
            [$status, $answer] = $this->worker(9, $action, $id, $payload, '2');
            self::assertSame([1, 'failed'], [$status, $answer['status']], $action);
        }
        self::assertSame($before, $this->state());
    }

    public function testOutputThatCannotBeDroppedFailsTheCommand(): void
    {
        [$status, $answer] = self::withUnremovableBuffer(fn(): array => $this->worker(9, 'find', 1, []));
        self::assertSame([1, 'failed', []], [$status, $answer['status'], $answer['result']]);
    }

    public function testAMalformedCommandIsRefusedBeforeTheDatabaseIsTouched(): void
    {
        foreach (['not json', '[]', '{"actor":1,"action":"find","id":0,"nonce":"x","payload":[]}', '{"actor":1,"action":"find","id":99999999,"nonce":"' . str_repeat('a', 32) . '","payload":[]}', '{"actor":1,"action":"find","id":0,"nonce":"' . str_repeat('a', 32) . '","payload":[],"extra":1}', str_repeat('x', 17000)] as $input) {
            $process = (new ApplicationWorker(self::$candidate, 'bin/legacy-device-template-editor.php'))->run($input, ['KADUPUL_DEVICE_TEMPLATE_TEST_SCHEMA' => $this->schema]);
            self::assertSame(1, $process->getExitCode(), $input);
            self::assertSame(1, preg_match('/^KADUPUL_DEVICE_TEMPLATE_RESULT=(\{[^\r\n]+\})\n\z/', $process->getOutput(), $match), $process->getOutput());
            self::assertSame('invalid', json_decode($match[1], true)['status'], $input);
        }
    }

    /**
     * Splits an install script the way the mysql client does, honouring its
     * DELIMITER lines, which the server itself does not understand.
     *
     * @return list<string>
     */
    public static function statements(string $script): array
    {
        $statements = [];
        $delimiter = ';';
        $buffer = '';
        foreach (preg_split('/\R/', $script) ?: [] as $line) {
            if (preg_match('/^\s*DELIMITER\s+(\S+)\s*$/i', $line, $match) === 1) {
                $delimiter = $match[1];
                continue;
            }
            $buffer .= $line . "\n";
            if (str_ends_with(rtrim($line), $delimiter)) {
                $statement = trim(substr(rtrim($buffer), 0, -strlen($delimiter)));
                if ($statement !== '') {
                    $statements[] = $statement;
                }
                $buffer = '';
            }
        }
        if (trim($buffer) !== '') {
            $statements[] = trim($buffer);
        }

        return $statements;
    }

    /**
     * @param array<string, mixed> $settings
     * @return array{settings: array<string, mixed>, revision: string}
     */
    private function payload(array $settings = [], ?string $revision = null): array
    {
        $row = ['id' => 1, 'hash' => '11111111111111111111111111111111', 'name' => 'Alpha <b>', 'class' => 'router'];

        return ['settings' => $settings + ['name' => 'Alpha <b>', 'class' => 'router'], 'revision' => $revision ?? DeviceTemplateSettings::revision($row)];
    }

    /** @return array<string, mixed> */
    private function state(): array
    {
        return [
            'templates' => $this->db->query('SELECT * FROM host_template ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC),
            'graphs' => $this->pairs('host_template_graph'),
            'queries' => $this->pairs('host_template_snmp_query'),
        ];
    }

    /** @return list<array{int, int}> */
    private function pairs(string $table): array
    {
        return array_map(static fn(array $row): array => array_map('intval', array_values($row)), $this->db->query("SELECT * FROM $table ORDER BY 1, 2")->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{int, array<string, mixed>}
     */
    private function worker(int $actor, string $action, int $id, array $payload, string $poller = '1'): array
    {
        $nonce = bin2hex(random_bytes(16));
        $process = (new ApplicationWorker(self::$candidate, 'bin/legacy-device-template-editor.php'))->run(
            json_encode(['actor' => $actor, 'action' => $action, 'id' => $id, 'nonce' => $nonce, 'payload' => $payload], JSON_THROW_ON_ERROR),
            ['KADUPUL_DEVICE_TEMPLATE_TEST_SCHEMA' => $this->schema, 'KADUPUL_DEVICE_TEMPLATE_TEST_POLLER' => $poller]
        );
        self::assertSame('', $process->getErrorOutput());
        self::assertSame(1, preg_match('/^KADUPUL_DEVICE_TEMPLATE_RESULT=(\{[^\r\n]+\})\n\z/', $process->getOutput(), $match), $process->getOutput());
        $answer = json_decode($match[1], true, 32, JSON_THROW_ON_ERROR);
        self::assertSame([$actor, $action, $id, $nonce], [$answer['actor'], $answer['action'], $answer['request_id'], $answer['nonce']]);

        return [(int) $process->getExitCode(), $answer];
    }
}
