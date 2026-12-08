<?php
/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

include('./include/auth.php');

cacti_require_post_actions(array('actions', 'item_add_gt', 'item_remove_gt', 'item_add_dq', 'item_remove_dq'));
include_once('./lib/api_data_source.php');
include_once('./lib/api_device.php');
include_once('./lib/api_graph.php');
include_once('./lib/api_tree.php');
include_once('./lib/data_query.php');
include_once('./lib/poller.php');
include_once('./lib/template.php');

$host_actions = array(
    1 => __('Delete'),
    2 => __('Duplicate'),
    3 => __('Sync Devices')
);

/* set default action */
set_default_action();

api_plugin_hook('device_template_top');

switch (get_request_var('action')) {
    case 'save':
        form_save();

        break;
    case 'actions':
        form_actions();

        break;
    case 'item_add_gt':
    case 'item_add_dq':
    case 'item_remove_gt':
    case 'item_remove_dq':
        // These changes moved to Symfony; an old form must not write.
        device_template_form_expired();

        break;
    case 'item_remove_gt_confirm':
        device_template_symfony_redirect('graph-templates', get_filter_request_var('host_template_id'), get_filter_request_var('id'));

        break;
    case 'item_remove_dq_confirm':
        device_template_symfony_redirect('data-queries', get_filter_request_var('host_template_id'), get_filter_request_var('id'));

        break;
    case 'edit':
        device_template_symfony_redirect('', get_filter_request_var('id'), 0);

        break;
    default:
        top_header();

        template();

        bottom_footer();
        break;
}

/**
 * Answer an old device template form, which Symfony now handles, without
 * writing.
 */
function device_template_form_expired()
{
    http_response_code(409);
    header('Cache-Control: private, no-store');
    print html_escape(__('This Device Template form has expired. Open the device template again and use its current form.'));

    exit;
}

/**
 * The Symfony page for a device template editor request. Relative targets keep
 * subdirectory installations working. The identities are integers: the caller
 * validated them with get_filter_request_var().
 */
function device_template_symfony_target($kind, $template_id, $item_id)
{
    if (empty($template_id)) {
        // A removal link without its template has nothing to open but the list.
        return $kind === '' ? 'app.php/templates/devices/new' : 'app.php/templates/devices';
    }

    if ($kind !== '' && !empty($item_id)) {
        return 'app.php/templates/devices/' . (int) $template_id . '/' . $kind . '/' . (int) $item_id . '/remove';
    }

    return 'app.php/templates/devices/' . (int) $template_id . '/edit';
}

function device_template_symfony_redirect($kind, $template_id, $item_id)
{
    header('Location: ' . device_template_symfony_target($kind, $template_id, $item_id), true, 302);
    exit;
}

/* --------------------------
    The Save Function
   -------------------------- */

function form_save()
{
    if (isset_request_var('save_component_template')) {
        // Device template settings moved to Symfony; an old settings form must not write.
        device_template_form_expired();
    }
}

/* ------------------------
    The "actions" function
   ------------------------ */

