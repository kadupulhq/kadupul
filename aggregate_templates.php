<?php
/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

include_once('./include/auth.php');

cacti_require_post_actions(array('actions'));
include_once('./lib/api_aggregate.php');
include_once('./lib/data_query.php');

$aggregate_actions = array(
    1 => __('Delete')
);

/* set default action */
set_default_action();

if (get_request_var('action') == 'save') {
    if (isset_request_var('id') && get_filter_request_var('id') == 0 && isset_request_var('graph_template_id_prev') && get_filter_request_var('graph_template_id_prev') == 0) {
        set_request_var('action', 'edit');
    }
}

switch (get_request_var('action')) {
    case 'save':
        aggregate_form_save();
        break;
    case 'actions':
        aggregate_form_actions();
        break;
    case 'edit':
        top_header();
        aggregate_template_edit();
        bottom_footer();
        break;
    default:
        top_header();
        aggregate_template();
        bottom_footer();
        break;
}

/* --------------------------
    The Save Function
   -------------------------- */
/**
 * aggregate_form_save	the save function
 */
function aggregate_form_save()
{
    // Saving moved to /templates/aggregates/new and /templates/aggregates/{id}/edit, which save through
    // bin/legacy-aggregate-template-editor.php. While both pages coexist, an old form must not save:
    // the Symfony page checks a revision this one cannot.
    http_response_code(409);
    header('Cache-Control: private, no-store');
    print html_escape(__('This Aggregate Template form has expired. Open Aggregate Templates again and use the editor.'));

    exit;
}


function aggregate_get_graph_items($table, $id) {}

/* ------------------------
    The 'actions' function
   ------------------------ */
/**
 * aggregate_form_actions		the action function
 */
function aggregate_form_actions()
{
    /* ================= input validation ================= */
    get_filter_request_var('drp_action');
    /* ==================================================== */

    // Delete selected moved to /templates/aggregates/actions/delete. While both pages coexist, an
    // old form must neither confirm nor delete: the Symfony page checks a revision this one cannot.
    if (get_nfilter_request_var('drp_action') == '1') {
        http_response_code(409);
        header('Cache-Control: private, no-store');
        print html_escape(__('This Aggregate Template form has expired. Open Aggregate Templates again and use Delete selected.'));

        exit;
    }

    header('Location: aggregate_templates.php?header=false');
    exit;
}

/**
 * aggregate_template_edit	edit the color template
 */
