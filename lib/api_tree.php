<?php

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

/* api_tree_lock - locks a tree for editing
 * @arg $tree_id - the tree id
 * @arg $user_id - the user id
 * @arg $web - is this a web operation
 * @returns - null unless in $web, in which case it redirects to the page */
function api_tree_lock($tree_id, $user_id = 0, $web = true)
{
    /* ================= input validation ================= */
    input_validate_input_number($tree_id);
    input_validate_input_number($user_id);
    /* ==================================================== */

    db_execute_prepared(
        'UPDATE graph_tree
		SET `locked` = 1, locked_date = NOW(), last_modified = NOW(), modified_by = ?
		WHERE id = ?',
        array($user_id, $tree_id)
    );
}

/* api_tree_unlock - unlocks a locked tree that has been locked for editing
 * @arg $tree_id - the tree id
 * @arg $user_id - the user id
 * @arg $web - is this a web operation
 * @returns - null unless in $web, in which case it redirects to the page */
function api_tree_unlock($tree_id, $user_id = 0, $web = true)
{
    /* ================= input validation ================= */
    input_validate_input_number($tree_id);
    input_validate_input_number($user_id);
    /* ==================================================== */

    db_execute_prepared(
        'UPDATE graph_tree
		SET `locked` = 0, last_modified = NOW(), modified_by = ?
		WHERE id = ?',
        array($user_id, $tree_id)
    );
}

/* api_tree_node_access - whether the current user may change the nodes of a tree.
 * An out-of-range id is refused as bad input before is_tree_allowed(), which
 * caches its answer in the session and reads the database.
 * @arg $tree_id - The tree to be changed
 * @arg $function - The calling operation, for the log
 * @returns - true when the tree id is valid and the user may access it */
function api_tree_node_access($tree_id, $function)
{
    if (!is_numeric($tree_id) || $tree_id <= 0) {
        cacti_log("ERROR: Invalid TreeID: '$tree_id', Function $function", false);

        return false;
    }

    if (!is_tree_allowed($tree_id)) {
        cacti_log("SECURITY: User is not permitted to modify TreeID:'$tree_id', Function $function", false, 'AUTH');

        return false;
    }

    return true;
}

/* api_tree_branch_in_tree - whether a branch id names an item of the given tree.
 * Node requests carry the tree and its branches separately, so a branch from
 * a tree the user may not access must not be used as a parent or a source.
 * @arg $tree_id - The tree that is being changed
 * @arg $leaf_id - The branch id, 0 for the tree root
 * @returns - true for the root or an item of $tree_id */
function api_tree_branch_in_tree($tree_id, $leaf_id)
{
    if ($leaf_id == 0) {
        return true;
    }

    return db_fetch_cell_prepared(
        'SELECT COUNT(*)
		FROM graph_tree_items
		WHERE id = ?
		AND graph_tree_id = ?',
        array($leaf_id, $tree_id)
    ) > 0;
}

/* api_tree_is_header_branch - whether a branch id is root (0) or a titled header branch in $tree_id. */
function api_tree_is_header_branch($tree_id, $leaf_id)
{
    if ($leaf_id == 0) {
        return true;
    }

    $row = db_fetch_row_prepared(
        'SELECT title, local_graph_id, host_id, site_id
		FROM graph_tree_items
		WHERE id = ?
		AND graph_tree_id = ?',
        array($leaf_id, $tree_id)
    );

    return cacti_sizeof($row) > 0
        && $row['title'] !== null
        && trim((string) $row['title']) !== ''
        && (int) $row['local_graph_id'] === 0
        && (int) $row['host_id'] === 0
        && (int) $row['site_id'] === 0;
}

/* api_tree_creates_cycle - whether placing $branch_id under $candidate_parent_id creates a parent cycle. */
function api_tree_creates_cycle($tree_id, $branch_id, $candidate_parent_id)
{
    $branch_id           = (int) $branch_id;
    $candidate_parent_id = (int) $candidate_parent_id;

    if ($branch_id <= 0 || $candidate_parent_id <= 0) {
        return false;
    }

    if ($branch_id === $candidate_parent_id) {
        return true;
    }

    $visited = array($branch_id => true);
    $current = $candidate_parent_id;

    while ($current > 0) {
        if (isset($visited[$current])) {
            return true;
        }

        $visited[$current] = true;
        $row = db_fetch_row_prepared(
            'SELECT parent
			FROM graph_tree_items
			WHERE id = ?
			AND graph_tree_id = ?',
            array($current, $tree_id)
        );

        if (!cacti_sizeof($row)) {
            return true;
        }

        $current = (int) $row['parent'];
    }

    return false;
}

/* api_tree_compact_siblings - renumbers direct children of $parent_id densely 1..N in deterministic order. */
function api_tree_compact_siblings($tree_id, $parent_id)
{
    $siblings = db_fetch_assoc_prepared(
        'SELECT id
		FROM graph_tree_items
		WHERE graph_tree_id = ?
		AND parent = ?
		ORDER BY position ASC, id ASC',
        array($tree_id, $parent_id)
    );

    if (cacti_sizeof($siblings)) {
        $seq = 1;
        foreach ($siblings as $sibling) {
            db_execute_prepared(
                'UPDATE graph_tree_items
				SET position = ?
				WHERE id = ?
				AND graph_tree_id = ?',
                array($seq, $sibling['id'], $tree_id)
            );
            $seq++;
        }
    }
}

/* api_tree_copy_node - given a tree id, a new node location,
 * it's original paren, make a copy of the prior node.
 * @arg $tree_id - The name of the lock to be created
 * @arg $node_id - The node to be copied
 * @arg $new_parent - The new parent of the copied node
 * @arg $new_position - The manual position of the copied node
 * @returns - json encoded new location information */
