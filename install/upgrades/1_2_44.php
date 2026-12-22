<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

/**
 * Widen foreign-key-like columns referencing graph_tree_items.id so they match
 * its bigint(20) unsigned type.
 *
 * automation_tree_rules.tree_item_id was mediumint(8) unsigned (clamping above
 * 16777215), while reports_items.branch_id and settings_tree.graph_tree_item_id
 * were int(10) unsigned (clamping above 4294967295). Columns already widened are
 * skipped without issuing DDL so reruns and fresh installs are no-ops. Any read
 * failure, negative value, or failed ALTER stops the upgrade before the version
 * is recorded.
 */
function upgrade_to_1_2_44(): void
{
    upgrade_widen_tree_item_id_columns();
}

function upgrade_widen_tree_item_id_columns(): void
{
    require_once dirname(__DIR__) . '/id_columns.php';

    db_install_widen_id_columns(array(
        array('automation_tree_rules', 'tree_item_id', 'bigint', "bigint(20) unsigned NOT NULL DEFAULT '0'"),
        array('reports_items', 'branch_id', 'bigint', "bigint(20) unsigned NOT NULL DEFAULT '0'"),
        array('settings_tree', 'graph_tree_item_id', 'bigint', "bigint(20) unsigned NOT NULL default '0'"),
    ));
}
