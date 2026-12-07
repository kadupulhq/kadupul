<?php
/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

include('./include/auth.php');

cacti_require_post_actions(array(
    'actions', 'tree_up', 'tree_down', 'sortasc', 'sortdesc', 'copy_node', 'create_node',
    'delete_node', 'move_node', 'rename_node', 'set_host_sort', 'set_branch_sort', 'lock', 'unlock',
    'ajax_dnd'
));
include_once('./lib/api_tree.php');
include_once('./lib/html_tree.php');
include_once('./lib/data_query.php');

/* set default action */
set_default_action();

if (get_request_var('action') != '') {
    /* ================= input validation and session storage ================= */
    $filters = array(
        'tree_id' => array(
            'filter' => FILTER_VALIDATE_INT,
            'default' => ''
        ),
        'leaf_id' => array(
            'filter' => FILTER_VALIDATE_INT,
            'default' => ''
        ),
        'graph_tree_id' => array(
            'filter' => FILTER_VALIDATE_INT,
            'default' => ''
        ),
        'parent_item_id' => array(
            'filter' => FILTER_VALIDATE_INT,
            'default' => ''
        ),
        'parent' => array(
            'filter' => FILTER_VALIDATE_REGEXP,
            'options' => array('options' => array('regexp' => '/\A[_\-a-z:0-9#]+\z/')),
            'pageset' => true,
            'default' => ''
        ),
        'position' => array(
            'filter' => FILTER_VALIDATE_INT,
            'default' => ''
        ),
        'nodeid' => array(
            'filter' => FILTER_VALIDATE_REGEXP,
            'options' => array('options' => array('regexp' => '/\A[_\-a-z:0-9#]+\z/')),
            'pageset' => true,
            'default' => ''
        ),
        'id' => array(
            'filter' => FILTER_VALIDATE_REGEXP,
            'options' => array('options' => array('regexp' => '/\A[_\-a-z:0-9#]+\z/')),
            'pageset' => true,
            'default' => ''
        )
    );

    validate_store_request_vars($filters);
    /* ================= input validation ================= */
}

// The tree list, its bulk actions and order, the tree settings and the editing
// lock moved to Symfony. Their old forms and links must not write here.
$tree_settings_moved = array('save', 'actions', 'sortasc', 'sortdesc', 'tree_up', 'tree_down', 'ajax_dnd', 'lock', 'unlock');

// Every item editor request names its tree; refuse one the account may not see before reading or changing it.
$tree_item_actions = array('copy_node', 'create_node', 'delete_node', 'move_node', 'rename_node', 'get_node', 'get_host_sort', 'set_host_sort', 'get_branch_sort', 'set_branch_sort');

if (in_array(get_request_var('action'), $tree_settings_moved, true)) {
    tree_settings_expired();
} elseif (in_array(get_request_var('action'), $tree_item_actions, true)) {
    tree_require_item_access();
}

switch (get_request_var('action')) {
    case 'edit':
        if (isempty_request_var('id')) {
            // Symfony creates trees. A relative target keeps subdirectory installations working.
            header('Location: app.php/graphing/trees/new', true, 302);
            exit;
        }
        tree_require_access(get_filter_request_var('id'));

        // Redirect before top_header() prints anything, or the header is lost.
        if (!db_fetch_cell_prepared('SELECT id FROM graph_tree WHERE id = ?', array(get_request_var('id')))) {
            header('Location: app.php/graphing/trees', true, 302);
            exit;
        }

        top_header();
        tree_edit();
        bottom_footer();
        break;
    case 'sites':
        display_sites();
        break;
    case 'hosts':
        display_hosts();
        break;
    case 'graphs':
        display_graphs();
        break;
    case 'copy_node':
        api_tree_copy_node(get_request_var('tree_id'), get_request_var('id'), get_request_var('parent'), get_request_var('position'));
        break;
    case 'create_node':
        api_tree_create_node(get_request_var('tree_id'), get_request_var('id'), get_request_var('position'), get_nfilter_request_var('text'));
        break;
    case 'delete_node':
        api_tree_delete_node(get_request_var('tree_id'), get_request_var('id'));
        break;
    case 'move_node':
        api_tree_move_node(get_request_var('tree_id'), get_request_var('id'), get_request_var('parent'), get_request_var('position'));
        break;
    case 'rename_node':
        api_tree_rename_node(get_request_var('tree_id'), get_request_var('id'), get_nfilter_request_var('text'));
        break;
    case 'get_node':
        api_tree_get_node(get_request_var('tree_id'), get_request_var('id'));
        break;
    case 'get_host_sort':
        get_host_sort_type();
        break;
    case 'set_host_sort':
        set_host_sort_type();
        break;
    case 'get_branch_sort':
        get_branch_sort_type();
        break;
    case 'set_branch_sort':
        set_branch_sort_type();
        break;
    default:
        tree_list_moved();
        break;
}

/**
 * Forward the tree list to Symfony, keeping the filters an old bookmark carries.
 */
function tree_list_moved()
{
    $query = array();

    if (!isset_request_var('clear')) {
        foreach (array('filter', 'rows', 'page', 'sort_column', 'sort_direction') as $name) {
            if (isset_request_var($name) && is_string(get_nfilter_request_var($name))) {
                $query[$name] = get_nfilter_request_var($name);
            }
        }
    }

    // A relative target keeps subdirectory installations working.
    header('Location: app.php/graphing/trees' . (cacti_sizeof($query) ? '?' . http_build_query($query) : ''), true, 302);

    exit;
}

/**
 * Answer an old tree form, bulk action, order change or lock request, which
 * Symfony now handles, without writing.
 */
function tree_settings_expired()
{
    http_response_code(409);
    header('Cache-Control: private, no-store');
    print html_escape(__('This Tree form has expired. Open the tree again and use its current form.'));

    exit;
}

