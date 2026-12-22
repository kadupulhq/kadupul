<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

require_once __DIR__ . '/NativeWorkerCandidate.php';
require_once __DIR__ . '/GraphViewerCoverageRegistration.php';

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

/**
 * Requests graph_view.php of an unchanged copy of the application from PHP's
 * web server, as the guest account, for trees that hold a branch without a
 * parent and two branches that hold each other. Each request must end.
 */
final class GraphTreeViewerNativeTest extends TestCase
{
    use NativeWorkerCandidate;

    private const int GUEST = 7;

    public static function setUpBeforeClass(): void
    {
        self::prepareCandidate('tree-viewer', 'graph_view.php');
    }

    /** The guest may see trees 3 and 4. Tree 5 is disabled and tree 6 is not permitted. */
    protected function setUp(): void
    {
        $this->createSchema('kadupul_graph_editor_');
        // Otherwise the page sends its visitor to the installer.
        $this->db->prepare('UPDATE version SET cacti = ?')->execute([trim((string) file_get_contents(self::$candidate . '/include/cacti_version'))]);
        $this->db->exec("REPLACE INTO settings (name, value) VALUES ('auth_method', '1'), ('graph_auth_method', '1'), ('guest_user', '7');
            INSERT INTO user_auth (id, username, password, realm, full_name, enabled, show_tree, graph_settings) VALUES (7, 'visitor', '', 0, 'Visitor', 'on', 'on', 'on');
            INSERT INTO user_auth_realm (user_id, realm_id) VALUES (7, 7);
            INSERT INTO user_auth_perms (user_id, item_id, type) VALUES (7, 6, 2);
            INSERT INTO host (id, description, hostname) VALUES (12, 'Core', 'core.invalid');
            DELETE FROM graph_tree_items;
            DELETE FROM graph_tree;
            INSERT INTO graph_tree (id, name, sort_type, sequence, user_id, enabled) VALUES (3, 'Main', 1, 1, 1, 'on'), (4, 'Second', 1, 2, 1, 'on'), (5, 'Disabled', 1, 3, 1, ''), (6, 'Hidden', 1, 4, 1, 'on');
            INSERT INTO graph_tree_items (id, parent, position, graph_tree_id, title, host_id) VALUES
                (10, 0, 1, 3, 'North', 0), (11, 10, 1, 3, 'Racks', 0), (13, 11, 1, 3, '', 12), (20, 21, 1, 3, 'Ring a', 0), (21, 20, 1, 3, 'Ring b', 0), (30, 99, 1, 3, 'Lost', 0),
                (40, 0, 1, 4, 'Elsewhere', 0)");
    }

    public function testABranchIsRememberedAsOpenOnlyForATreeThatTheViewerSees(): void
    {
        $this->db->exec("INSERT INTO graph_tree_items (id, parent, position, graph_tree_id, title) VALUES (50, 0, 1, 5, 'Off'), (60, 0, 1, 6, 'Secret')");
        $query = 'action=ajax_search&str=nothing&hide=';
        $this->visit([$query . '1&branch_id=10', $query . '1&branch_id=40', $query . '0&branch_id=10']);
        $stored = [['7', '10', '0'], ['7', '40', '1']];
        self::assertSame($stored, $this->remembered());

        $this->visit([
            $query . '1', $query . '1&branch_id[]=11', $query . '1&branch_id=x', $query . '1&branch_id=0', $query . '1&branch_id=00', $query . '1&branch_id=-11',
            $query . '1&branch_id=99', $query . '1&branch_id=50', $query . '1&branch_id=60', $query . '2&branch_id=11',
        ]);
        $this->db->exec("UPDATE user_auth SET graph_settings = '' WHERE id = 7");
        $this->visit([$query . '1&branch_id=11']);
        self::assertSame($stored, $this->remembered());
    }

    public function testEveryWalkToTheRootEnds(): void
    {
        $pages = $this->visit([
            'inner' => 'action=tree&hyper=true&node=tbranch-11', 'ring' => 'action=tree&hyper=true&node=tbranch-20', 'lost' => 'action=tree&hyper=true&node=tbranch-30',
            'all' => 'action=ajax_search&str=', 'some' => 'action=ajax_search&str=Ring', 'found' => 'action=ajax_search&str=Racks',
        ]);

        foreach (['inner' => ['tbranch-10', 'tbranch-11'], 'ring' => ['tbranch-21', 'tbranch-20'], 'lost' => ['tbranch-99', 'tbranch-30']] as $page => $path) {
            self::assertStringContainsString('var nodes = ' . json_encode(['tree_anchor-3_anchor', ...$path], JSON_THROW_ON_ERROR) . ';', $pages[$page]);
        }
        self::assertSame(['tree_anchor-3', 'tbranch-10', 'tbranch-11', 'tree_anchor-4'], json_decode($pages['all'], true));
        self::assertSame([], json_decode($pages['some'], true));
        self::assertSame(['tree_anchor-3', 'tbranch-10'], json_decode($pages['found'], true));
    }

    public function testADeviceIsNamedByTheBranchesAboveIt(): void
    {
        $this->db->exec("INSERT INTO graph_tree_items (id, parent, position, graph_tree_id, title, host_id) VALUES (22, 21, 2, 3, '', 12), (31, 99, 2, 3, '', 12)");
        $pages = $this->visit(['inner' => 'action=tree_content&node=tbranch-13', 'ring' => 'action=tree_content&node=tbranch-22', 'lost' => 'action=tree_content&node=tbranch-31']);

        foreach (['inner' => 'Leaf: Racks-> Leaf: North-> ', 'ring' => 'Leaf: Ring b-> Leaf: Ring a-> ', 'lost' => ''] as $page => $branches) {
            self::assertSame(1, preg_match('~<strong>Tree:.*?</td>~s', $pages[$page], $title), $page);
            self::assertSame('Tree: Main-> ' . $branches . 'Device: Core', html_entity_decode(strip_tags($title[0])), $page);
        }
    }

    public function testBranchesThatHoldEachOtherAreEmptyUntilOneHoldsSomethingVisible(): void
    {
        $query = 'action=get_node&tree_id=0&id=tbranch-20';
        self::assertStringNotContainsString('Ring b', $this->visit([$query])[0]);
        $this->db->exec("INSERT INTO graph_tree_items (id, parent, position, graph_tree_id, title, host_id) VALUES (22, 20, 2, 3, '', 12)");
        self::assertStringContainsString('Ring b', $this->visit([$query])[0]);
    }

    /**
     * Requests the page once for each query, and gives the bodies.
     *
     * @template K of array-key
     * @param array<K, string> $queries
     * @return array<K, string>
     */
    private function visit(array $queries): array
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $environment = ['APP_ENV' => 'test', 'APP_DEBUG' => '0', 'KADUPUL_NATIVE_WORKER_TEST_SCHEMA' => $this->schema, 'KADUPUL_NATIVE_WORKER_TEST_POLLER' => '1'];
        $options = ['-d', 'auto_prepend_file='];
        $coverage = GraphViewerCoverageRegistration::active();
        $scenario = 'graph trees ' . hash('sha256', json_encode($queries, JSON_THROW_ON_ERROR));
        $reports = self::$directory . '/coverage';
        if ($coverage !== null) {
            (new Filesystem())->mkdir($reports);
            $copies = [];
            foreach (['graph_view.php', 'lib/api_tree.php', 'lib/auth.php', 'lib/functions.php', 'lib/graph_display.php', 'lib/html_tree.php'] as $file) {
                $copies[self::$candidate . '/' . $file] = $file;
            }
            [$options, $variables] = GraphViewerCoverageRegistration::child($reports, $scenario, $copies, true);
            $environment += $variables;
        }
        $server = new Process([PHP_BINARY, ...$options, '-S', $address, '-t', self::$candidate], self::$candidate, $environment);
        $server->start();
        try {
            $server->waitUntil(static fn(string $type, string $output): bool => str_contains($output, 'started'));
            $pages = [];
            foreach ($queries as $name => $query) {
                $body = @file_get_contents('http://' . $address . '/graph_view.php?' . $query, false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 20, 'follow_location' => 0]]));
                self::assertIsString($body, $query . ' did not end');
                self::assertSame('HTTP/1.1 200 OK', http_get_last_response_headers()[0] ?? '', $query . ': ' . implode(' ', http_get_last_response_headers()) . $body . $server->getErrorOutput());
                $pages[$name] = $body;
            }
            if ($coverage !== null) {
                // A response can reach the client before the server writes its report.
                for ($attempt = 0; $attempt < 1000 && count(glob($reports . '/*.coverage.json') ?: []) < count($queries); $attempt++) {
                    usleep(10000);
                }
                GraphViewerCoverageRegistration::admit($coverage, $reports, $scenario, ['graph_view.php', 'lib/html_tree.php', 'lib/auth.php'], count($queries));
            }
        } finally {
            $server->stop(1);
        }

        return $pages;
    }

    /** @return list<array<int, string>> */
    private function remembered(): array
    {
        return $this->db->query('SELECT user_id, graph_tree_item_id, status FROM settings_tree WHERE user_id = ' . self::GUEST . ' ORDER BY graph_tree_item_id')->fetchAll(\PDO::FETCH_NUM);
    }
}