function api_tree_copy_node($tree_id, $node_id, $new_parent, $new_position)
{
    input_validate_input_number($tree_id);
    input_validate_input_number($new_position);

    if (!api_tree_node_access($tree_id, 'copy_node')) {
        return;
    }

    $data  = api_tree_parse_node_data($node_id);
    $pdata = api_tree_parse_node_data($new_parent);

    if (!isset($data['host']) && !isset($data['graph'])) {
        cacti_log('ERROR: Copy node requires either a host or a graph, Function copy_node', false);
        return;
    }

    if (isset($data['host']) && ($data['host'] < 0 || !is_numeric($data['host']))) {
        cacti_log('ERROR: Copy node host data invalid, Function copy_node', false);
        return;
    } elseif (isset($data['site']) && ($data['site'] < 0 || !is_numeric($data['site']))) {
        cacti_log('ERROR: Copy node site data invalid, Function copy_node', false);
        return;
    } elseif (isset($data['graph']) && ($data['graph'] < 0 || !is_numeric($data['graph']))) {
        cacti_log('ERROR: Copy node graph data invalid, Function copy_node', false);
        return;
    }

    if (!isset($pdata['leaf_id']) || $pdata['leaf_id'] < 0 || !is_numeric($pdata['leaf_id'])) {
        cacti_log('ERROR: Copy node parent data invalid, Function copy_node', false);
        return;
    }

    if (!api_tree_branch_in_tree($tree_id, $pdata['leaf_id']) || !api_tree_branch_in_tree($tree_id, $data['leaf_id'])) {
        cacti_log("SECURITY: Copy node branch is not part of TreeID:'$tree_id', Function copy_node", false, 'AUTH');
        return;
    }

    if (!api_tree_is_header_branch($tree_id, $pdata['leaf_id'])) {
        cacti_log("ERROR: Copy node destination BranchID:'" . (int) $pdata['leaf_id'] . "' is not a header branch, Function copy_node", false);
        return;
    }

    if ($data['host'] <= 0 && $data['graph'] <= 0 && $data['site'] <= 0) {
        cacti_log('ERROR: Copy node requires a site, host, or graph, Function copy_node', false);
        return;
    }

    if ($data['host'] > 0 && !is_device_allowed($data['host'])) {
        cacti_log("SECURITY: User is not permitted to copy DeviceID:'" . (int) $data['host'] . "', Function copy_node", false, 'AUTH');
        return;
    }

    if ($data['graph'] > 0 && !is_graph_allowed($data['graph'])) {
        cacti_log("SECURITY: User is not permitted to copy GraphID:'" . (int) $data['graph'] . "', Function copy_node", false, 'AUTH');
        return;
    }

    if ($data['site'] > 0) {
        $site_exists = db_fetch_cell_prepared('SELECT id FROM sites WHERE id = ?', array($data['site']));
        if (!$site_exists) {
            cacti_log("ERROR: Copy node SiteID:'" . (int) $data['site'] . "' does not exist, Function copy_node", false);
            return;
        }
    }

    // Check to see if the node already exists
    $title = '';
    if ($data['host'] > 0) {
        $exists = db_fetch_cell_prepared(
            'SELECT id
			FROM graph_tree_items
			WHERE parent = ?
			AND graph_tree_id = ?
			AND host_id = ?',
            array($pdata['leaf_id'], $tree_id, $data['host'])
        );

        if ($exists) {
            print 'tbranch:' . $exists;
            return;
        }
    } elseif ($data['graph'] > 0) {
        $exists = db_fetch_cell_prepared(
            'SELECT id
			FROM graph_tree_items
			WHERE parent = ?
			AND graph_tree_id = ?
			AND local_graph_id = ?',
            array($pdata['leaf_id'], $tree_id, $data['graph'])
        );

        if ($exists) {
            print 'tbranch:' . $exists;
            return;
        }
    } elseif ($data['site'] > 0) {
        $exists = db_fetch_cell_prepared(
            'SELECT id
			FROM graph_tree_items
			WHERE parent = ?
			AND graph_tree_id = ?
			AND site_id = ?',
            array($pdata['leaf_id'], $tree_id, $data['site'])
        );

        if ($exists) {
            print 'tbranch:' . $exists;
            return;
        }
    }

    $siblings = db_fetch_assoc_prepared(
        'SELECT id
		FROM graph_tree_items
		WHERE parent = ?
		AND graph_tree_id = ?
		ORDER BY position ASC, id ASC',
        array($pdata['leaf_id'], $tree_id)
    );
    $insert_index = max(0, min((int) $new_position, cacti_sizeof($siblings)));

    $save = array();
    $save['parent']             = $pdata['leaf_id'];
    $save['position']           = $insert_index + 1;
    $save['graph_tree_id']      = $tree_id;
    $save['local_graph_id']     = $data['graph'];
    $save['host_id']            = $data['host'];
    $save['site_id']            = $data['site'];
    $save['host_grouping_type'] = 1;
    $save['sort_children_type'] = TREE_ORDERING_INHERIT;
    $save['title']              = $title;

    $id = sql_save($save, 'graph_tree_items');

    if ($id) {
        $ordered_ids = array_map(static fn(array $row): int => (int) $row['id'], is_array($siblings) ? $siblings : array());
        array_splice($ordered_ids, $insert_index, 0, array((int) $id));
        foreach ($ordered_ids as $idx => $item_id) {
            db_execute_prepared(
                'UPDATE graph_tree_items SET position = ? WHERE id = ? AND graph_tree_id = ?',
                array($idx + 1, $item_id, $tree_id)
            );
        }
    }

    api_tree_sort_branch($id, $tree_id);

    /**
     * Save the last time a tree branch was created/updated
     * for Caching.
     */
    set_config_option('time_last_change_branch', time());

    header('Content-Type: application/json; charset=utf-8');
    print json_encode(array('id' => 'tbranch:' . $id));
}

/* api_tree_get_lock - given a lock name, placed a timed lock on the database.
 * This function allows simulating transactions in an MyISAM database.
 * @arg $lockname - The name of the lock to be created
 * @returns - true depending on outcome */
function api_tree_get_lock($lockname, $timeout = 10)
{
    input_validate_input_number($timeout);

    $lockname = sanitize_search_string($lockname);

    $count = 0;

    while ($count < 5) {
        if (register_process_start('tree_lock', $lockname, 0, $timeout)) {
            return true;
        } else {
            $count++;
            sleep(1);
        }
    }

    return false;
}

/* api_tree_release_lock - given a lock name, release that lock.
 * This function allows simulating transactions in an MyISAM database.
 * @arg $lockname - The name of the lock to be released
 * @returns - true or false depending on outcome */
function api_tree_release_lock($lockname)
{
    unregister_process('tree_lock', $lockname, 0);
}

/* api_tree_create_node - given a tree, a destination leaf_id, order position, and title, create a branch/leaf.
 * @arg $tree_id - The tree to remove from
 * @arg $node_id - The branch/leaf to place the new branch/leaf
 * @arg $title - The new branch/leaf title
 * @returns - json encoded new leaf information */
function api_tree_create_node($tree_id, $node_id, $position, $title = '')
{
    input_validate_input_number($tree_id);
    input_validate_input_number($position);

    if (!api_tree_node_access($tree_id, 'create_node')) {
        return false;
    }

    $title = trim((string) $title);
    if ($title === '') {
        $title = __('New Branch');
    }

    $data  = api_tree_parse_node_data($node_id);

    if ($data['leaf_id'] < 0) {
        cacti_log("ERROR: Invalid BranchID: '" . (isset($data['leaf_id']) ? $data['leaf_id'] : '-') . "', Function create_node", false);
        return;
    }

    if (!api_tree_branch_in_tree($tree_id, $data['leaf_id'])) {
        cacti_log("SECURITY: Parent BranchID:'" . $data['leaf_id'] . "' is not part of TreeID:'$tree_id', Function create_node", false, 'AUTH');
        return false;
    }

    if (!api_tree_is_header_branch($tree_id, $data['leaf_id'])) {
        cacti_log("ERROR: Parent BranchID:'" . (int) $data['leaf_id'] . "' is not a header branch in TreeID:'$tree_id', Function create_node", false);
        return false;
    }

    $i     = 0;
    $found = false;
    $orig  = $title;

    while (true) {
        $title = $orig . ($found ? ' (' . $i . ')' : '');
        $exists_id = api_tree_branch_exists($tree_id, $data['leaf_id'], $title);

        if ($exists_id == false) {
            break;
        } else {
            $found = true;
            $i++;
        }
    }

    /* watch out for monkey business */
    input_validate_input_number($data['leaf_id']);

    $siblings = db_fetch_assoc_prepared(
        'SELECT id
		FROM graph_tree_items
		WHERE parent = ?
		AND graph_tree_id = ?
		ORDER BY position ASC, id ASC',
        array($data['leaf_id'], $tree_id)
    );
    $insert_index = max(0, min((int) $position, cacti_sizeof($siblings)));

    $save = array();
    $save['parent']             = $data['leaf_id'];
    $save['position']           = $insert_index + 1;
    $save['graph_tree_id']      = $tree_id;
    $save['local_graph_id']     = 0;
    $save['host_id']            = 0;
    $save['site_id']            = 0;
    $save['host_grouping_type'] = 1;
    $save['sort_children_type'] = TREE_ORDERING_INHERIT;
    $save['title']              = $title;

    $id = sql_save($save, 'graph_tree_items');

    if ($id) {
        $ordered_ids = array_map(static fn(array $row): int => (int) $row['id'], is_array($siblings) ? $siblings : array());
        array_splice($ordered_ids, $insert_index, 0, array((int) $id));
        foreach ($ordered_ids as $idx => $item_id) {
            db_execute_prepared(
                'UPDATE graph_tree_items SET position = ? WHERE id = ? AND graph_tree_id = ?',
                array($idx + 1, $item_id, $tree_id)
            );
        }
    }

    api_tree_sort_branch($id, $tree_id);

    /**
     * Save the last time a tree branch was created/updated
     * for Caching.
     */
    set_config_option('time_last_change_branch', time());

    header('Content-Type: application/json; charset=utf-8');
    print json_encode(array('id' => 'tbranch:' . $id, 'text' => $title));
}

