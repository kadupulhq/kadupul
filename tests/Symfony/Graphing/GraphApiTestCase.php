<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Graphing;

use Kadupul\Tests\IdentityAccess\ApiTestCase;

/** Eight graphs: of two devices, a deleted one, a missing one and none. */
abstract class GraphApiTestCase extends ApiTestCase
{
    protected const array TABLES = [...parent::TABLES, 'host', 'graph_local', 'graph_templates', 'graph_templates_graph', 'user_auth_perms', 'user_auth_group_perms'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->database->insert('user_auth_realm', ['user_id' => 1, 'realm_id' => 7]);
        foreach ([1 => '', 2 => '', 3 => 'on'] as $id => $deleted) {
            $this->database->insert('host', ['id' => $id, 'description' => "device $id", 'hostname' => "192.0.2.$id", 'deleted' => $deleted, 'snmp_community' => 'secret-community']);
        }
        $this->database->insert('graph_templates', ['id' => 10, 'name' => 'Traffic']);
        $this->database->insert('graph_templates', ['id' => 20, 'name' => 'Load']);
        foreach ([1 => [1, 10], [2, 20], [3, 10], [0, 10], [0, 0], [99, 20], [1, 20], [2, 10]] as $id => [$device, $template]) {
            $this->database->insert('graph_local', ['id' => $id, 'host_id' => $device, 'graph_template_id' => $template]);
            $this->database->insert('graph_templates_graph', ['local_graph_id' => $id, 'graph_template_id' => $template, 'title' => 'raw |host_description|', 'title_cache' => 'Graph ' . $id, 'width' => 700, 'height' => 200]);
        }
    }

    /**
     * An account whose policies are its own, or those of a group while its own deny everything.
     *
     * @param array<int, int> $exceptions item by permission type
     */
    protected function account(int $id, string $holder, int $graphs, int $devices, int $templates, array $exceptions = []): void
    {
        // The cheapest hash: a test adds dozens of accounts.
        $this->database->insert('user_auth', ['id' => $id, 'username' => 'account ' . $id, 'realm' => 0, 'password' => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]), 'enabled' => 'on', 'login_opts' => 1]);
        $this->database->insert('user_auth_realm', ['user_id' => $id, 'realm_id' => 7]);
        $policies = ['policy_graphs' => $graphs, 'policy_hosts' => $devices, 'policy_graph_templates' => $templates];
        $own = $holder === 'account';
        $this->database->update('user_auth', $own ? $policies : array_fill_keys(array_keys($policies), 2), ['id' => $id]);
        if (!$own) {
            $this->database->insert('user_auth_group', $policies + ['id' => $id, 'name' => 'group ' . $id, 'enabled' => $holder === 'group' ? 'on' : '']);
            $this->database->insert('user_auth_group_members', ['group_id' => $id, 'user_id' => $id]);
        }
        foreach ($exceptions as $type => $item) {
            $this->database->insert($own ? 'user_auth_perms' : 'user_auth_group_perms', [$own ? 'user_id' : 'group_id' => $id, 'item_id' => $item, 'type' => $type]);
        }
    }
}