/**
 * Refuse a tree the account's tree permissions exclude, as graph view does.
 */
function tree_require_access($tree_id)
{
    if (!is_numeric($tree_id) || $tree_id <= 0 || !is_tree_allowed($tree_id)) {
        http_response_code(403);
        header('Cache-Control: private, no-store');
        print html_escape(__('Permission Denied'));

        exit;
    }
}

/**
 * The item editor passes its tree as tree_id; the sort type requests name
 * branch items instead, as "tbranch:<item>" parts joined by "_".
 */
function tree_require_item_access()
{
    if (!in_array(get_request_var('action'), array('get_host_sort', 'set_host_sort', 'get_branch_sort', 'set_branch_sort'), true)) {
        tree_require_access(get_request_var('tree_id'));

        return;
    }

    // Read the branches as the handlers do, and require every one to be in a tree the account may see.
    $branches = array();

    foreach (explode('_', get_request_var('nodeid')) as $part) {
        $parts = explode(':', $part);

        if ($parts[0] == 'tbranch') {
            $branches[] = $parts[1] ?? '';
        }
    }

    if (!cacti_sizeof($branches)) {
        tree_require_access(0);
    }

    foreach ($branches as $branch) {
        tree_require_access(is_numeric($branch) ? db_fetch_cell_prepared('SELECT graph_tree_id FROM graph_tree_items WHERE id = ?', array($branch)) : 0);
    }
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

function set_host_sort_type()
{
    $type   = '';
    $branch = '';

    /* clean up type string */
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
						WHERE id = ?',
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

    /* clean up type string */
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
							WHERE id = ?',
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

/* ---------------------
    Tree Functions
   --------------------- */

function tree_edit()
{
    /* ================= input validation ================= */
    get_filter_request_var('id');
    get_filter_request_var('type');
    /* ==================================================== */

    load_current_session_value('type', 'sess_tree_edit_type', '0');

    // The dispatcher has checked that the tree exists and the account may see it.
    $tree = db_fetch_row_prepared(
        'SELECT *
		FROM graph_tree
		WHERE id = ?',
        array(get_request_var('id'))
    );

    $header_label = __esc('Trees [edit: %s]', $tree['name']);

    // Reset the cookie state if tree id has changed
    if (isset($_SESSION['sess_tree_id']) && $_SESSION['sess_tree_id'] != get_request_var('id')) {
        $select_first = true;
    } else {
        $select_first = false;
    }

    $_SESSION['sess_tree_id'] = get_request_var('id');

    print '<div id="tree_edit_container">';

    // The settings and the editing lock moved to Symfony; this page keeps the item editor.
    html_start_box($header_label, '100%', true, '3', 'center', '');
    print "<tr class='even'><td><a class='linkEditMain' href='" . html_escape('app.php/graphing/trees/' . (int) $tree['id'] . '/edit') . "'>" . __esc('Edit Tree') . '</a></td></tr>';
    html_end_box(true, true);

    // The script reads the lock state from a #lock or #unlock element: #lock leaves the items read-only.
    $editable = $tree['locked'] == 1 && $tree['modified_by'] == $_SESSION['sess_user_id'];
    $lockdiv  = "<div style='padding:5px 5px 5px 0px'><table><tr><td><span id='" . ($editable ? 'unlock' : 'lock') . "' hidden></span>";

    if ($editable) {
        $lockdiv .= "<input type='button' class='ui-button ui-corner-all ui-widget' id='addbranch' value='" . __esc('Add Root Branch') . "' onClick='createNode()'></td><td>";
    }

    if ($tree['locked'] == 0) {
        $lockdiv .= "</td><td style='font-weight:bold;'>" . __('To Edit this tree, you must first lock it by pressing the Edit Tree button.');
    } else {
        $lockdiv .= "</td><td style='font-weight:bold;'>" . __('This tree has been locked for Editing on %s by %s.', html_escape($tree['locked_date']), html_escape(get_username($tree['modified_by'])));

        if (!$editable) {
            $lockdiv .= __('To edit the tree, you must first unlock it and then lock it as yourself');
        }
    }

    print $lockdiv . '</td></tr></table></div>';
    print '</div>';

    if (!isempty_request_var('id')) {
        print "<table class='treeTable' style='width:100%;'>\n";

        print "<tr class='even' id='tree_filter'>\n";
        print "<td colspan='4'>";
        print "<table><tr><td>" . __('Display') . "</td>";
        print "<td>\n";
        print "<select id='element'>\n";
        print "<option id='0'>" . __('All') . "</option>";
        print "<option id='1'>" . __('Sites') . "</option>";
        print "<option id='2'>" . __('Devices') . "</option>";
        print "<option id='3'>" . __('Graphs') . "</option>";
        print "</select></td></tr></table></td></tr>";

        print "<tr class='tableRow'><td class='treeArea'>\n";

        html_start_box(__('Tree Items'), '100%', '', '3', 'center', '');

        print "<tr class='tableRow'><td style='padding:7px;'><div id='ctree'></div></td></tr>\n";

        html_end_box();

        print "</td><td class='treeItemsArea treeItemsAreaSite'>\n";

        html_start_box(__('Available Sites'), '100%', '', '3', 'center', '');
        ?>
		<tr class='even noprint'>
			<td>
			<form id='form_tree_sites' action='tree.php'>
				<table class='filterTable'>
					<tr>
						<td>
							<?php print __('Search'); ?>
						</td>
						<td>
							<input type='text' class='ui-state-default ui-corner-all' id='sfilter' name='sfilter' size='25' value='<?php print html_escape_request_var('sfilter');?>'>
						</td>
					</tr>
				</table>
			</form>
			</td>
		</tr>
		<?php

        html_end_box(false);

        $display_text = array(__('Site Name'));

        html_start_box('', '100%', '', '3', 'center', '');
        html_header($display_text);

        print "<tr class='tableRow'><td style='padding:7px;'><div id='sites' style='display:none;'>\n";
        display_sites();
        print "</div></td></tr>\n";

        html_end_box();

        print "</td><td class='treeItemsArea treeItemsAreaDevice'>\n";

        html_start_box(__('Available Devices'), '100%', '', '3', 'center', '');
        ?>
		<tr class='even noprint'>
			<td>
			<form id='form_tree_devices' action='tree.php'>
				<table class='filterTable'>
					<tr>
						<td>
							<?php print __('Search'); ?>
						</td>
						<td>
							<input type='text' class='ui-state-default ui-corner-all' id='hfilter' name='hfilter' size='25' value='<?php print html_escape_request_var('hfilter');?>'>
						</td>
					</tr>
				</table>
			</form>
			</td>
		</tr>
		<?php

        html_end_box(false);

        $display_text = array(__('Device Description'));

        html_start_box('', '100%', '', '3', 'center', '');
        html_header($display_text);

        print "<tr class='tableRow'><td style='padding:7px;'><div id='hosts' style='display:none;'>\n";
        display_hosts();
        print "</div></td></tr>\n";

        html_end_box();

        print "</td><td class='treeItemsArea treeItemsAreaGraph'>\n";

        html_start_box(__('Available Graphs'), '100%', '', '3', 'center', '');
        ?>
		<tr class='even noprint'>
			<td>
			<form id='form_tree_graphs' action='tree.php'>
				<table class='filterTable'>
					<tr>
						<td>
							<?php print __('Search'); ?>
						</td>
						<td>
							<input type='text'  class='ui-state-default ui-corner-all' id='gfilter' name='gfilter' size='25' value='<?php print html_escape_request_var('gfilter');?>'>
						</td>
					</tr>
				</table>
			</form>
			</td>
		</tr>
		<?php
        html_end_box(false);

        $display_text = array(__('Graph Name'));

        html_start_box('', '100%', '', '3', 'center', '');
        html_header($display_text);

        print "<tr class='tableRow'><td style='padding:7px;'><div id='graphs' style='display:none;'>\n";
        display_graphs();
        print "</div></td></tr>\n";

        html_end_box();

        print "</td></tr></table>\n";

        ?>
		<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute();?>>
		<?php
        if ($select_first) {
            print "var reset=true;\n";
        } else {
            print "var reset=false;\n";
        }
        ?>

		var graphMeTimer;
		var hostMeTimer;
		var siteMeTimer;
		var hostSortInfo   = {};
		var branchSortInfo = {};
		var selectedItem   = {};

		if ($('#lock').length) {
			var editable = false;
		} else {
			var editable = true;
		}

		function createNode() {
			var ref = $('#ctree').jstree(true);
			sel = ref.create_node('#', '<?php print __esc('New Node');?>', '0');
			if (sel) {
				ref.edit(sel);
			}
		};

		function loadTreeEdit(url) {
			var myMagic = csrfMagicToken;

			$.post(url, { __csrf_magic: csrfMagicToken })
			.done(function(data) {
				$('#tree_edit_container').replaceWith(data);
				$('#tree_edit').append('<input type="hidden" name="__csrf_magic" value="'+myMagic+'">');
				initializeTreeEdit();
				applySkin();
			})
			.fail(function(data) {
				getPresentHTTPError(data);
			});
		}

		function getGraphData() {
			$.get('tree.php?action=graphs&filter='+$('#gfilter').val()
				+ '&site_id=' + (selectedItem.site_id ? selectedItem.site_id:'')
				+ '&host_id=' + (selectedItem.host_id ? selectedItem.host_id:''))
				.done(function(data) {
					$('#graphs').jstree('destroy');
					$('#graphs').html(data);
					draggable('graphs');
				})
				.fail(function(data) {
					getPresentHTTPError(data);
				});
		}

		function getHostData() {
			$.get('tree.php?action=hosts&filter='+$('#hfilter').val()
				+ '&site_id=' + (selectedItem.site_id ? selectedItem.site_id:''))
				.done(function(data) {
					$('#hosts').jstree('destroy');
					$('#hosts').html(data);
					draggable('hosts');
					draggable('graphs');
				})
				.fail(function(data) {
					getPresentHTTPError(data);
				});
		}

		function getSiteData() {
			$.get('tree.php?action=sites&filter='+$('#sfilter').val(), function(data) {
				$('#sites').jstree('destroy');
				$('#sites').html(data);
				draggable('sites');
				draggable('hosts');
				draggable('graphs');
				enableKeyups();
			});
		}

		function setHostSortIcon(nodeid) {
			if (hostSortInfo[nodeid]) {
				// Already set
			} else {
				$.get('tree.php?action=get_host_sort&nodeid='+nodeid)
				.done(function(data) {
					hostSortInfo[nodeid] = data;
				})
				.fail(function(data) {
					getPresentHTTPError(data);
				});
			}
		}

		function setBranchSortIcon(nodeid) {
			if (branchSortInfo[nodeid]) {
				// Already set
			} else {
				$.get('tree.php?action=get_branch_sort&nodeid='+nodeid)
				.done(function(data) {
					branchSortInfo[nodeid] = data;
				})
				.fail(function(data) {
					getPresentHTTPError(data);
				});
			}
		}

		function getHostSortIcon(type, nodeid) {
			if (hostSortInfo[nodeid] == type) {
				return 'fa fa-check';
			} else {
				return 'false';
			}
		}

		function getBranchSortIcon(type, nodeid) {
			if (branchSortInfo[nodeid] == type) {
				return 'fa fa-check';
			} else {
				return 'false';
			}
		}

		function setBranchSortOrder(type, nodeid) {
			$.post('tree.php', { 'action' : 'set_branch_sort', 'type' : type, 'nodeid' : nodeid, '__csrf_magic' : csrfMagicToken })
			.done(function(data) {
				branchSortInfo[nodeid] = type;
			})
			.fail(function(data) {
				getPresentHTTPError(data);
			});
		}

		function setHostSortOrder(type, nodeid) {
			$.post('tree.php', { 'action' : 'set_host_sort', 'type' : type, 'nodeid' : nodeid, '__csrf_magic' : csrfMagicToken })
			.done(function(data) {
				hostSortInfo[nodeid] = type;
			})
			.fail(function(data) {
				getPresentHTTPError(data);
			});
		}

		function initializeTreeEdit() {
			$('#lock').on('click', function() {
				strURL = 'tree.php?action=lock&id=<?php print $tree['id'];?>';

				loadTreeEdit(strURL);

				$('#sfilter, #hfilter, #gfilter').each(function() {
					$(this).prop('disabled', false);
					$(this).removeClass('ui-state-disabled');
					if ($(this).selectmenu('instance') !== undefined) {
						$(this).selectmenu('enable');
					}
				});

				editable = true;
				reset    = false;

				drawTree();

				draggable('graphs');
				draggable('hosts');
				draggable('sites');

				enableKeyups();
			});

			$('#unlock').on('click', function() {
				strURL = 'tree.php?action=unlock&id=<?php print $tree['id'];?>';

				loadTreeEdit(strURL);

				$('#sfilter, #hfilter, #gfilter').each(function() {
					$(this).prop('disabled', true);
					$(this).addClass('ui-state-disabled');
					if ($(this).selectmenu('instance') !== undefined) {
						$(this).selectmenu('disable');
					}
				});

				editable = false;
				reset    = false;

				drawTree();

				draggable('graphs');
				draggable('hosts');
				draggable('sites');

				enableKeyups();
			});

			if ($('#lock').length) {
				editable = false;

				$('select, input').not('#lock, #element').each(function() {
					$(this).prop('disabled', true);
					$(this).addClass('ui-state-disabled');

					if ($(this).selectmenu('instance') !== undefined) {
						$(this).selectmenu('disable');
					}
				});
			} else {
				editable = true;
			}
		}

		function drawTree() {
			if (editable) {
				var plugins = [ 'state', 'wholerow', 'contextmenu', 'dnd', 'types' ];
			} else {
				var plugins = [ 'state', 'wholerow', 'types' ];
			}

			if ($('#ctree').jstree('instance')) {
				$('#ctree').jstree('destroy');
			}

			$("#ctree").jstree({
				'types' : {
					'site' : {
						icon : 'images/site.png',
						max_children : 0
					},
					'device' : {
						icon : 'images/server.png',
						max_children : 0
					},
					'graph' : {
						icon : 'images/server_chart_curve.png',
						max_children : 0
					}
				},
				'contextmenu' : {
					'items': function(node) {
						if (node.id.search('tgraph') > 0) {
							var dataType = 'graph';
						} else if (node.id.search('thost') > 0) {
							var dataType = 'host';
						} else if (node.id.search('tsite') > 0) {
							var dataType = 'site';
						}else {
							var dataType = 'branch';
						}

						if (dataType == 'graph') {
							return graphContext(node.id);
						} else if (dataType == 'host') {
							return hostContext(node.id);
						} else if (dataType == 'site') {
							return siteContext(node.id);
						} else {
							return branchContext(node.id);
						}
					}
				},
				'core' : {
					'data' : {
						'url' : 'tree.php?action=get_node&tree_id='+$('#id').val(),
						'data' : function(node) {
							return { 'id' : node.id }
						}
					},
					'animation' : 0,
					'check_callback' : true,
					'force_text' : true
				},
				'themes' : {
					'name' : 'default',
					'responsive' : true,
					'url' : true,
					'dots' : false
				},
				'state': { 'key': 'tree_<?php print get_request_var('id');?>' },
				'plugins' : plugins
			})
			.on('ready.jstree', function(e, data) {
				if (reset == true) {
					$('#ctree').jstree('clear_state');
				}

				if (!editable) {
					$("#ctree").children().on('contextmenu', function(event) {
						return false;
					});
				}
			})
			.on('delete_node.jstree', function (e, data) {
				$.post('?action=delete_node', { 'id' : data.node.id, 'tree_id' : $('#id').val(), '__csrf_magic' : csrfMagicToken })
					.always(function() {
						var st = data.instance.get_state();
						data.instance.load_node(data.instance.get_parent(data.node.id), function () { this.set_state(st); });
					});
				})
			.on('hover_node.jstree', function (e, data) {
				if (data.node.id.search('thost') >= 0) {
					setHostSortIcon(data.node.id);
				} else if (data.node.id.search('thost') < 0 && data.node.id.search('tgraph') < 0 && data.node.id.search('tsite')) {
					setBranchSortIcon(data.node.id);
				}
			})
			.on('create_node.jstree', function (e, data) {
				$.post('?action=create_node', { 'id' : data.node.parent, 'tree_id' : $('#id').val(), 'position' : data.position, 'text' : data.node.text, '__csrf_magic' : csrfMagicToken })
					.done(function (d) {
						data.instance.set_id(data.node, d.id);
						data.instance.set_text(data.node, d.text);
						data.instance.edit(data.node);

						if (d.text != '<?php print __esc('New Node');?>') {
							$('.jstree').jstree(true).refresh();
						}
					})
					.fail(function () {
						var st = data.instance.get_state();
						data.instance.load_node(data.instance.get_parent(data.node.id), function () { this.set_state(st); });
					});
			})
			.on('rename_node.jstree', function (e, data) {
				$.post('?action=rename_node', { 'id' : data.node.id, 'tree_id' : $('#id').val(), 'text' : data.text, '__csrf_magic' : csrfMagicToken })
					.done(function (d) {
						if (d.result == 'false') {
							data.instance.set_text(data.node, d.text);
							data.instance.edit(data.node);
						} else {
							var st = data.instance.get_state();
							data.instance.load_node(data.instance.get_parent(data.node.id), function () { this.set_state(st); });
						}
					})
					.fail(function(data) {
						getPresentHTTPError(data);
					});
			})
			.on('move_node.jstree', function (e, data) {
				$.post('?action=move_node', { 'id' : data.node.id, 'tree_id' : $('#id').val(), 'parent' : data.parent, 'position' : data.position, '__csrf_magic' : csrfMagicToken })
					.always(function () {
						var st = data.instance.get_state();
						data.instance.load_node(data.instance.get_parent(data.node.id), function () { this.set_state(st); });
					});
			})
			.on('copy_node.jstree', function (e, data) {
				oid = data.original.id;

				if (oid.search('thost') >= 0) {
					$('#hosts').jstree().deselect_all();
				} else if (oid.search('tsite') >= 0) {
					$('#sites').jstree().deselect_all();
				} else {
					$('#graphs').jstree().deselect_all();
				}

				$.post('?action=copy_node', { 'id' : data.original.id, 'tree_id' : $('#id').val(), 'parent' : data.parent, 'position' : data.position, '__csrf_magic' : csrfMagicToken })
					.always(function () {
						var st = data.instance.get_state();
						data.instance.load_node(data.instance.get_parent(data.node.id), function () { this.set_state(st); });
					});
			});
		}

		function enableKeyups() {
			$('#gfilter').on('keyup', function(data) {
				graphMeTimer && clearTimeout(graphMeTimer);
				graphMeTimer = setTimeout(getGraphData, 300);
			});

			$('#hfilter').on('keyup', function(data) {
				hostMeTimer && clearTimeout(hostMeTimer);
				hostMeTimer = setTimeout(getHostData, 300);
			});

			$('#sfilter').on('keyup', function(data) {
				siteMeTimer && clearTimeout(siteMeTimer);
				siteMeTimer = setTimeout(getSiteData, 300);
			});
		}

		function resizer() {
			if ($('#ctree').length) {
				var wheight = $(window).height();
				var cTop    = $('#ctree').parent().offset().top;
				var sTop    = $('#sites').parent().offset().top;
				var height  = wheight - cTop - 10;
				var sheight = wheight - sTop - 10;

				$('#ctree').css('height', height).css('overflow','auto');
				$('#hosts').css('height', sheight).css('overflow','auto');
				$('#sites').css('height', sheight).css('overflow','auto');
				$('#graphs').css('height', sheight).css('overflow','auto');

				switchDisplay();
			}
		}

		function switchDisplay() {
			var selected = $('#element').prop('selectedIndex');
			var windowWidth = parseInt($(window).outerWidth());
			var clientWidth = parseInt($(document).width());

			if (selected == 0) {
				if (clientWidth > windowWidth) {
					$('#element').prop('selectedIndex', 1);
					if ($('#element').selectmenu('instance')) {
						$('#element').selectmenu('refresh');
					}
					selected = $('#element').prop('selectedIndex');
				}
			}

			switch(selected) {
				case 0:
					$('.treeItemsAreaSite').show();
					$('.treeItemsAreaDevice').show();
					$('.treeItemsAreaGraph').show();
					break;
				case 1:
					$('.treeItemsAreaSite').show();
					$('.treeItemsAreaDevice').hide();
					$('.treeItemsAreaGraph').hide();
					break;
				case 2:
					$('.treeItemsAreaSite').hide();
					$('.treeItemsAreaDevice').show();
					$('.treeItemsAreaGraph').hide();
					break;
				case 3:
					$('.treeItemsAreaSite').hide();
					$('.treeItemsAreaDevice').hide();
					$('.treeItemsAreaGraph').show();
					break;
			}
		}

		graphsDropSet = '';
		hostsDropSet  = '';
		sitesDropSet  = '';

		$(function() {
			drawTree();

			if ($('#unlock').length) {
				enableKeyups();

				$('select, input').each(function() {
					$(this).prop('disabled', false);
				});
			} else {
				$('select, input').not('#lock, #element').each(function() {
					$(this).prop('disabled', true);
					$(this).addClass('ui-state-disabled');

					if ($(this).selectmenu('instance') !== undefined) {
						$(this).selectmenu('disable');
					}
				});
			}

			$('form').on('submit', function(event) {
				event.preventDefault();

				if ($(this).attr('id') == 'tree_edit') {
					var options = {
						url: 'tree.php',
					}

					var data = {
						action: 'save',
						name: $('#name').val(),
						sort_type: $('#sort_type').val(),
						enabled: $('#enabled').is(':checked'),
						id: $('#id').val(),
						save_component_tree: 1,
						__csrf_magic: csrfMagicToken
					}

					loadPageUsingPost('tree.php', data);
				}
			});

			var height  = parseInt($(window).height()-$('#ctree').offset().top-10)+'px';
			var sheight = parseInt($(window).height()-$('#sites').offset().top-10)+'px';
			var hheight = parseInt($(window).height()-$('#hosts').offset().top-10)+'px';
			var gheight = parseInt($(window).height()-$('#graphs').offset().top-10)+'px';

			$('#element').on('change', function() {
				resizer();
			});

			$(window).on('resize', function() {
				resizer();
			});

			initializeTreeEdit();

			$('#ctree').css('height', height).css('overflow','auto');;

			draggable('graphs');
			draggable('hosts');
			draggable('sites');
		});

		function draggable(element) {
			var id = '#'+element;
			var divdata = '';

			if (editable) {
				var plugins = [ 'wholerow', 'dnd', 'types' ];
			} else {
				var plugins = [ 'wholerow', 'types' ];
			}

			// We have to reload the various trees due
			// to plugins being imutable after load
			// so reconstruct the tree from the current elements
			// destroy the tree, and repaint to elements
			// as they would have been.
			if ($(id).hasClass('jstree')) {
				$(id).find('.jstree-node').each(function() {
					// .text() decodes the escaped name, so escape it again rather than sanitize it.
					var text   = $('<div>').text($(this).find('.jstree-anchor').text()).html();
					var id     = $(this).attr('id');
					var jsdata = $(this).attr('data-jstree');

					divdata += "<ul><li id='" + id + "' data-jstree='" + jsdata + "'>" + text + '</li></ul>';
				});

				$(id).jstree('destroy').html(DOMPurify.sanitize(divdata));
			}

			$(id)
			.jstree({
				'types' : {
					'site' : {
						icon : 'images/site.png',
						valid_children: 'none',
						max_children : 0
					},
					'device' : {
						icon : 'images/server.png',
						valid_children: 'none',
						max_children : 0
					},
					'graph' : {
						icon : 'images/server_chart_curve.png',
						valid_children: 'none',
						max_children : 0
					}
				},
				'core' : {
					'animation' : 0,
					'check_callback' : function(operation, node, node_parent, node_position, more) {
						return false;  // not dragging onto self
					}
				},
				'dnd' : {
					'always_copy' : true,
					'check_while_dragging': true
				},
				'themes' : { 'stripes' : true },
				'plugins' : plugins
			})
			.on('ready.jstree', function(e, data) {
				if (reset == true) {
					$('#ctree').jstree('clear_state');
				}
			});

			if (editable) {
				$(id)
				.on('select_node.jstree', function(e, data) {
					if (element == 'graphs') {
						graphsDropSet = data;
					} else {
						hostsDropSet  = data;
					}
				})
				.on('activate_node.jstree', function(e, data) {
					if (element == 'sites') {
						var sites = [];

						$('#sites').find('.jstree-clicked').each(function() {
							sites.push(this.id.split(':')[1].replace('_anchor', ''));
						});
						selectedItem.site_id = sites;
						selectedItem.host_id = '';
						getHostData();
						getGraphData();
					} else if (element == 'hosts'){
						var hosts = [];

						$('#hosts').find('.jstree-clicked').each(function() {
							hosts.push(this.id.split(':')[1].replace('_anchor', ''));
						});

						selectedItem.host_id = hosts;
						getGraphData();
					}
				})
				.on('deselect_node.jstree', function(e, data) {
					if (element == 'graphs') {
						graphsDropSet = data;
					} else {
						hostsDropSet  = data;
					}
				});
			}

			$(id).find('.jstree-ocl').hide();
			$(id).children().bind('contextmenu', function(event) {
				return false;
			});
			$(id).show();
		}

		function branchContext(nodeid) {
			return {
				'create' : {
					'separator_before'	: false,
					'separator_after'	: true,
					'icon'				: 'fa fa-folder',
					'_disabled'			: false,
					'label'				: '<?php print __esc('Create');?>',
					'action'			: function (data) {
						var inst = $.jstree.reference(data.reference);
						var obj = inst.get_node(data.reference);
						inst.create_node(obj, {}, 'last', function (new_node) {
							setTimeout(function () { inst.edit(new_node); },0);
						});
					}
				},
				'rename' : {
					'separator_before'	: false,
					'separator_after'	: false,
					'icon'				: 'fa fa-pencil-alt',
					'_disabled'			: false,
					'label'				: '<?php print __esc('Rename');?>',
					'action'			: function (data) {
						var inst = $.jstree.reference(data.reference);
						var obj = inst.get_node(data.reference);
						inst.edit(obj);
					}
				},
				'remove' : {
					'separator_before'	: false,
					'icon'				: 'fa fa-times',
					'separator_after'	: false,
					'_disabled'			: false,
					'label'				: '<?php print __esc('Delete');?>',
					'action'			: function (data) {
						var inst = $.jstree.reference(data.reference);
						var obj = inst.get_node(data.reference);
						if(inst.is_selected(obj)) {
							inst.delete_node(inst.get_selected());
						} else {
							inst.delete_node(obj);
						}
					}
				},
				'bst' : {
					'separator_before'	: true,
					'icon'				: 'fa fa-sort',
					'separator_after'	: false,
					'label'				: '<?php print __esc('Branch Sorting');?>',
					'action'			: false,
					'submenu' : {
						'inherit' : {
							'separator_before'	: false,
							'separator_after'	: false,
							'icon'				: getBranchSortIcon('inherit', nodeid),
							'label'				: '<?php print __esc('Inherit');?>',
							'action'			: function (data) {
								setBranchSortOrder('inherit', nodeid);
								var inst = $.jstree.reference(data.reference);
								var st = inst.get_state();
								var obj = inst.get_node();
								inst.refresh(obj);
								inst.load_node(nodeid, function() { this.set_state(st); });
							}
						},
						'manual' : {
							'separator_before'	: false,
							'separator_after'	: false,
							'icon'				: getBranchSortIcon('manual', nodeid),
							'label'				: '<?php print __esc('Manual');?>',
							'action'			: function (data) {
								setBranchSortOrder('manual', nodeid);
								var inst = $.jstree.reference(data.reference);
								var st = inst.get_state();
								var obj = inst.get_node();
								inst.refresh(obj);
								inst.load_node(nodeid, function() { this.set_state(st); });
							}
						},
						'alpha' : {
							'separator_before'	: false,
							'icon'				: getBranchSortIcon('alpha', nodeid),
							'separator_after'	: false,
							'label'				: '<?php print __esc('Alphabetic');?>',
							'action'			: function (data) {
								setBranchSortOrder('alpha', nodeid);
								var inst = $.jstree.reference(data.reference);
								var st = inst.get_state();
								var obj = inst.get_node();
								inst.refresh(obj);
								inst.load_node(nodeid, function() { this.set_state(st); });
							}
						},
						'natural' : {
							'separator_before'	: false,
							'icon'				: getBranchSortIcon('natural', nodeid),
							'separator_after'	: false,
							'label'				: '<?php print __esc('Natural');?>',
							'action'			: function (data) {
								setBranchSortOrder('natural', nodeid);
								var inst = $.jstree.reference(data.reference);
								var st = inst.get_state();
								var obj = inst.get_node();
								inst.refresh(obj);
								inst.load_node(nodeid, function () { this.set_state(st); });
							}
						},
						'numeric' : {
							'separator_before'	: false,
							'icon'				: getBranchSortIcon('numeric', nodeid),
							'separator_after'	: false,
							'label'				: '<?php print __esc('Numeric');?>',
							'action'			: function (data) {
								setBranchSortOrder('numeric', nodeid);
								var inst = $.jstree.reference(data.reference);
								var st = inst.get_state();
								var obj = inst.get_node();
								inst.refresh(obj);
								inst.load_node(nodeid, function () { this.set_state(st); });
							}
						}
					}
				},
				'ccp' : {
					'separator_before'	: true,
					'icon'				: 'fa fa-edit',
					'separator_after'	: false,
					'label'				: '<?php print __esc('Edit');?>',
					'action'			: false,
					'submenu' : {
						'cut' : {
							'separator_before'	: false,
							'separator_after'	: false,
							'icon'				: 'fa fa-cut',
							'label'				: '<?php print __esc('Cut');?>',
							'action'			: function (data) {
								var inst = $.jstree.reference(data.reference);
								var obj = inst.get_node(data.reference);
								if(inst.is_selected(obj)) {
									inst.cut(inst.get_selected());
								} else {
									inst.cut(obj);
								}
							}
						},
						'copy' : {
							'separator_before'	: false,
							'icon'				: 'fa fa-copy',
							'separator_after'	: false,
							'label'				: '<?php print __esc('Copy');?>',
							'action'			: function (data) {
								var inst = $.jstree.reference(data.reference);
								var obj = inst.get_node(data.reference);
								if(inst.is_selected(obj)) {
									inst.copy(inst.get_selected());
								} else {
									inst.copy(obj);
								}
							}
						},
						'paste' : {
							'separator_before'	: false,
							'icon'				: 'fa fa-clipboard',
							'_disabled'			: function (data) {
								return !$.jstree.reference(data.reference).can_paste();
							},
							'separator_after'	: false,
							'label'				: '<?php print __esc('Paste');?>',
							'action'			: function (data) {
								var inst = $.jstree.reference(data.reference);
								var obj = inst.get_node(data.reference);
								inst.paste(obj);
							}
						}
					}
				}
			};
		}

		function graphContext(nodeid) {
			return {
				'remove' : {
					'separator_before'	: false,
					'icon'				: 'fa fa-times',
					'separator_after'	: false,
					'_disabled'			: false, //(this.check('delete_node', data.reference, this.get_parent(data.reference), '')),
					'label'				: '<?php print __esc('Delete');?>',
					'action'			: function (data) {
						var inst = $.jstree.reference(data.reference);
						var obj = inst.get_node(data.reference);
						if(inst.is_selected(obj)) {
							inst.delete_node(inst.get_selected());
						} else {
							inst.delete_node(obj);
						}
					}
				},
				'ccp' : {
					'separator_before'	: true,
					'icon'				: 'fa fa-edit',
					'separator_after'	: false,
					'label'				: '<?php print __esc('Edit');?>',
					'action'			: false,
					'submenu' : {
						'cut' : {
							'separator_before'	: false,
							'separator_after'	: false,
							'icon'				: 'fa fa-cut',
							'label'				: '<?php print __esc('Cut');?>',
							'action'			: function (data) {
								var inst = $.jstree.reference(data.reference);
								var obj = inst.get_node(data.reference);
								if(inst.is_selected(obj)) {
									inst.cut(inst.get_selected());
								} else {
									inst.cut(obj);
								}
							}
						},
						'copy' : {
							'separator_before'	: false,
							'icon'				: 'fa fa-copy',
							'separator_after'	: false,
							'label'				: '<?php print __esc('Copy');?>',
							'action'			: function (data) {
								var inst = $.jstree.reference(data.reference);
								var obj = inst.get_node(data.reference);
								if(inst.is_selected(obj)) {
									inst.copy(inst.get_selected());
								} else {
									inst.copy(obj);
								}
							}
						}
					}
				}
			};
		}

		function siteContext(nodeid) {
			return {
				'remove' : {
					'separator_before'	: false,
					'icon'				: 'fa fa-times',
					'separator_after'	: false,
					'_disabled'			: false,
					'label'				: '<?php print __esc('Delete');?>',
					'action'			: function (data) {
						var inst = $.jstree.reference(data.reference);
						var obj = inst.get_node(data.reference);
						if(inst.is_selected(obj)) {
							inst.delete_node(inst.get_selected());
						} else {
							inst.delete_node(obj);
						}
					}
				}
			};
		}

		function hostContext(nodeid) {
			return {
				'remove' : {
					'separator_before'	: false,
					'icon'				: 'fa fa-times',
					'separator_after'	: false,
					'_disabled'			: false,
					'label'				: '<?php print __esc('Delete');?>',
					'action'			: function (data) {
						var inst = $.jstree.reference(data.reference);
						var obj = inst.get_node(data.reference);
						if(inst.is_selected(obj)) {
							inst.delete_node(inst.get_selected());
						} else {
							inst.delete_node(obj);
						}
					}
				},
				'hso' : {
					'separator_before'	: true,
					'separator_after'	: false,
					'icon'				: 'fa fa-sort',
					'label'				: '<?php print __esc('Sorting Type');?>',
					'action'			: false,
					'submenu' : {
						'hsgt' : {
							'separator_before'	: false,
							'icon'				: getHostSortIcon('hsgt', nodeid),
							'separator_after'	: false,
							'label'				: '<?php print __esc('Graph Template');?>',
							'action'			: function (data) {
								setHostSortOrder('hsgt', nodeid);
							}
						},
						'hsdq' : {
							'separator_before'	: false,
							'icon'				: getHostSortIcon('hsdq', nodeid),
							'separator_after'	: false,
							'label'				: '<?php print __esc('Data Query Index');?>',
							'action'			: function (data) {
								setHostSortOrder('hsdq', nodeid);
							}
						}
					}
				},
				'ccp' : {
					'separator_before'	: true,
					'icon'				: 'fa fa-edit',
					'separator_after'	: false,
					'label'				: '<?php print __esc('Edit');?>',
					'action'			: false,
					'submenu' : {
						'cut' : {
							'separator_before'	: false,
							'separator_after'	: false,
							'icon'				: 'fa fa-cut',
							'label'				: '<?php print __esc('Cut');?>',
							'action'			: function (data) {
								var inst = $.jstree.reference(data.reference),
									obj = inst.get_node(data.reference);
								if(inst.is_selected(obj)) {
									inst.cut(inst.get_selected());
								} else {
									inst.cut(obj);
								}
							}
						},
						'copy' : {
							'separator_before'	: false,
							'icon'				: 'fa fa-copy',
							'separator_after'	: false,
							'label'				: '<?php print __esc('Copy');?>',
							'action'			: function (data) {
								var inst = $.jstree.reference(data.reference),
									obj = inst.get_node(data.reference);
								if(inst.is_selected(obj)) {
									inst.copy(inst.get_selected());
								} else {
									inst.copy(obj);
								}
							}
						}
					}
				}
			};
		}
		</script>
		<?php
    }
}

function display_sites()
{
    if (get_nfilter_request_var('filter') != '') {
        $sql_where = 'WHERE
			name LIKE ' . db_qstr('%' . get_nfilter_request_var('filter') . '%') . '
			OR city LIKE ' . db_qstr('%' . get_nfilter_request_var('filter') . '%') . '
			OR state LIKE ' . db_qstr('%' . get_nfilter_request_var('filter') . '%') . '
			OR country LIKE ' . db_qstr('%' . get_nfilter_request_var('filter') . '%');
    } else {
        $sql_where = '';
    }

    $sites = db_fetch_assoc("SELECT * FROM sites $sql_where");

    if (cacti_sizeof($sites)) {
        foreach ($sites as $s) {
            print "<ul><li id='tsite:" . $s['id'] . "' data-jstree='{ \"type\" : \"site\"}'>" . html_escape($s['name']) . "</li></ul>\n";
        }
    }
}

function display_hosts()
{
    $sql_where = '';

    $site_ids = get_filter_request_var('site_id', FILTER_VALIDATE_IS_NUMERIC_LIST);

    if (get_nfilter_request_var('filter') != '') {
        // Grouped so the site condition below applies to both name matches.
        $sql_where .= '(h.hostname LIKE ' . db_qstr('%' . get_nfilter_request_var('filter') . '%') . '
			OR h.description LIKE ' . db_qstr('%' . get_nfilter_request_var('filter') . '%') . ')';
    }

    if ($site_ids != '') {
        $sql_where .= ($sql_where != '' ? ' AND ' : '') . 'h.site_id IN( ' . implode(',', array_map('intval', explode(',', $site_ids))) . ')';
    }

    $hosts = get_allowed_devices($sql_where, 'description', read_config_option('autocomplete_rows'));

    if (cacti_sizeof($hosts)) {
        foreach ($hosts as $h) {
            print "<ul><li id='thost:" . $h['id'] . "' data-jstree='{ \"type\" : \"device\"}'>" . html_escape($h['description']) . ' (' . html_escape($h['hostname']) . ')' . "</li></ul>\n";
        }
    }
}

function display_graphs()
{
    $sql_where = '';

    $site_ids = get_filter_request_var('site_id', FILTER_VALIDATE_IS_NUMERIC_LIST);
    $host_ids = get_filter_request_var('host_id', FILTER_VALIDATE_IS_NUMERIC_LIST);

    if (get_nfilter_request_var('filter') != '') {
        $sql_where .= 'WHERE (
			title_cache LIKE ' . db_qstr('%' . get_nfilter_request_var('filter') . '%') . '
			OR gt.name LIKE ' . db_qstr('%' . get_nfilter_request_var('filter') . '%') . ')
			AND local_graph_id > 0';
    } else {
        $sql_where .= 'WHERE local_graph_id > 0';
    }

    if ($site_ids != '') {
        $sql_where .= ($sql_where != '' ? ' AND ' : 'WHERE ') . 'h.site_id IN( ' . implode(',', array_map('intval', explode(',', $site_ids))) . ')';
    }

    if ($host_ids != '') {
        $sql_where .= ($sql_where != '' ? ' AND ' : 'WHERE ') . 'gl.host_id IN( ' . implode(',', array_map('intval', explode(',', $host_ids))) . ')';
    }

    $graphs = db_fetch_assoc("SELECT
		gtg.local_graph_id AS id,
		gtg.title_cache AS title,
		gt.name AS template_name
		FROM graph_templates_graph AS gtg
		LEFT JOIN graph_templates AS gt
		ON gt.id=gtg.graph_template_id
		LEFT JOIN graph_local AS gl
		ON gtg.local_graph_id = gl.id
		LEFT JOIN host as h
		ON gl.host_id = h.id
		$sql_where
		ORDER BY title_cache
		LIMIT " . read_config_option('autocomplete_rows'));

    if (cacti_sizeof($graphs)) {
        foreach ($graphs as $g) {
            if (is_graph_allowed($g['id'])) {
                print "<ul><li id='tgraph:" . $g['id'] . "' data-jstree='{ \"type\": \"graph\" }'>" . html_escape($g['title']) . '</li></ul>';
            }
        }
    }
}
