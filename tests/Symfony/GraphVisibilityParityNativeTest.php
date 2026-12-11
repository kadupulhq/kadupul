<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use Doctrine\DBAL\DriverManager;
use Kadupul\IdentityAccess\Infrastructure\Legacy\LegacyResourceAccess;
use Kadupul\Platform\Contract\DatabaseConnection;
use PHPUnit\Framework\TestCase;

/**
 * The spike removal voter's graph check against lib/auth.php's
 * is_graph_allowed(), for the same accounts, graphs and database, under every
 * graph_auth_method.
 */
final class GraphVisibilityParityNativeTest extends TestCase
{
    use NativeLegacyInstallation;

    private const array USERS = [11, 12, 13, 14, 15, 16, 17, 18, 19];
    private const array GRAPHS = [1, 2, 3, 4, 5];

    protected function setUp(): void
    {
        $this->installLegacy('graph-parity', []);
        $db = $this->database;
        // Devices 1 and 2; templates 1 and 2; graph 5 belongs to no device.
        $db->exec("INSERT INTO host (id, description, hostname) VALUES (1, 'one', 'one'), (2, 'two', 'two')");
        $db->exec("INSERT INTO graph_templates (id, hash, name) VALUES (1, 'a', 'one'), (2, 'b', 'two')");
        $db->exec('INSERT INTO graph_local (id, host_id, graph_template_id) VALUES (1, 1, 1), (2, 1, 2), (3, 2, 1), (4, 2, 2), (5, 0, 1)');
        $db->exec("INSERT INTO graph_templates_graph (local_graph_id, graph_template_id, title_cache) VALUES (1, 1, 'g1'), (2, 2, 'g2'), (3, 1, 'g3'), (4, 2, 'g4'), (5, 1, 'g5')");
        // policy columns: graphs, trees, hosts, templates (1 allow, 2 deny)
        $db->exec("INSERT INTO user_auth (id, username, password, enabled, realm, policy_graphs, policy_trees, policy_hosts, policy_graph_templates) VALUES
            (11, 'open', 'x', 'on', 0, 1, 1, 1, 1),
            (12, 'graph-exception', 'x', 'on', 0, 1, 1, 1, 1),
            (13, 'direct-grants', 'x', 'on', 0, 2, 1, 2, 2),
            (14, 'device-template-grants', 'x', 'on', 0, 2, 1, 2, 2),
            (15, 'closed', 'x', 'on', 0, 2, 1, 2, 2),
            (16, 'group-open', 'x', 'on', 0, 2, 1, 2, 2),
            (17, 'disabled-group', 'x', 'on', 0, 2, 1, 2, 2),
            (18, 'device-denied', 'x', 'on', 0, 1, 1, 2, 1),
            (19, 'group-exceptions', 'x', 'on', 0, 2, 1, 2, 2)");
        // types: 1 graph, 3 device, 4 graph template
        $db->exec('INSERT INTO user_auth_perms (user_id, item_id, type) VALUES
            (12, 1, 1), (13, 2, 1), (13, 1, 3), (13, 1, 4), (14, 2, 3), (14, 2, 4), (18, 1, 3)');
        $db->exec("INSERT INTO user_auth_group (id, name, enabled, policy_graphs, policy_trees, policy_hosts, policy_graph_templates) VALUES
            (1, 'open', 'on', 1, 1, 1, 1), (2, 'disabled', '', 1, 1, 1, 1), (3, 'restricted', 'on', 2, 1, 2, 2)");
        $db->exec('INSERT INTO user_auth_group_members (group_id, user_id) VALUES (1, 16), (2, 17), (3, 19)');
        $db->exec('INSERT INTO user_auth_group_perms (group_id, item_id, type) VALUES (3, 3, 1), (3, 1, 3), (3, 2, 4)');
        self::assertNotFalse(file_put_contents($this->directory . '/bin/graph-parity-probe.php', <<<'PROBE'
            <?php
            require __DIR__ . '/../include/cli_check.php';
            $pairs = json_decode((string) stream_get_contents(STDIN), true, 4, JSON_THROW_ON_ERROR);
            $allowed = [];
            foreach ($pairs as [$user, $graph]) {
                $allowed[$user . ':' . $graph] = (bool) is_graph_allowed($graph, $user);
            }
            echo 'PARITY=' . json_encode($allowed), PHP_EOL;
            PROBE));
    }

    protected function tearDown(): void
    {
        $this->uninstallLegacy();
    }

    /** @return iterable<string, array{int}> */
    public static function modes(): iterable
    {
        yield 'permissive' => [1];
        yield 'restrictive' => [2];
        yield 'device based' => [3];
        yield 'graph template based' => [4];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('modes')]
    public function testTheVoterSeesExactlyTheGraphsIsGraphAllowedAdmits(int $mode): void
    {
        $this->database->prepare("INSERT INTO settings (name, value) VALUES ('graph_auth_method', ?)")->execute([(string) $mode]);
        $pairs = [];
        foreach (self::USERS as $user) {
            foreach (self::GRAPHS as $graph) {
                $pairs[] = [$user, $graph];
            }
        }
        $probe = $this->runLegacyScript('graph-parity-probe.php', json_encode($pairs, JSON_THROW_ON_ERROR));
        $lines = preg_grep('/^PARITY=/', explode("\n", $probe->getOutput()));
        self::assertCount(1, $lines, $probe->getOutput() . $probe->getErrorOutput());
        $legacy = json_decode(substr((string) reset($lines), 7), true, 4, JSON_THROW_ON_ERROR);

        preg_match('/host=([^;]+)/', $this->installationDsn(), $host);
        preg_match('/port=(\d+)/', $this->installationDsn(), $port);
        $graphs = DriverManager::getConnection(['driver' => 'pdo_mysql', 'host' => $host[1] ?? '127.0.0.1', 'port' => (int) ($port[1] ?? 3306),
            'dbname' => $this->schema, 'user' => getenv('KADUPUL_TEST_MYSQL_ADMIN_USER') ?: 'root', 'password' => getenv('KADUPUL_TEST_MYSQL_ADMIN_PASSWORD') ?: '']);
        $access = new LegacyResourceAccess($this->createStub(DatabaseConnection::class), $graphs);
        $voter = [];
        foreach ($pairs as [$user, $graph]) {
            $voter[$user . ':' . $graph] = $access->canViewGraph($user, $graph);
        }

        self::assertSame($legacy, $voter);
        // Each mode admits some graphs and refuses others, so neither side is trivially constant.
        self::assertContains(true, $voter);
        self::assertContains(false, $voter);
    }
}