function aggregate_template_edit()
{
    global $struct_aggregate_template;

    /* ================= input validation ================= */
    get_filter_request_var('id');
    /* ==================================================== */

    if (!isempty_request_var('id')) {
        $template = db_fetch_row_prepared(
            'SELECT *
			FROM aggregate_graph_templates
			WHERE id = ?',
            array(get_request_var('id'))
        );

        if (!cacti_sizeof($template)) {
            raise_message('aggregate_not_found', __('Aggregate Template not found.'), MESSAGE_LEVEL_ERROR);

            cacti_header('aggregate_templates.php');

            exit;
        }

        $header_label = __esc('Aggregate Template [edit: %s]', $template['name']);
    } else {
        $header_label = __('Aggregate Template [new]');
    }

    /* populate the graph template id if it's set */
    if (isset_request_var('graph_template_id') && !isset($template)) {
        /* ================= input validation ================= */
        get_filter_request_var('graph_template_id');
        /* ==================================================== */
        $template['graph_template_id'] = get_nfilter_request_var('graph_template_id');
        $template['id']                = 0;
    }

    form_start('aggregate_templates.php', 'template_edit');

    html_start_box($header_label, '100%', true, '3', 'center', '');

    $helper_string = '|host_description|';

    if (isset($template)) {
        $data_query = db_fetch_cell_prepared(
            'SELECT snmp_query_id
			FROM snmp_query_graph
			WHERE graph_template_id = ?',
            array($template['graph_template_id'])
        );

        if ($data_query > 0) {
            $data_query_info = get_data_query_array($data_query);
            foreach ($data_query_info['fields'] as $field_name => $field_array) {
                if ($field_array['direction'] == 'input' || $field_array['direction'] == 'input-output') {
                    $helper_string .= ($helper_string != '' ? ', ' : '') . '|query_' . $field_name . '|';
                }
            }
        }
    }

    // Append the helper string
    $struct_aggregate_template['suggestions'] = array(
        'method' => 'other',
        'friendly_name' => __('Prefix Replacement Values'),
        'description' => __('You may use these replacement values for the Prefix in the Aggregate Graph'),
        'value' => $helper_string
    );

    draw_edit_form(
        array(
            'config' => array('no_form_tag' => true),
            'fields' => inject_form_variables($struct_aggregate_template, (isset($template) ? $template : array()))
        )
    );

    html_end_box(true, true);

    if (isset($template)) {
        draw_aggregate_graph_items_list(0, $template['graph_template_id'], $template);

        /* Draw Graph Configuration form, so user can override some parameters from graph template */
        draw_aggregate_template_graph_config($template['id'], $template['graph_template_id']);
    }

    form_hidden_box('id', (isset($template['id']) ? $template['id'] : '0'), '0');
    form_hidden_box('save_component_template', '1', '');
    form_save_button('aggregate_templates.php', 'return', 'id');

    ?>
	<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute();?>>

	$(function() {
		if ($('#id').val() == 0) {
			$('[id^="agg_total_"]').prop('checked', true);
		}

		if ($('#graph_template_id').val() == 0) {
			$('#row_name').hide();
			$('#row_spacer1').hide();
			$('#row_gprint_prefix').hide();
			$('#row_gprint_format').hide();
			$('#row_graph_type').hide();
			$('#row_total').hide();
			$('#row_total_type').hide();
			$('#row_total_prefix').hide();
			$('#row_order_type').hide();

			$('#graph_template_id').on('change', function() {
				$('#template_edit').submit();
			});

			$('#save_component_template').parent().next('table').css('display', 'none');
		} else {
			$('#graph_template_id').prop('disabled', true);
			if ($('#graph_template_id').selectmenu('instance') !== undefined) {
				$('#graph_template_id').selectmenu('disable');
			}
		}

		$('#total').on('change', function() {
			changeTotals();
		});

		$('#total_type').on('change', function() {
			changeTotalsType();
		});

		$('input[id^="agg_total"], input[id^="agg_skip"]').on('click', function() {
			id = $(this).attr('id');

			if (id.indexOf('skip') > 0) {
				altId = id.replace('skip', 'total');
			} else {
				altId = id.replace('total', 'skip');
			}

			if ($('#'+id).is(':checked')) {
				$('#'+altId).prop('checked', false);
			} else {
				$('#'+altId).prop('checked', true);
			}

			updateSaveButton();
		});

		changeTotals();

		updateSaveButton();
	});

	function updateSaveButton() {
		if ($('input[id^="agg_total"]').is(':checked')) {
			$('#submit').prop('disabled', false);

			if ($('#submit').button('instance')) {
				$('#submit').button('enable');
			}
		} else {
			$('#submit').prop('disabled', true);

			if ($('#submit').button('instance')) {
				$('#submit').button('disable');
			}
		}
	}

	function changeTotals() {
		switch ($('#total').val()) {
			case '<?php print AGGREGATE_TOTAL_NONE;?>':
				$('#row_total_type').hide();
				$('#row_total_prefix').hide();
				$('#row_order_type').show();
				break;
			case '<?php print AGGREGATE_TOTAL_ALL;?>':
				$('#row_total_type').show();
				$('#row_total_prefix').show();
				$('#row_order_type').show();
				changeTotalsType();
				break;
			case '<?php print AGGREGATE_TOTAL_ONLY;?>':
				$('#row_total_type').show();
				$('#row_total_prefix').show();
				//$('#order_type').prop('disabled', true);
				changeTotalsType();
				break;
		}
	}

	function changeTotalsType() {
		if ($('#total_type').val() == <?php print AGGREGATE_TOTAL_TYPE_SIMILAR;?>) {
			if ($('#total_prefix').val() == '' && $('#id').val() == 0) {
				$('#total_prefix').attr('value', <?php print json_encode(__('Total'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);?>);
			}
		} else if ($('#total_type').val() == <?php print AGGREGATE_TOTAL_TYPE_ALL;?>) {
			if ($('#total_prefix').val() == '' && $('#id').val() == 0) {
				$('#total_prefix').attr('value', <?php print json_encode(__('All Items'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);?>);
			}
		}
	}
	</script>
	<?php
}

/**
 * aggregate_template
 */
function aggregate_template()
{
    global $aggregate_actions, $item_rows;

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
        'sort_column' => array(
            'filter' => FILTER_CALLBACK,
            'default' => 'pgt.name',
            'options' => array('options' => 'sanitize_search_string')
        ),
        'sort_direction' => array(
            'filter' => FILTER_CALLBACK,
            'default' => 'ASC',
            'options' => array('options' => 'sanitize_search_string')
        ),
        'has_graphs' => array(
            'filter' => FILTER_VALIDATE_REGEXP,
            'options' => array('options' => array('regexp' => '(true|false)')),
            'pageset' => true,
            'default' => read_config_option('default_has') == 'on' ? 'true' : 'false'
        )
    );

    validate_store_request_vars($filters, 'sess_agg_tmp');
    /* ================= input validation ================= */

    if (get_request_var('rows') == '-1') {
        $rows = read_config_option('num_rows_table');
    } else {
        $rows = get_request_var('rows');
    }

    html_start_box(__('Aggregate Templates'), '100%', '', '3', 'center', 'aggregate_templates.php?action=edit');

    $filter_html = '<tr class="even">
		<td>
			<form id="forms">
				<table class="filterTable">
					<tr>
						<td>
							' . __('Search') . '
						</td>
						<td>
							<input type="text" class="ui-state-default ui-corner-all" id="filter" size="25" value="' . html_escape_request_var('filter') . '">
						</td>
						<td>
							' . __('Templates') . '
						</td>
						<td>
							<select id="rows">
							<option value="-1" ';

    if (get_request_var("rows") == "-1") {
        $filter_html .= 'selected';
    }

    $filter_html .= '>' . __('Default') . '</option>';
    if (cacti_sizeof($item_rows)) {
        foreach ($item_rows as $key => $value) {
            $filter_html .= "<option value='" . $key . "'";
            if (get_request_var("rows") == $key) {
                $filter_html .= " selected";
            }
            $filter_html .= ">" . $value . "</option>";
        }
    }

    $filter_html .= '</select>
						</td>
						<td>
							<span>
								<input type="checkbox" id="has_graphs" ' . (get_request_var('has_graphs') == 'true' ? 'checked' : '') . '>
								<label for="has_graphs">' . __('Has Graphs') . '</label>
							</span>
						</td>
						<td>
							<span>
								<input type="submit" class="ui-button ui-corner-all ui-widget" value="' . __esc('Go') . '" id="go">
								<input type="button" class="ui-button ui-corner-all ui-widget" value="' . __esc('Clear') . '" id="clear">
							</span>
						</td>
					</tr>
				</table>
			</form>
		</td>
	</tr>';

    print $filter_html;

    html_end_box();

    /* form the 'where' clause for our main sql query */
    $sql_where = '';
    if (get_request_var('filter') != '') {
        $sql_where = 'WHERE (pgt.name LIKE ' . db_qstr('%' . get_request_var('filter') . '%') . ' OR gt.name LIKE ' . db_qstr('%' . get_request_var('filter') . '%') . ')';
    }

    if (get_request_var('has_graphs') == 'true') {
        $sql_where .= ($sql_where != '' ? ' AND ' : 'WHERE ') . 'graphs.graphs>0';
    }

    $total_rows = db_fetch_cell("SELECT
		COUNT(pgt.id)
		FROM aggregate_graph_templates AS pgt
		LEFT JOIN (
			SELECT aggregate_template_id, COUNT(*) AS graphs
			FROM aggregate_graphs
			GROUP BY aggregate_template_id
		) AS graphs
		ON pgt.id=graphs.aggregate_template_id
		LEFT JOIN graph_templates AS gt
		ON gt.id=pgt.graph_template_id
		$sql_where");

    $sql_order = get_order_string();
    $sql_limit = ' LIMIT ' . ($rows * (get_request_var('page') - 1)) . ',' . $rows;

    $template_list = db_fetch_assoc("SELECT pgt.*, graphs.graphs, gt.name AS graph_template_name
		FROM aggregate_graph_templates AS pgt
		LEFT JOIN (
			SELECT aggregate_template_id, COUNT(*) AS graphs
			FROM aggregate_graphs
			GROUP BY aggregate_template_id
		) AS graphs
		ON pgt.id=graphs.aggregate_template_id
		LEFT JOIN graph_templates AS gt
		ON gt.id=pgt.graph_template_id
		$sql_where
		$sql_order
		$sql_limit");

    $nav = html_nav_bar('aggregate_templates.php', MAX_DISPLAY_PAGES, get_request_var('page'), $rows, $total_rows, 5, __('Aggregate Templates'), 'page', 'main');

    form_start('aggregate_templates.php', 'chk');

    print $nav;

    html_start_box('', '100%', '', '3', 'center', '');

    $display_text = array(
        'pgt.name'            => array('display' => __('Template Title'), 'align' => 'left', 'sort' => 'ASC'),
        'nosort'              => array('display' => __('Deletable'), 'align' => 'right', 'tip' => __('Aggregate Templates that are in use cannot be Deleted.  In use is defined as being referenced by an Aggregate.')),
        'graphs.graphs'       => array('display' => __('Graphs Using'), 'align' => 'right', 'sort' => 'DESC'),
        'graph_template_name' => array('display' => __('Graph Template'), 'align' => 'left', 'sort' => 'ASC')
    );

    html_header_sort_checkbox($display_text, get_request_var('sort_column'), get_request_var('sort_direction'), false);

    if (cacti_sizeof($template_list)) {
        foreach ($template_list as $template) {
            if ($template['graphs'] > 0) {
                $disabled = true;
            } else {
                $disabled = false;
            }

            form_alternate_row('line' . $template['id'], true, $disabled);
            form_selectable_cell(filter_value($template['name'], get_request_var('filter'), 'aggregate_templates.php?action=edit&id=' . $template['id'] . '&page=1'), $template['id']);
            form_selectable_cell($disabled ? __('No') : __('Yes'), $template['id'], '', 'right');
            form_selectable_cell('<a class="linkEditMain" href="' . html_escape('aggregate_graphs.php?reset=true&template_id=' . $template['id']) . '">' . number_format_i18n($template['graphs'], '-1') . '</a>', $template['id'], '', 'right');
            form_selectable_cell(filter_value($template['graph_template_name'], get_request_var('filter')), $template['id']);
            form_checkbox_cell($template['graph_template_name'], $template['id'], $disabled);
            form_end_row();
        }
    } else {
        print "<tr class='tableRow'><td colspan='" . (cacti_sizeof($display_text) + 1) . "'><em>" . __('No Aggregate Templates Found') . "</em></td></tr>";
    }

    html_end_box(false);

    if (cacti_sizeof($template_list)) {
        /* put the nav bar on the bottom as well */
        print $nav;
    }

    /* draw the dropdown containing a list of available actions for this form */
    draw_actions_dropdown($aggregate_actions);

    form_end();

    ?>
	<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute();?>>

	function applyFilter() {
		strURL  = 'aggregate_templates.php';
		strURL += '?rows=' + $('#rows').val();
		strURL += '&has_graphs=' + $('#has_graphs').is(':checked');
		strURL += '&filter=' + $('#filter').val();
		strURL += '&header=false';
		loadPageNoHeader(strURL);
	}

	function clearFilter() {
		strURL = 'aggregate_templates.php?clear=1&header=false';
		loadPageNoHeader(strURL);
	}

	$(function() {
		$('#clear').on('click', function() {
			clearFilter();
		});

		$('#has_graphs').on('click', function() {
			applyFilter();
		});

		$('#rows').on('change', function() {
			applyFilter();
		});

		$('#forms').on('submit', function(event) {
			event.preventDefault();
			applyFilter();
		});
	});
	</script>
	<?php
}