/* api_tree_branch_exists - given a tree, parent branch, and a title, will check for a branch
 * @arg $tree_id - The tree_id to search
 * @arg $parent - The parent leaf_id to search
 * @arg $title - The branch name to search for
 * @returns - the id of the branch if it exists */
function api_tree_branch_exists($tree_id, $parent, $title)
{
    $id = db_fetch_cell_prepared(
        'SELECT id
		FROM graph_tree_items
		WHERE graph_tree_id = ?
		AND parent = ?
		AND title = ?',
        array($tree_id, $parent, $title)
    );

    if ($id > 0) {
        return $id;
    } else {
        return false;
    }
}

/* api_tree_site_exists - given a tree, parent branch, and a host_id, will check host on that branch
 * @arg $tree_id - The tree_id to search
 * @arg $parent - The parent leaf_id to search
 * @arg $site_id - The host_id to search for
 * @returns - the id of the leaf if it exists */
function api_tree_site_exists($tree_id, $parent, $site_id)
{
    $id = db_fetch_cell_prepared(
        'SELECT id
		FROM graph_tree_items
		WHERE graph_tree_id = ?
		AND parent = ?
		AND site_id = ?',
        array($tree_id, $parent, $site_id)
    );

    if ($id > 0) {
        return $id;
    } else {
        return false;
    }
}

/* api_tree_host_exists - given a tree, parent branch, and a host_id, will check host on that branch
 * @arg $tree_id - The tree_id to search
 * @arg $parent - The parent leaf_id to search
 * @arg $host_id - The host_id to search for
 * @returns - the id of the leaf if it exists */
function api_tree_host_exists($tree_id, $parent, $host_id)
{
    $id = db_fetch_cell_prepared(
        'SELECT id
		FROM graph_tree_items
		WHERE graph_tree_id = ?
		AND parent = ?
		AND host_id = ?',
        array($tree_id, $parent, $host_id)
    );

    if ($id > 0) {
        return $id;
    } else {
        return false;
    }
}

/* api_tree_graph_exists - given a tree, parent branch, and a local_graph_id, will check graph on that branch
 * @arg $tree_id - The tree_id to search
 * @arg $parent - The parent leaf_id to search
 * @arg $local_graph_id - The local_graph_id to search for
 * @returns - the id of the leaf if it exists */
function api_tree_graph_exists($tree_id, $parent, $local_graph_id)
{
    $id = db_fetch_cell_prepared(
        'SELECT id
		FROM graph_tree_items
		WHERE graph_tree_id = ?
		AND parent = ?
		AND local_graph_id = ?',
        array($tree_id, $parent, $local_graph_id)
    );

    if ($id > 0) {
        return $id;
    } else {
        return false;
    }
}

/* api_tree_delete - given a tree and a branch/leaf, delete the node and it's content
 * @arg $tree_id - The tree to remove from
 * @arg $leaf_id - The branch to remove
 * @returns - null */
function api_tree_delete_node($tree_id, $node_id)
{
    input_validate_input_number($tree_id);

    if (!api_tree_node_access($tree_id, 'delete_node')) {
        return;
    }

    if (empty($node_id)) {
        cacti_log("ERROR: Invalid NodeID: '$node_id', Function delete_node", false);
        return;
    }

    $data  = api_tree_parse_node_data($node_id);

    if (isset($data['leaf_id']) && $data['leaf_id'] > 0) {
        $row = db_fetch_row_prepared(
            'SELECT id, parent
			FROM graph_tree_items
			WHERE graph_tree_id = ?
			AND id = ?',
            array($tree_id, $data['leaf_id'])
        );

        if (!cacti_sizeof($row)) {
            return;
        }

        $deleted_ids = array((int) $data['leaf_id'] => true);
        api_tree_delete_node_content($tree_id, (int) $data['leaf_id'], $deleted_ids);

        db_execute_prepared(
            'DELETE FROM graph_tree_items
			WHERE graph_tree_id = ?
			AND id = ?',
            array($tree_id, $data['leaf_id'])
        );

        $all_deleted = array_keys($deleted_ids);
        if (cacti_sizeof($all_deleted)) {
            $placeholders = implode(',', array_fill(0, count($all_deleted), '?'));
            db_execute_prepared("DELETE FROM settings_tree WHERE graph_tree_item_id IN ($placeholders)", $all_deleted);
            db_execute_prepared(
                "UPDATE automation_tree_rules SET tree_item_id = 0, enabled = '' WHERE tree_id = ? AND tree_item_id IN ($placeholders)",
                array_merge(array((int) $tree_id), $all_deleted)
            );
            db_execute_prepared(
                "UPDATE reports_items SET branch_id = 0 WHERE tree_id = ? AND branch_id IN ($placeholders)",
                array_merge(array((int) $tree_id), $all_deleted)
            );
        }

        api_tree_compact_siblings($tree_id, (int) $row['parent']);

        /**
         * Save the last time a tree branch was created/updated
         * for Caching.
         */
        set_config_option('time_last_change_branch', time());
    }
}

/* api_tree_delete_content - given a tree and a branch/leaf, recursively remove all elements
 * @arg $tree_id - The tree to remove from
 * @arg $leaf_id - The branch to remove
 * @arg $visited - Visited branch IDs for cycle safety and external reference cleanup
 * @returns - null */
function api_tree_delete_node_content($tree_id, $leaf_id, &$visited = array())
{
    $leaf_id = (int) $leaf_id;
    $visited[$leaf_id] = true;

    $children = db_fetch_assoc_prepared(
        'SELECT id
		FROM graph_tree_items
		WHERE graph_tree_id = ? AND parent = ?',
        array($tree_id, $leaf_id)
    );

    if (cacti_sizeof($children)) {
        foreach ($children as $child) {
            $child_id = (int) $child['id'];
            if (!isset($visited[$child_id])) {
                $visited[$child_id] = true;
                api_tree_delete_node_content($tree_id, $child_id, $visited);
            }

            db_execute_prepared(
                'DELETE
				FROM graph_tree_items
				WHERE graph_tree_id = ?
				AND id = ?',
                array($tree_id, $child_id)
            );

            /**
             * Save the last time a tree branch was created/updated
             * for Caching.
             */
            set_config_option('time_last_change_branch', time());
        }
    }
}

/* api_tree_move_node - given the current node information and it's new branch, move it.
 * @arg $variable - The request variable to parse
 * @returns - array of information about the variable */