function form_actions()
{
    global $host_actions;

    /* ================= input validation ================= */
    get_filter_request_var('drp_action', FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '/^([a-zA-Z0-9_]+)$/')));
    /* ==================================================== */

    /* if we are to save this form, instead of display it */
    if (isset_request_var('selected_items')) {
        $selected_items = sanitize_unserialize_selected_items(get_nfilter_request_var('selected_items'));

        if ($selected_items != false) {
            if (get_nfilter_request_var('drp_action') == '1') { // delete
                db_execute('DELETE FROM host_template WHERE ' . array_to_sql_or($selected_items, 'id'));
                db_execute('DELETE FROM host_template_snmp_query WHERE ' . array_to_sql_or($selected_items, 'host_template_id'));
                db_execute('DELETE FROM host_template_graph WHERE ' . array_to_sql_or($selected_items, 'host_template_id'));

                /* "undo" any device that is currently using this template */
                db_execute('UPDATE host SET host_template_id = 0 WHERE deleted = "" AND ' . array_to_sql_or($selected_items, 'host_template_id'));
            } elseif (get_nfilter_request_var('drp_action') == '2') { // duplicate
                for ($i = 0;($i < cacti_count($selected_items));$i++) {
                    api_duplicate_device_template($selected_items[$i], get_nfilter_request_var('title_format'));
                }
            } elseif (get_nfilter_request_var('drp_action') == '3') { // sync
                for ($i = 0;($i < cacti_count($selected_items));$i++) {
                    api_device_template_sync_template($selected_items[$i]);
                }
            }
        }

        header('Location: host_templates.php?header=false');
        exit;
    }

    /* setup some variables */
    $host_list = '';
    $i = 0;

    /* loop through each of the host templates selected on the previous page and get more info about them */
    foreach ($_POST as $var => $val) {
        if (preg_match('/^chk_([0-9]+)$/', $var, $matches)) {
            /* ================= input validation ================= */
            input_validate_input_number($matches[1]);
            /* ==================================================== */

            $host_list .= '<li>' . html_escape(db_fetch_cell_prepared('SELECT name FROM host_template WHERE id = ?', array($matches[1]))) . '</li>';
            $host_array[$i] = $matches[1];

            $i++;
        }
    }

    top_header();

    form_start('host_templates.php');

    html_start_box(escape_page_action($host_actions, get_nfilter_request_var('drp_action')), '60%', '', '3', 'center', '');

    if (isset($host_array) && cacti_sizeof($host_array)) {
        if (get_request_var('drp_action') == '1') { // delete
            print "<tr>
				<td class='textArea'>
					<p>" . __('Click \'Continue\' to delete the following Device Template(s).') . "</p>
					<div class='itemlist'><ul>$host_list</ul></div>
				</td>
			</tr>\n";

            $save_html = "<input type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo' value='" . __esc('Cancel') . "'>&nbsp;<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue') . "' title='" . __esc('Delete Device Template(s)') . "'>";
        } elseif (get_request_var('drp_action') == '2') { // duplicate
            print "<tr>
				<td class='textArea'>
					<p>" . __('Click \'Continue\' to duplicate the following Device Template(s).  Optionally change the title for the new Device Template(s).') . "</p>
					<div class='itemlist'><ul>$host_list</ul></div>
					<p><strong>" . __('Title Format:') . "</strong><br>\n";

            form_text_box('title_format', '<template_title> (1)', '', '255', '30', 'text');

            print "</p>
				</td>
			</tr>\n";

            $save_html = "<input type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo' value='" . __esc('Cancel') . "'>&nbsp;<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue') . "' title='" . __esc('Duplicate Device Template(s)') . "'>";
        } elseif (get_request_var('drp_action') == '3') { // sync devices
            print "<tr>
				<td class='textArea'>
					<p>" . __('Click \'Continue\' to Synchronize Devices associated with the selected Device Template(s).  Note that this action may take some time depending on the number of Devices mapped to the Device Template.') . "</p>
					<div class='itemlist'><ul>$host_list</ul></div>\n";

            print "</p>
				</td>
			</tr>\n";

            $save_html = "<input type='button' class='ui-button ui-corner-all ui-widget cactiReturnTo' value='" . __esc('Cancel') . "'>&nbsp;<input type='submit' class='ui-button ui-corner-all ui-widget' value='" . __esc('Continue') . "' title='" . __esc('Sync Devices to Device Template(s)') . "'>";
        }
    } else {
        raise_message(40);
        header('Location: host_templates.php?header=false');
        exit;
    }

    print "<tr>
		<td class='saveRow'>
			<input type='hidden' name='action' value='actions'>
			<input type='hidden' name='selected_items' value='" . (isset($host_array) ? serialize($host_array) : '') . "'>
			<input type='hidden' name='drp_action' value='" . html_escape(get_request_var('drp_action')) . "'>
			$save_html
		</td>
	</tr>\n";

    html_end_box();

    form_end();

    bottom_footer();
}

/* ---------------------
    Template Functions
   --------------------- */