function api_tree_move_node($tree_id, $node_id, $new_parent, $new_position)
{
    input_validate_input_number($tree_id);
    input_validate_input_number($new_position);

    if (!api_tree_node_access($tree_id, 'move_node')) {
        return;
    }

    if (empty($node_id)) {
        cacti_log("ERROR: Invalid NodeID: '$node_id', Function move_node", false);
        return;
    }

    if (empty($new_parent)) {
        cacti_log("ERROR: Invalid Parent Node '$new_parent' for NodeID: '$node_id', Function move_node", false);
        return;
    } elseif ($new_parent == '#') {
        $pdata['leaf_id'] = 0;
    } else {
        $pdata = api_tree_parse_node_data($new_parent);
    }

    $data  = api_tree_parse_node_data($node_id);

    // Root items of every tree share parent 0, so the node and its parent must both belong to this tree.
    if (empty($data['leaf_id']) || !api_tree_branch_in_tree($tree_id, $data['leaf_id'])) {
        cacti_log("SECURITY: BranchID:'" . $data['leaf_id'] . "' is not part of TreeID:'$tree_id', Function move_node", false, 'AUTH');
        return;
    }

    if (!api_tree_branch_in_tree($tree_id, $pdata['leaf_id'])) {
        cacti_log("SECURITY: Parent BranchID:'" . $pdata['leaf_id'] . "' is not part of TreeID:'$tree_id', Function move_node", false, 'AUTH');
        return;
    }

    if (!api_tree_is_header_branch($tree_id, $pdata['leaf_id'])) {
        cacti_log("ERROR: Destination Parent BranchID:'" . (int) $pdata['leaf_id'] . "' is not a header branch, Function move_node", false);
        return;
    }

    if (api_tree_creates_cycle($tree_id, $data['leaf_id'], $pdata['leaf_id'])) {
        cacti_log("ERROR: Cannot move BranchID:'" . (int) $data['leaf_id'] . "' under itself or a descendant, Function move_node", false);
        return;
    }

    if (isset($data['leaf_id']) && $data['leaf_id'] > 0 && isset($pdata['leaf_id']) && $pdata['leaf_id'] >= 0) {
        $old_parent = (int) $data['parent'];
        $dest_parent = (int) $pdata['leaf_id'];
        $moving_id = (int) $data['leaf_id'];

        $siblings = db_fetch_assoc_prepared(
            'SELECT id
			FROM graph_tree_items
			WHERE parent = ?
			AND graph_tree_id = ?
			AND id != ?
			ORDER BY position ASC, id ASC',
            array($dest_parent, $tree_id, $moving_id)
        );
        $ordered_ids = array_map(static fn(array $row): int => (int) $row['id'], is_array($siblings) ? $siblings : array());
        $insert_index = max(0, min((int) $new_position, count($ordered_ids)));
        array_splice($ordered_ids, $insert_index, 0, array($moving_id));

        foreach ($ordered_ids as $idx => $item_id) {
            if ($item_id === $moving_id) {
                db_execute_prepared(
                    'UPDATE graph_tree_items SET parent = ?, position = ? WHERE id = ? AND graph_tree_id = ?',
                    array($dest_parent, $idx + 1, $item_id, $tree_id)
                );
            } else {
                db_execute_prepared(
                    'UPDATE graph_tree_items SET position = ? WHERE id = ? AND graph_tree_id = ?',
                    array($idx + 1, $item_id, $tree_id)
                );
            }
        }

        if ($old_parent !== $dest_parent) {
            api_tree_compact_siblings($tree_id, $old_parent);
            $old_child = db_fetch_cell_prepared(
                'SELECT id FROM graph_tree_items WHERE graph_tree_id = ? AND parent = ? ORDER BY position ASC, id ASC LIMIT 1',
                array($tree_id, $old_parent)
            );
            if (!empty($old_child)) {
                api_tree_sort_branch($old_child, $tree_id);
            }
        }

        /**
         * Save the last time a tree branch was created/updated
         * for Caching.
         */
        set_config_option('time_last_change_branch', time());

        api_tree_sort_branch($moving_id, $tree_id);
    } else {
        cacti_log('Invalid Source Destination Branches, Function move_node', false);
    }

    return;
}

/* api_tree_parse_node_data - given the node information parse into a branch, parent, host, graph array
 * @arg $variable - The request variable to parse
 * @returns - array of information about the variable */
function api_tree_parse_node_data($variable)
{
    // Initialize some variables
    $leaf_id   = 0;
    $graph_id  = 0;
    $host_id   = 0;
    $site_id   = 0;

    if ($variable != '#') {
        // Process the 'id' variable
        $ndata   = explode('_', $variable);
        if (cacti_sizeof($ndata)) {
            foreach ($ndata as $data) {
                list($type, $tid) = explode(':', $data);

                /* watch out for monkey business */
                input_validate_input_number($tid);

                switch ($type) {
                    case 'tbranch':
                        $leaf_id  = $tid;
                        break;
                    case 'tgraph':
                        $graph_id = $tid;
                        break;
                    case 'thost':
                        $host_id  = $tid;
                        break;
                    case 'tsite':
                        $site_id  = $tid;
                        break;
                }
            }
        }
    }

    if ($leaf_id > 0) {
        $parent = db_fetch_cell_prepared(
            'SELECT parent
			FROM graph_tree_items
			WHERE id = ?',
            array($leaf_id)
        );
    } else {
        $parent = '0';
    }

    return array('leaf_id' => $leaf_id, 'graph' => $graph_id, 'host' => $host_id, 'site' => $site_id, 'parent' => $parent);
}

/* api_tree_rename_node - given the tree and the node information rename the tree branch/leaf.
 * This function is used for editing.
 * @arg $tree_id - The id of the tree you are parsing
 * @arg $node_id - The branch/leaf id of the node to be renamed
 * @arg $title - The new branch/leaf title
 * @returns - string of the tree items in html format */
function api_tree_rename_node($tree_id, $node_id = '', $title = '')
{
    input_validate_input_number($tree_id);

    // Basic Error Checking
    if (!api_tree_node_access($tree_id, 'rename_node')) {
        header('Content-Type: application/json; charset=utf-8');
        print json_encode(array('id' => $node_id, 'result' => false));

        return;
    }

    if (empty($node_id)) {
        cacti_log("ERROR: Invalid NodeID: '" . $node_id . "', Function rename_node", false);

        header('Content-Type: application/json; charset=utf-8');
        print json_encode(array('id' => $node_id, 'result' => 'false'));

        return;
    }

    // Initialize some variables
    $leaf_id  = 0;
    $graph_id = 0;
    $host_id  = 0;
    $site_id  = 0;

    // Process the 'id' variable
    $ndata = explode('_', $node_id);
    if (cacti_sizeof($ndata)) {
        foreach ($ndata as $data) {
            if (strpos($data, ':') === false) {
                cacti_log("ERROR: Invalid NodeID: '" . $node_id . "', Function rename_node", false);

                header('Content-Type: application/json; charset=utf-8');
                print json_encode(array('id' => $node_id, 'result' => 'false'));

                return;
            }

            list($type, $tid) = explode(':', $data);

            /* watch out for monkey business */
            input_validate_input_number($tid);

            switch ($type) {
                case 'tbranch':
                    $leaf_id  = $tid;
                    break;
                case 'tsite':
                    $site_id = $tid;
                    break;
                case 'tgraph':
                    $graph_id = $tid;
                    break;
                case 'thost':
                    $host_id  = $tid;
                    break;
            }
        }
    }

    $title = trim((string) $title);
    if ($title === '') {
        cacti_log("ERROR: Empty branch title for NodeID: '" . $node_id . "', Function rename_node", false);

        header('Content-Type: application/json; charset=utf-8');
        print json_encode(array('id' => $node_id, 'result' => 'false'));

        return;
    }

    if (isset($leaf_id) && $leaf_id > 0) {
        if ($host_id > 0 || $graph_id > 0 || $site_id > 0) {
            // Ignore.  Need to customize context
        } else {
            db_execute_prepared(
                'UPDATE graph_tree_items
				SET title = ?
				WHERE graph_tree_id = ?
				AND id = ?
				AND local_graph_id = 0
				AND host_id = 0
				AND site_id = 0',
                array($title, $tree_id, $leaf_id)
            );
            set_config_option('time_last_change_branch', time());
        }
    }

    header('Content-Type: application/json; charset=utf-8');
    print json_encode(array('id' => $node_id, 'result' => 'true'));
}