function template()
{
    global $host_actions, $item_rows, $device_classes;

    /* ================= input validation and session storage ================= */
    $filters = array(
        'rows' => array(
            'filter' => FILTER_VALIDATE_INT,
            'pageset' => true,
            'default' => '-1'
        ),
        'page' => array(
            'filter' => FILTER_VALIDATE_INT,
            'default' => '1'
        ),
        'filter' => array(
            'filter' => FILTER_DEFAULT,
            'pageset' => true,
            'default' => ''
        ),
        'graph_template' => array(
            'filter' => FILTER_DEFAULT,
            'pageset' => true,
            'default' => '-1'
        ),
        'class' => array(
            'filter' => FILTER_CALLBACK,
            'default' => '-1',
            'pageset' => true,
            'sort'    => 'ASC',
            'options' => array('options' => 'sanitize_search_string')
        ),
        'sort_column' => array(
            'filter' => FILTER_CALLBACK,
            'default' => 'name',
            'options' => array('options' => 'sanitize_search_string')
        ),
        'sort_direction' => array(
            'filter' => FILTER_CALLBACK,
            'default' => 'ASC',
            'options' => array('options' => 'sanitize_search_string')
        ),
        'has_hosts' => array(
            'filter' => FILTER_VALIDATE_REGEXP,
            'options' => array('options' => array('regexp' => '(true|false)')),
            'pageset' => true,
            'default' => read_config_option('default_has') == 'on' ? 'true' : 'false'
        )
    );

    validate_store_request_vars($filters, 'sess_ht');
    /* ================= input validation ================= */

    if (get_request_var('rows') == '-1') {
        $rows = read_config_option('num_rows_table');
    } else {
        $rows = get_request_var('rows');
    }

    html_start_box(__('Device Templates'), '100%', '', '3', 'center', 'app.php/templates/devices/new');

    ?>
	<tr class='even noprint'>
		<td>
		<form id='form_host_template' action='host_templates.php'>
			<table class='filterTable'>
				<tr>
					<td>
						<?php print __('Class');?>
					</td>
					<td>
						<select id='class'>
							<option value='-1'<?php print (get_request_var('class') == '-1' ? ' selected>' : '>') . __('All');?></option>
							<?php
                            if (cacti_sizeof($device_classes)) {
                                foreach ($device_classes as $key => $value) {
                                    print "<option value='" . $key . "'";
                                    if (get_request_var('class') == $key) {
                                        print ' selected';
                                    } print '>' . html_escape($value) . "</option>\n";
                                }
                            }
    ?>
						</select>
					</td>
					<td>
						<?php print __('Graph Template');?>
					</td>
					<td>
						<select id='graph_template'>
							<option value='-1'<?php print (get_request_var('graph_template') == '-1' ? ' selected>' : '>') . __('All');?></option>
							<?php
    if (get_request_var('class') == -1) {
        $graph_templates = db_fetch_assoc('SELECT DISTINCT id, name
									FROM (
										SELECT gt.id, gt.name
										FROM graph_templates AS gt
										INNER JOIN host_template_graph AS htg
										ON htg.graph_template_id = gt.id
										UNION
										SELECT gt.id, gt.name
										FROM graph_templates AS gt
										INNER JOIN snmp_query_graph AS sqg
										ON gt.id = sqg.graph_template_id
										INNER JOIN host_template_snmp_query AS htsq
										ON sqg.snmp_query_id = htsq.snmp_query_id
									) AS rs
									ORDER BY name');
    } else {
        $graph_templates = db_fetch_assoc_prepared(
            'SELECT DISTINCT ht.id, ht.name
									FROM (
										SELECT gt.id, gt.name, htg.host_template_id
										FROM graph_templates AS gt
										INNER JOIN host_template_graph AS htg
										ON htg.graph_template_id = gt.id
										UNION
										SELECT gt.id, gt.name, htsq.host_template_id
										FROM graph_templates AS gt
										INNER JOIN snmp_query_graph AS sqg
										ON gt.id = sqg.graph_template_id
										INNER JOIN host_template_snmp_query AS htsq
										ON sqg.snmp_query_id = htsq.snmp_query_id
									) AS rs
									INNER JOIN host_template AS ht
									ON rs.host_template_id = ht.id
									WHERE ht.id = ?
									ORDER BY name',
            array(get_request_var('class'))
        );
    }

    if (cacti_sizeof($graph_templates)) {
        foreach ($graph_templates as $row) {
            print "<option value='" . $row['id'] . "'" . (get_request_var('graph_template') == $row['id'] ? ' selected ' : '') . '>' . html_escape($row['name']) . '</option>';
        }
    }
    ?>
						</select>
					</td>
					<td>
						<span>
							<input type='button' class='ui-button ui-corner-all ui-widget' id='refresh' value='<?php print __esc('Go');?>' title='<?php print __esc('Set/Refresh Filters');?>'>
							<input type='button' class='ui-button ui-corner-all ui-widget' id='clear' value='<?php print __esc('Clear');?>' title='<?php print __esc('Clear Filters');?>'>
						</span>
					</td>
				</tr>
			</table>
			<table class='filterTable'>
				<tr>
					<td>
						<?php print __('Search');?>
					</td>
					<td>
						<input type='text' class='ui-state-default ui-corner-all' id='filter' size='25' value='<?php print html_escape_request_var('filter');?>'>
					</td>
					<td>
						<?php print __('Device Templates');?>
					</td>
					<td>
						<select id='rows'>
							<option value='-1'<?php print (get_request_var('rows') == '-1' ? ' selected>' : '>') . __('Default');?></option>
							<?php
    if (cacti_sizeof($item_rows)) {
        foreach ($item_rows as $key => $value) {
            print "<option value='" . $key . "'";
            if (get_request_var('rows') == $key) {
                print ' selected';
            } print '>' . html_escape($value) . "</option>\n";
        }
    }
    ?>
						</select>
					</td>
					<td>
						<span>
							<input type='checkbox' id='has_hosts' <?php print(get_request_var('has_hosts') == 'true' ? 'checked' : '');?>>
							<label for='has_hosts'><?php print __('Has Devices');?></label>
						</span>
					</td>
				</tr>
			</table>
		</form>
		</td>
		<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute();?>>
		function applyFilter() {
			strURL  = 'host_templates.php?header=false';
			strURL += '&filter='+$('#filter').val();
			strURL += '&class='+$('#class').val();
			strURL += '&rows='+$('#rows').val();
			strURL += '&graph_template='+$('#graph_template').val();
			strURL += '&has_hosts='+$('#has_hosts').is(':checked');
			loadPageNoHeader(strURL);
		}

		function clearFilter() {
			strURL = 'host_templates.php?clear=1&header=false';
			loadPageNoHeader(strURL);
		}

		$(function() {
			$('#graph_template, #class, #rows').on('change', function() {
				applyFilter();
			});

			$('#refresh, #has_hosts').on('click', function() {
				applyFilter();
			});

			$('#clear').on('click', function() {
				clearFilter();
			});

			$('#form_host_template').on('submit', function(event) {
				event.preventDefault();
				applyFilter();
			});
		});
		</script>
	</tr>
	<?php

    html_end_box();

    /* form the 'where' clause for our main sql query */
    $sql_where = '';
    $sql_join  = '';

    if (get_request_var('filter') != '') {
        $sql_where .= ($sql_where != '' ? ' AND ' : 'WHERE ') . '(ht.name LIKE ' . db_qstr('%' . get_request_var('filter') . '%') . ')';
    }

    if (get_request_var('class') != '-1') {
        $sql_where .= ($sql_where != '' ? ' AND ' : 'WHERE ') . '(ht.class = ' . db_qstr(get_request_var('class')) . ')';
    }

    if (get_request_var('graph_template') != '-1') {
        $sql_where .= ($sql_where != '' ? ' AND ' : 'WHERE ') . '(gt_id = ' . get_filter_request_var('graph_template') . ')';
        $sql_join   = "INNER JOIN (
			SELECT DISTINCT host_template_id, id AS gt_id
			FROM (
				SELECT htg.host_template_id, gt.id
				FROM graph_templates AS gt
				INNER JOIN host_template_graph AS htg
				ON htg.graph_template_id = gt.id
				UNION
				SELECT htsq.host_template_id, gt.id
				FROM graph_templates AS gt
				INNER JOIN snmp_query_graph AS sqg
				ON gt.id = sqg.graph_template_id
				INNER JOIN host_template_snmp_query AS htsq
				ON sqg.snmp_query_id = htsq.snmp_query_id
			) AS rs
		) AS htdata
		ON htdata.host_template_id = ht.id";
    }

    if (get_request_var('has_hosts') == 'true') {
        $sql_having = 'HAVING hosts > 0';
    } else {
        $sql_having = '';
    }

    $total_rows = db_fetch_cell("SELECT COUNT(`rows`)
		FROM (
			SELECT
			COUNT(ht.id) AS `rows`, COUNT(DISTINCT host.id) AS hosts
			FROM host_template AS ht
			$sql_join
			LEFT JOIN host
			ON host.host_template_id = ht.id
			$sql_where
			GROUP BY ht.id
			$sql_having
		) AS rs");

    $sql_order = get_order_string();
    $sql_limit = ' LIMIT ' . ($rows * (get_request_var('page') - 1)) . ',' . $rows;

    $template_list = db_fetch_assoc("SELECT
		ht.id, ht.name, ht.class, COUNT(DISTINCT host.id) AS hosts
		FROM host_template AS ht
		$sql_join
		LEFT JOIN host
		ON host.host_template_id=ht.id
		$sql_where
		GROUP BY ht.id
		$sql_having
		$sql_order
		$sql_limit");

    $display_text = array(
        'name' => array(
            'display' => __('Device Template Name'),
            'align' => 'left',
            'sort' => 'ASC',
            'tip' => __('The name of this Device Template.')
        ),
        'ht.class' => array(
            'display' => __('Device Class'),
            'align' => 'left',
            'sort' => 'ASC',
            'tip' => __('The Class of this Device Template.  The Class Name should be representative of its function.')
        ),
        'ht.id' => array(
            'display' => __('ID'),
            'align' => 'right',
            'sort' => 'ASC',
            'tip' => __('The internal database ID for this Device Template.  Useful when performing automation or debugging.')
        ),
        'nosort' => array(
            'display' => __('Deletable'),
            'align' => 'right',
            'sort' => '',
            'tip' => __('Device Templates in use cannot be Deleted.  In use is defined as being referenced by a Device.')
        ),
        'hosts' => array(
            'display' => __('Devices Using'),
            'align' => 'right',
            'sort' => 'DESC',
            'tip' => __('The number of Devices using this Device Template.')
        )
    );

    $nav = html_nav_bar('host_templates.php?filter=' . get_request_var('filter'), MAX_DISPLAY_PAGES, get_request_var('page'), $rows, $total_rows, cacti_sizeof($display_text) + 1, __('Device Templates'), 'page', 'main');

    form_start('host_templates.php', 'chk');

    print $nav;

    html_start_box('', '100%', '', '3', 'center', '');

    html_header_sort_checkbox($display_text, get_request_var('sort_column'), get_request_var('sort_direction'), false);

    $i = 0;
    if (cacti_sizeof($template_list)) {
        foreach ($template_list as $template) {
            if ($template['hosts'] > 0) {
                $disabled = true;
            } else {
                $disabled = false;
            }

            form_alternate_row('line' . $template['id'], true, $disabled);
            form_selectable_cell(filter_value($template['name'], get_request_var('filter'), 'app.php/templates/devices/' . $template['id'] . '/edit'), $template['id']);

            if ($template['class'] != '') {
                form_selectable_cell($device_classes[$template['class']], $template['id']);
            } else {
                form_selectable_cell(__('Unassigned'), $template['id']);
            }

            form_selectable_cell($template['id'], $template['id'], '', 'right');
            form_selectable_cell($disabled ? __('No') : __('Yes'), $template['id'], '', 'right');
            form_selectable_cell('<a class="linkEditMain" href="' . html_escape('host.php?reset=true&host_template_id=' . $template['id']) . '">' . number_format_i18n($template['hosts'], '-1') . '</a>', $template['id'], '', 'right');
            form_checkbox_cell($template['name'], $template['id'], $disabled);
            form_end_row();
        }
    } else {
        print "<tr class='tableRow'><td colspan='" . (cacti_sizeof($display_text) + 1) . "'><em>" . __('No Device Templates Found') . "</em></td></tr>\n";
    }
    html_end_box(false);

    if (cacti_sizeof($template_list)) {
        print $nav;
    }

    /* draw the dropdown containing a list of available actions for this form */
    draw_actions_dropdown($host_actions);

    form_end();
}