/* api_tree_get_main - given the tree and the parent node information return tree elements.
 * This function is used for graphing.
 * @arg $tree_id - The id of the tree you are parsing
 * @arg $parent - The parent id of the branch/leaf
 * @returns - string of the tree items in html format */
function api_tree_get_main($tree_id, $parent = 0)
{
    $is_root = false;
    if ($parent == -1) {
        $parent  = 0;
        $is_root = true;

        if ($tree_id > 0) {
            $name = db_fetch_cell_prepared(
                'SELECT name
				FROM graph_tree
				WHERE id = ?',
                array($tree_id)
            );

            print "<ul><li class='jstree-closed' id='tree_anchor-$tree_id' data-jstree='{ \"type\" : \"tree\" }'><a href='" . html_escape('graph_view.php?action=tree&node=tree_anchor-' . $tree_id) . "'>" . html_escape($name) . "</a>\n";

            $hierarchy = draw_dhtml_tree_level_graphing($tree_id, $parent);

            if (cacti_sizeof($hierarchy)) {
                foreach ($hierarchy as $h) {
                    print $h;
                }
            }
        } else {
            $hierarchy = draw_dhtml_tree_level_graphing($tree_id, $parent);

            if (cacti_sizeof($hierarchy)) {
                foreach ($hierarchy as $h) {
                    print $h;
                }
            }
        }
    } else {
        $hierarchy = draw_dhtml_tree_level_graphing($tree_id, $parent);

        if (cacti_sizeof($hierarchy)) {
            foreach ($hierarchy as $h) {
                print $h;
            }
        }
    }

    if ($is_root) {
        print "</li></ul>\n";
    }
}

/* api_tree_get_node - given the tree and the node information return tree elements
 * @arg $tree_id - The id of the tree you are parsing
 * @arg $node_id - The encoded node id of the branch/leaf
 * @arg $editing - The determine if we are building a user tree or a tree for editing
 * @returns - string of the tree items in html format */
function api_tree_get_node($tree_id, $node_id, $editing = false)
{
    if ($node_id == '#') {
        $hierarchy = draw_dhtml_tree_level($tree_id, 0, $editing);
    } else {
        $data  = api_tree_parse_node_data($node_id);
        $id    = $data['leaf_id'];

        input_validate_input_number($id);
        $hierarchy = draw_dhtml_tree_level($tree_id, $id, $editing);
    }

    if (cacti_sizeof($hierarchy)) {
        foreach ($hierarchy as $h) {
            print $h;
        }
    }
}

/** api_tree_item_save - saves the tree object and then resorts the tree
 * @arg $id - the leaf_id for the object
 * @arg $tree_id - the tree id for the object
 * @arg $type - the item type graph, host, leaf
 * @arg $parent_tree_item_id - The parent leaf for the object
 * @arg $title - The leaf title in the case of a leaf
 * @arg $local_graph_id - The graph id in the case of a graph
 * @arg $host_id - The host id in the case of a graph
 * @arg $site_id - The site id in the case of a graph
 * @arg $host_grouping_type - The sort order for the host under expanded hosts
 * @arg $sort_children_type - The sort type in the case of a leaf
 * @arg $propagate_changes - Whether the changes should be cascaded through all children
 * @returns - boolean true or false depending on the outcome of the operation */
function api_tree_item_save(
    $id,
    $tree_id,
    $type,
    $parent_tree_item_id,
    $title,
    $local_graph_id,
    $host_id,
    $site_id,
    $host_grouping_type,
    $sort_children_type,
    $propagate_changes
) {
    global $database_sessions, $database_hostname, $database_port, $database_default;
    $connection = $database_sessions["$database_hostname:$database_port:$database_default"] ?? null;
    if (!$connection instanceof PDO) {
        return false;
    }
    $owns_transaction = !$connection->inTransaction();
    if ($owns_transaction && !db_begin_transaction($connection)) {
        return false;
    }
    try {
        if (!db_fetch_cell_prepared('SELECT id FROM graph_tree WHERE id = ? FOR UPDATE', array($tree_id))) {
            return false;
        }
        $result = api_tree_item_save_locked(
            $id,
            $tree_id,
            $type,
            $parent_tree_item_id,
            $title,
            $local_graph_id,
            $host_id,
            $site_id,
            $host_grouping_type,
            $sort_children_type,
            $propagate_changes
        );
        if ($owns_transaction && $result && !db_commit_transaction($connection)) {
            return false;
        }
        return $result;
    } finally {
        if ($owns_transaction && $connection->inTransaction()) {
            db_rollback_transaction($connection);
        }
    }
}

// Shared with Symfony placement: lock the tree before checking for duplicates.
function api_tree_item_save_locked(
    $id,
    $tree_id,
    $type,
    $parent_tree_item_id,
    $title,
    $local_graph_id,
    $host_id,
    $site_id,
    $host_grouping_type,
    $sort_children_type,
    $propagate_changes
) {
    global $config;

    input_validate_input_number($tree_id);
    input_validate_input_number($parent_tree_item_id);
    if (!empty($id)) {
        input_validate_input_number($id);
    }
    if (db_fetch_cell_prepared('SELECT id FROM graph_tree WHERE id = ?', array($tree_id)) === false) {
        return false;
    }

    if (!empty($id) && (int) $id > 0) {
        $existing_id = db_fetch_cell_prepared(
            'SELECT id FROM graph_tree_items WHERE id = ? AND graph_tree_id = ? FOR UPDATE',
            array($id, $tree_id)
        );
        if (!$existing_id) {
            return false;
        }
        if (api_tree_creates_cycle($tree_id, (int) $id, (int) $parent_tree_item_id)) {
            return false;
        }
    }

    if ($parent_tree_item_id > 0) {
        $parent = db_fetch_row_prepared('SELECT title, local_graph_id, host_id, site_id
			FROM graph_tree_items
			WHERE id = ? AND graph_tree_id = ?', array($parent_tree_item_id, $tree_id));

        if (!cacti_sizeof($parent) || $parent['title'] === '' || $parent['title'] === null
            || trim((string) $parent['title']) === ''
            || $parent['local_graph_id'] > 0 || $parent['host_id'] > 0 || $parent['site_id'] > 0) {
            return false;
        }
    }

    //api_tree_get_lock('tree-lock', 10);

    //api_tree_get_lock('tree-lock', 10);

    if ($local_graph_id > 0) {
        $exists = db_fetch_cell_prepared(
            'SELECT id
			FROM graph_tree_items
			WHERE local_graph_id = ?
			AND parent = ?
			AND graph_tree_id = ? FOR UPDATE',
            array($local_graph_id, $parent_tree_item_id, $tree_id)
        );

        if ($exists) {
            return false;
        }
    } elseif ($site_id > 0) {
        $exists = db_fetch_cell_prepared(
            'SELECT id
			FROM graph_tree_items
			WHERE site_id = ?
			AND parent = ?
			AND graph_tree_id = ? FOR UPDATE',
            array($site_id, $parent_tree_item_id, $tree_id)
        );

        if ($exists) {
            return false;
        }
    } elseif ($host_id > 0) {
        $exists = db_fetch_cell_prepared(
            'SELECT id
			FROM graph_tree_items
			WHERE host_id = ?
			AND parent = ?
			AND graph_tree_id = ? FOR UPDATE',
            array($host_id, $parent_tree_item_id, $tree_id)
        );

        if ($exists) {
            return false;
        }
    }

    $save['id']                 = $id;
    $save['graph_tree_id']      = $tree_id;
    $save['title']              = form_input_validate($title, 'title', '', ($type == TREE_ITEM_TYPE_HEADER ? false : true), 3);
    $save['parent']             = $parent_tree_item_id;
    if (empty($id)) {
        $save['position'] = (int) db_fetch_cell_prepared(
            'SELECT COALESCE(MAX(position), 0) + 1 FROM graph_tree_items WHERE graph_tree_id = ? AND parent = ?',
            array($tree_id, $parent_tree_item_id)
        );
    }
    $save['local_graph_id']     = form_input_validate($local_graph_id, 'local_graph_id', '', true, 3);
    $save['host_id']            = form_input_validate($host_id, 'host_id', '', true, 3);
    $save['site_id']            = form_input_validate($site_id, 'site_id', '', true, 3);
    $save['host_grouping_type'] = form_input_validate($host_grouping_type, 'host_grouping_type', '', true, 3);
    $save['sort_children_type'] = form_input_validate($sort_children_type, 'sort_children_type', '', true, 3);

    $tree_item_id = 0;

    if (!is_error_message()) {
        $tree_item_id = sql_save($save, 'graph_tree_items');

        if ($tree_item_id) {
            raise_message(1);

            api_tree_sort_branch($tree_item_id, $tree_id);
        } else {
            raise_message(2);
        }

        if (empty($save['id'])) {
            /**
             * Save the last time a tree branch was created/updated
             * for Caching.
             */
            set_config_option('time_last_change_branch', time());
        }
    }

    //api_tree_release_lock('tree-lock');

    return $tree_item_id;
}

/* api_tree_get_item_type - gets the type of tree item
   @arg $tree_item_id - the id of the tree item to fetch the type for
   @returns - a string representing the type of the tree item. valid return
     values are 'header', 'graph', and 'host' */
function api_tree_get_item_type($tree_item_id)
{
    $tree_item = db_fetch_row_prepared(
        'SELECT title, local_graph_id, site_id, host_id
		FROM graph_tree_items
		WHERE id = ?',
        array($tree_item_id)
    );

    if (!cacti_sizeof($tree_item)) {
        return '';
    } elseif ($tree_item['local_graph_id'] > 0) {
        return 'graph';
    } elseif ($tree_item['site_id'] > 0) {
        return 'site';
    } elseif ($tree_item['host_id'] > 0) {
        return 'host';
    } elseif ($tree_item['title'] != '') {
        return 'header';
    }

    return '';
}

/* naturally_sort_graphs - deprecated - callback to naturally sort an array
 * This function is used to sort graphs and trees
 * @arg $a - first graph array to compare
 * @arg $b - second graph array to compare
 * @returns - the re-ordered arrays */
function naturally_sort_graphs($a, $b)
{
    return strnatcasecmp($a['title_cache'], $b['title_cache']);
}

/* api_tree_get_branch_ordering - determine the ordering of any elements owning leaf
 * This function is to assist with ordering tree items
 * @arg $leaf_id - the leaf_id of the element
 * @returns - the ordering of the parent leaf/branch */
function api_tree_get_branch_ordering($leaf_id, $visited = array())
{
    $leaf_id = (int) $leaf_id;
    if ($leaf_id <= 0 || isset($visited[$leaf_id])) {
        return 1;
    }
    $visited[$leaf_id] = true;

    $leaf = db_fetch_row_prepared('SELECT sort_children_type, parent, graph_tree_id FROM graph_tree_items WHERE id = ?', array($leaf_id));

    if (cacti_sizeof($leaf)) {
        if ($leaf['sort_children_type'] == TREE_ORDERING_INHERIT) {
            $parent = (int) $leaf['parent'];

            if ($parent > 0) {
                return api_tree_get_branch_ordering($parent, $visited);
            } else {
                return db_fetch_cell_prepared('SELECT sort_type FROM graph_tree WHERE id = ?', array($leaf['graph_tree_id']));
            }
        } else {
            return $leaf['sort_children_type'];
        }
    } else {
        return 1;
    }
}

/* api_tree_get_branch_name - determine the name of a branch leaf
 * This function is to assist with editing trees
 * @arg $tree_id - the tree id
 * @arg $leaf_id - the leaf id
 * @returns - the name of the leaf */
function api_tree_get_branch_name($tree_id, $leaf_id)
{
    return db_fetch_cell_prepared('SELECT title FROM graph_tree_items WHERE graph_tree_id = ? AND id = ?', array($tree_id, $leaf_id));
}

/* api_tree_get_branch_id - given a tree, parent, and title return the leaf_id
 * @arg $tree_id - the tree id
 * @arg $parent - the parent leaf id
 * @arg $title - the branch/leaf title
 * @returns - the name of the leaf */
function api_tree_get_branch_id($tree_id, $parent, $title)
{
    return db_fetch_cell_prepared('SELECT id FROM graph_tree_items WHERE graph_tree_id = ? AND parent = ? AND title = ?', array($tree_id, $parent, $title));
}

/* api_tree_sort_branch - sorts a branch based upon sorting rules.
 * Trees always go first, then hosts, and finally, graphs.
 * @arg $leaf_id - the leaf id
 * @arg $tree_id - the tree id
 * @returns - the name of the leaf */
function api_tree_sort_branch($leaf_id, $tree_id = 0, $lock = true, &$visited = array())
{
    static $level = 1;

    if ($lock) {
        //api_tree_get_lock('tree-lock', 10);
    }

    // Sorting will go in this order for anyone sorting:
    // Tree Branches go first, then Devices, then Graphs
    $sequence = 1;

    if (!is_numeric($leaf_id)) {
        $data  = api_tree_parse_node_data($leaf_id);
        $leaf_id  = $data['leaf_id'];
    }

    if ($leaf_id > 0) {
        $pdata   = db_fetch_row_prepared(
            'SELECT parent, graph_tree_id
			FROM graph_tree_items
			WHERE id = ?',
            array($leaf_id)
        );
        if (!cacti_sizeof($pdata)) {
            return;
        }

        $parent  = (int) $pdata['parent'];
        $tree_id = (int) $pdata['graph_tree_id'];
    } elseif ($tree_id > 0) {
        $parent        = 0;
    } else {
        cacti_log('Error Sorting Tree');
        return;
    }

    $visit_key = (int) $tree_id . ':' . (int) $parent;
    if (isset($visited[$visit_key])) {
        return;
    }
    $visited[$visit_key] = true;

    if ($parent > 0) {
        $sort_style = api_tree_get_branch_ordering($parent);
    } else {
        $sort_style = db_fetch_cell_prepared(
            'SELECT sort_type
			FROM graph_tree
			WHERE id = ?',
            array($tree_id)
        );
    }

    if ($sort_style == TREE_ORDERING_ALPHABETIC) {
        $order_by = 'ORDER BY title, id';
    } else {
        $order_by = 'ORDER BY position, id';
    }

    $sort_array = array_rekey(
        db_fetch_assoc_prepared(
            'SELECT id, title
			FROM graph_tree_items AS gti
			WHERE parent = ?
			AND graph_tree_id = ?
			AND local_graph_id = 0
			AND host_id = 0
			AND site_id = 0 ' . $order_by,
            array($parent, $tree_id)
        ),
        'id',
        'title'
    );

    if (cacti_sizeof($sort_array)) {
        if ($sort_style == TREE_ORDERING_NUMERIC) {
            asort($sort_array, SORT_NUMERIC);
        } elseif ($sort_style == TREE_ORDERING_ALPHABETIC) {
            // Let's let the database do it!
        } elseif ($sort_style == TREE_ORDERING_NATURAL) {
            if (defined('SORT_FLAG_CASE')) {
                asort($sort_array, SORT_NATURAL | SORT_FLAG_CASE);
            } else {
                natcasesort($sort_array);
            }
        }

        foreach ($sort_array as $id => $element) {
            $sort = db_fetch_cell_prepared(
                'SELECT sort_children_type
				FROM graph_tree_items
				WHERE id = ?',
                array($id)
            );

            if ($sort == TREE_ORDERING_INHERIT) {
                $first_child = db_fetch_cell_prepared('SELECT id
					FROM graph_tree_items
					WHERE parent = ?
					AND graph_tree_id = ?
					ORDER BY position, id
					LIMIT 1', array($id, $tree_id));

                if (!empty($first_child)) {
                    $level++;
                    api_tree_sort_branch($first_child, $tree_id, false, $visited);
                }
            }

            db_execute_prepared(
                'UPDATE graph_tree_items
				SET position = ?
				WHERE id = ?',
                array($sequence, $id)
            );

            $sequence++;
        }
    }

    if ($sort_style == TREE_ORDERING_ALPHABETIC) {
        $order_by = 'ORDER BY name, gti.id';
    } else {
        $order_by = 'ORDER BY gti.position, gti.id';
    }

    $sort_array = array_rekey(
        db_fetch_assoc_prepared(
            "SELECT COALESCE(s.name, '') AS name, gti.id
			FROM graph_tree_items AS gti
			LEFT JOIN sites AS s
			ON s.id = gti.site_id
			WHERE gti.parent = ?
			AND gti.graph_tree_id = ?
			AND gti.local_graph_id = 0
			AND gti.site_id > 0 " . $order_by,
            array($parent, $tree_id)
        ),
        'id',
        'name'
    );

    if (cacti_sizeof($sort_array)) {
        if ($sort_style == TREE_ORDERING_NUMERIC) {
            asort($sort_array, SORT_NUMERIC);
        } elseif ($sort_style == TREE_ORDERING_ALPHABETIC) {
            // Let's let the database do it!
        } elseif ($sort_style == TREE_ORDERING_NATURAL) {
            if (defined('SORT_FLAG_CASE')) {
                asort($sort_array, SORT_NATURAL | SORT_FLAG_CASE);
            } else {
                natcasesort($sort_array);
            }
        }

        foreach ($sort_array as $id => $element) {
            db_execute_prepared(
                'UPDATE graph_tree_items
				SET position = ?
				WHERE id = ?',
                array($sequence, $id)
            );

            $sequence++;
        }
    }

    if ($sort_style == TREE_ORDERING_ALPHABETIC) {
        $order_by = 'ORDER BY description, gti.id';
    } else {
        $order_by = 'ORDER BY gti.position, gti.id';
    }

    $sort_array = array_rekey(
        db_fetch_assoc_prepared(
            "SELECT COALESCE(h.description, '') AS description, gti.id
			FROM graph_tree_items AS gti
			LEFT JOIN host AS h
			ON h.id = gti.host_id
			WHERE gti.parent = ?
			AND gti.graph_tree_id = ?
			AND gti.host_id > 0 " . $order_by,
            array($parent, $tree_id)
        ),
        'id',
        'description'
    );

    if (cacti_sizeof($sort_array)) {
        if ($sort_style == TREE_ORDERING_NUMERIC) {
            asort($sort_array, SORT_NUMERIC);
        } elseif ($sort_style == TREE_ORDERING_ALPHABETIC) {
            // Let's let the database do it!
        } elseif ($sort_style == TREE_ORDERING_NATURAL) {
            if (defined('SORT_FLAG_CASE')) {
                asort($sort_array, SORT_NATURAL | SORT_FLAG_CASE);
            } else {
                natcasesort($sort_array);
            }
        }

        foreach ($sort_array as $id => $element) {
            db_execute_prepared(
                'UPDATE graph_tree_items
				SET position = ?
				WHERE id = ?',
                array($sequence, $id)
            );

            $sequence++;
        }
    }

    if ($sort_style == TREE_ORDERING_ALPHABETIC) {
        $order_by = 'ORDER BY title_cache, gti.id';
    } else {
        $order_by = 'ORDER BY gti.position, gti.id';
    }

    $sort_array = array_rekey(
        db_fetch_assoc_prepared(
            "SELECT COALESCE(gtg.title_cache, '') AS title_cache, gti.id
			FROM graph_tree_items AS gti
			LEFT JOIN graph_templates_graph AS gtg
			ON gtg.local_graph_id = gti.local_graph_id
			WHERE gti.parent = ?
			AND gti.graph_tree_id = ?
			AND gti.local_graph_id > 0 " . $order_by,
            array($parent, $tree_id)
        ),
        'id',
        'title_cache'
    );

    if (cacti_sizeof($sort_array)) {
        if ($sort_style == TREE_ORDERING_NUMERIC) {
            asort($sort_array, SORT_NUMERIC);
        } elseif ($sort_style == TREE_ORDERING_ALPHABETIC) {
            // Let's let the database do it!
        } elseif ($sort_style == TREE_ORDERING_NATURAL) {
            if (defined('SORT_FLAG_CASE')) {
                asort($sort_array, SORT_NATURAL | SORT_FLAG_CASE);
            } else {
                natcasesort($sort_array);
            }
        }

        foreach ($sort_array as $id => $element) {
            db_execute_prepared(
                'UPDATE graph_tree_items
				SET position = ?
				WHERE id = ?',
                array($sequence, $id)
            );

            $sequence++;
        }
    }

    if ($lock) {
        //api_tree_release_lock('tree-lock');
    }
}

/* api_tree_sort_recursive - sorts the child branches of a tree's header
 * branches after its sorting type changed, as the tree editor's save does.
 * Shared by tree.php and the tree save worker.
 * @arg $branch - the branch to start from, 0 for the root
 * @arg $tree_id - the tree id
 * @arg $visited - visited branch IDs for cycle safety
 * @returns - null */
function api_tree_sort_recursive($branch, $tree_id, &$visited = array())
{
    $branch  = (int) $branch;
    $tree_id = (int) $tree_id;
    if (isset($visited[$branch])) {
        return;
    }
    $visited[$branch] = true;

    if ($branch === 0) {
        $sort_Visited = array();
        api_tree_sort_branch(0, $tree_id, true, $sort_Visited);
    }

    $leaves = db_fetch_assoc_prepared(
        'SELECT *
		FROM graph_tree_items
		WHERE graph_tree_id = ?
		AND parent = ?
		AND local_graph_id = 0
		AND host_id = 0
		AND site_id = 0',
        array($tree_id, $branch)
    );

    if (cacti_sizeof($leaves)) {
        foreach ($leaves as $leaf) {
            $leaf_id = (int) $leaf['id'];
            if (isset($visited[$leaf_id])) {
                continue;
            }
            if ($leaf['sort_children_type'] == TREE_ORDERING_INHERIT) {
                $first_child = db_fetch_cell_prepared(
                    'SELECT id
					FROM graph_tree_items
					WHERE graph_tree_id = ?
					AND parent = ?
					ORDER BY position, id
					LIMIT 1',
                    array($tree_id, $leaf_id)
                );

                if (!empty($first_child)) {
                    $sort_Visited = array();
                    api_tree_sort_branch($first_child, $tree_id, true, $sort_Visited);

                    if (api_tree_leaves_exist($leaf_id, $tree_id)) {
                        api_tree_sort_recursive($leaf_id, $tree_id, $visited);
                    }
                }
            }
        }
    }
}

function api_tree_leaves_exist($parent, $tree_id)
{
    return (int) db_fetch_cell_prepared(
        'SELECT COUNT(*)
		FROM graph_tree_items
		WHERE graph_tree_id = ?
		AND parent = ?
		AND local_graph_id = 0
		AND host_id = 0
		AND site_id = 0',
        array($tree_id, $parent)
    ) > 0;
}

/** Resolve the tree that owns a branch and require node access to it. */
function tree_branch_editable($branch, $function)
{
    $tree_id = db_fetch_cell_prepared(
        'SELECT graph_tree_id
		FROM graph_tree_items
		WHERE id = ?',
        array($branch)
    );

    return $tree_id !== false && $tree_id !== null && api_tree_node_access($tree_id, $function);
}

function get_host_sort_type()
{
    if (isset_request_var('nodeid')) {
        $ndata = explode('_', get_request_var('nodeid'));
        if (cacti_sizeof($ndata)) {
            foreach ($ndata as $n) {
                $parts = explode(':', $n);

                if (isset($parts[0]) && $parts[0] == 'tbranch') {
                    $branch = $parts[1];
                    input_validate_input_number($branch);

                    $sort_type = db_fetch_cell_prepared(
                        'SELECT host_grouping_type
						FROM graph_tree_items
						WHERE id = ?',
                        array($branch)
                    );

                    if ($sort_type === false) {
                        return;
                    }

                    if ($sort_type == HOST_GROUPING_GRAPH_TEMPLATE) {
                        print 'hsgt';
                    } else {
                        print 'hsdq';
                    }
                }
            }
        }
    } else {
        return '';
    }
}

function set_host_sort_type()
{
    $type   = '';
    $branch = '';

    if (isset_request_var('type')) {
        set_request_var('type', sanitize_search_string(get_request_var('type')));
    }

    if (isset_request_var('nodeid')) {
        $ndata = explode('_', get_request_var('nodeid'));
        if (cacti_sizeof($ndata)) {
            foreach ($ndata as $n) {
                $parts = explode(':', $n);

                if (isset($parts[0]) && $parts[0] == 'tbranch') {
                    $branch = $parts[1];
                    input_validate_input_number($branch);

                    if (!tree_branch_editable($branch, 'set_host_sort')) {
                        break;
                    }

                    if (get_request_var('type') == 'hsgt') {
                        $type = HOST_GROUPING_GRAPH_TEMPLATE;
                    } else {
                        $type = HOST_GROUPING_DATA_QUERY_INDEX;
                    }

                    db_execute_prepared(
                        'UPDATE graph_tree_items
						SET host_grouping_type = ?
						WHERE id = ?
						AND local_graph_id = 0
						AND site_id = 0',
                        array($type, $branch)
                    );

                    break;
                }
            }
        }
    }

    return;
}

function get_branch_sort_type()
{
    if (isset_request_var('nodeid')) {
        $ndata = explode('_', get_request_var('nodeid'));
        if (cacti_sizeof($ndata)) {
            foreach ($ndata as $n) {
                $parts = explode(':', $n);

                if (isset($parts[0]) && $parts[0] == 'tbranch') {
                    $branch = $parts[1];

                    input_validate_input_number($branch);

                    $sort_type = db_fetch_cell_prepared(
                        'SELECT sort_children_type
					FROM graph_tree_items
					WHERE id = ?',
                        array($branch)
                    );

                    if ($sort_type === false) {
                        print '';
                        break;
                    }

                    switch ($sort_type) {
                        case TREE_ORDERING_INHERIT:
                            print __x('ordering of tree items', 'inherit');
                            break;
                        case TREE_ORDERING_NONE:
                            print __x('ordering of tree items', 'manual');
                            break;
                        case TREE_ORDERING_ALPHABETIC:
                            print __x('ordering of tree items', 'alpha');
                            break;
                        case TREE_ORDERING_NATURAL:
                            print __x('ordering of tree items', 'natural');
                            break;
                        case TREE_ORDERING_NUMERIC:
                            print __x('ordering of tree items', 'numeric');
                            break;
                        default:
                            print '';
                            break;
                    }
                    break;
                }
            }
        }
    } else {
        print '';
    }
}

function set_branch_sort_type()
{
    $type   = '';
    $branch = '';

    if (isset_request_var('type')) {
        set_request_var('type', sanitize_search_string(get_request_var('type')));
    }

    if (isset_request_var('nodeid')) {
        $ndata = explode('_', get_request_var('nodeid'));
        if (cacti_sizeof($ndata)) {
            foreach ($ndata as $n) {
                $parts = explode(':', $n);

                if (isset($parts[0]) && $parts[0] == 'tbranch') {
                    $branch = $parts[1];
                    input_validate_input_number($branch);

                    if (!tree_branch_editable($branch, 'set_branch_sort')) {
                        break;
                    }

                    switch (get_request_var('type')) {
                        case 'inherit':
                            $type = TREE_ORDERING_INHERIT;
                            break;
                        case 'manual':
                            $type = TREE_ORDERING_NONE;
                            break;
                        case 'alpha':
                            $type = TREE_ORDERING_ALPHABETIC;
                            break;
                        case 'natural':
                            $type = TREE_ORDERING_NATURAL;
                            break;
                        case 'numeric':
                            $type = TREE_ORDERING_NUMERIC;
                            break;
                        default:
                            break;
                    }

                    if (is_numeric($type) && is_numeric($branch)) {
                        db_execute_prepared(
                            'UPDATE graph_tree_items
							SET sort_children_type = ?
							WHERE id = ?
							AND local_graph_id = 0
							AND host_id = 0
							AND site_id = 0',
                            array($type, $branch)
                        );
                    }

                    $first_child = db_fetch_row_prepared(
                        'SELECT id, graph_tree_id
						FROM graph_tree_items
						WHERE parent = ?
						ORDER BY position
						LIMIT 1',
                        array($branch)
                    );

                    if (!empty($first_child)) {
                        api_tree_sort_branch($first_child['id'], $first_child['graph_tree_id']);
                    }

                    break;
                }
            }
        }
    }
}
