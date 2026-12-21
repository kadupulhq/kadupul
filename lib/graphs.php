<?php

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

function get_graph_template_details($local_graph_id)
{
    global $config;

    $graph_local = db_fetch_row_prepared(
        'SELECT gl.*, gt.name AS template_name, sqg.name AS query_name
		FROM graph_local AS gl
		LEFT JOIN graph_templates AS gt
		ON gl.graph_template_id = gt.id
		LEFT JOIN snmp_query_graph AS sqg
		ON sqg.id = gl.snmp_query_graph_id
		WHERE gl.id = ?',
        array($local_graph_id)
    );

    $aggregate = db_fetch_row_prepared(
        'SELECT agt.id, agt.name
		FROM aggregate_graphs AS ag
		LEFT JOIN aggregate_graph_templates AS agt
		ON ag.aggregate_template_id=agt.id
		WHERE local_graph_id = ?',
        array($local_graph_id)
    );

    if (!empty($aggregate)) {
        $url = $config['url_path'] . 'aggregate_graphs.php?action=edit&id=';

        if (!empty($aggregate['id'])) {
            return array(
                'id'                => $local_graph_id,
                'name'              => $aggregate['name'],
                'graph_description' => __('Aggregated Device'),
                'url'               => $url . $local_graph_id,
                'source'            => GRAPH_SOURCE_AGGREGATE,
            );
        } else {
            return array(
                'id'                => $local_graph_id,
                'name'              => __('Not Templated'),
                'graph_description' => __('Not Applicable'),
                'url'               => $url . $local_graph_id,
                'source'            => GRAPH_SOURCE_AGGREGATE,
            );
        }
    } elseif ($graph_local['graph_template_id'] == 0) {
        return array(
            'id'     => $local_graph_id,
            'name'   => __('Not Templated'),
            'url'    => '',
            'source' => GRAPH_SOURCE_PLAIN,
        );
    } elseif ($graph_local['snmp_query_id'] > 0 && $graph_local['snmp_query_graph_id'] > 0) {
        $url = $config['url_path'] . 'data_queries.php' .
            '?action=item_edit' .
            '&id=' . $graph_local['snmp_query_graph_id'] .
            '&snmp_query_id=' . $graph_local['snmp_query_id'];

        return array(
            'id'     => $graph_local['snmp_query_graph_id'],
            'name'   => (!empty($graph_local['query_name']) ? $graph_local['query_name'] : __('Not Found')),
            'url'    => $url,
            'source' => GRAPH_SOURCE_DATA_QUERY
        );
    } elseif ($graph_local['snmp_query_id'] > 0 && $graph_local['snmp_query_graph_id'] == 0) {
        return array(
            'id'     => 0,
            'name'   => __('Damaged Graph'),
            'url'    => '',
            'source' => GRAPH_SOURCE_DATA_QUERY
        );
    } else {
        if (!empty($graph_local['template_name'])) {
            $url = $config['url_path'] . 'graph_templates.php?action=template_edit&id=' . $graph_local['graph_template_id'];

            return array(
                'id'     => $graph_local['graph_template_id'],
                'name'   => $graph_local['template_name'],
                'url'    => $url,
                'source' => GRAPH_SOURCE_TEMPLATE,
            );
        } else {
            return array(
                'id'     => 0,
                'name'   => __('Not Found'),
                'url'    => '',
                'source' => GRAPH_SOURCE_TEMPLATE,
            );
        }
    }
}

function add_tree_names_to_actions_array()
{
    global $graph_actions;

    $trees = db_fetch_assoc('SELECT id, name, locked, modified_by
		FROM graph_tree
		ORDER BY name');

    $actor_id = (int) ($_SESSION['sess_user_id'] ?? 0);

    if (cacti_sizeof($trees)) {
        foreach ($trees as $tree) {
            if (is_tree_allowed($tree['id']) && (empty($tree['locked']) || (int) ($tree['modified_by'] ?? 0) === $actor_id)) {
                $graph_actions['tr_' . $tree['id']] = __esc('Place on a Tree (%s)', $tree['name']);
            }
        }
    }
}

function parse_validate_graph_template_id($variable)
{
    $output_type_id = 0;
    if (strpos(get_nfilter_request_var($variable), '_') !== false) {
        $template_parts = explode('_', get_nfilter_request_var($variable));
        if (is_numeric($template_parts[0]) && is_numeric($template_parts[1])) {
            set_request_var('graph_template_id', $template_parts[0]);
            $output_type_id = $template_parts[1];
        } else {
            cacti_log('ERROR: Unable to parse graph_template_id with value ' . get_nfilter_request_var($variable), false, 'WEBUI');
            exit;
        }
    } else {
        get_filter_request_var($variable);
    }

    return $output_type_id;
}

function get_current_graph_template($local_graph_id)
{
    $graph_local = db_fetch_row_prepared(
        'SELECT *
		FROM graph_local
		WHERE id = ?',
        array($local_graph_id)
    );

    $task_items = db_fetch_cell_prepared(
        'SELECT GROUP_CONCAT(DISTINCT task_item_id) AS items
		FROM graph_templates_item
		WHERE local_graph_id = ?',
        array($local_graph_id)
    );

    if ($task_items != '') {
        $ids = array_values(array_filter(array_map('intval', explode(',', (string) $task_items)), static fn(int $id): bool => $id > 0));
        $local_data_id = $ids === array() ? 0 : db_fetch_cell('SELECT DISTINCT local_data_id
			FROM data_template_rrd
			WHERE id IN(' . implode(',', $ids) . ')');
    } else {
        $local_data_id = 0;
    }

    if ($local_data_id > 0) {
        $data = db_fetch_row_prepared(
            'SELECT id, data_input_id, data_template_id, name, local_data_id
			FROM data_template_data
			WHERE local_data_id = ?',
            array($local_data_id)
        );

        $output_type_field_id = db_fetch_cell_prepared(
            'SELECT id
			FROM data_input_fields
			WHERE data_input_id = ?
			AND input_output="in"
			AND type_code="output_type"
			ORDER BY sequence',
            array($data['data_input_id'])
        );

        $snmp_query_graph_id = db_fetch_cell_prepared(
            'SELECT value
			FROM data_input_data
			WHERE data_template_data_id = ?
			AND data_input_field_id = ?',
            array($data['id'], $output_type_field_id)
        );

        if (!empty($snmp_query_graph_id)) {
            return $graph_local['graph_template_id'] . '_' . $snmp_query_graph_id;
        }

        return $graph_local['graph_template_id'];
    }

    return $graph_local['graph_template_id'];
}

function get_common_graph_templates(&$graph)
{
    $dqid = 0;

    if (cacti_sizeof($graph)) {
        $dqid = db_fetch_cell_prepared(
            'SELECT snmp_query_id
			FROM graph_local
			WHERE id = ?',
            array($graph['local_graph_id'])
        );
    }

    $gtsql = 'SELECT gt.id, gt.name FROM graph_templates AS gt ORDER BY name';

    if ($dqid > 0) {
        $sqgi = db_fetch_cell_prepared(
            'SELECT GROUP_CONCAT(id) AS id
			FROM snmp_query_graph
			WHERE snmp_query_id = ?
			AND graph_template_id = ?',
            array($dqid, $graph['graph_template_id'])
        );

        if ($sqgi != '') {
            $sqgiIds = implode(',', array_map('intval', explode(',', (string) $sqgi)));
            $query_fields = array_rekey(db_fetch_assoc_prepared('SELECT snmp_query_graph_id,
				GROUP_CONCAT(snmp_field_name ORDER BY snmp_field_name) AS columns
				FROM snmp_query_graph_rrd
				WHERE snmp_query_graph_id IN (' . $sqgiIds . ')
				GROUP BY snmp_query_graph_id'), 'snmp_query_graph_id', 'columns');

            if (cacti_sizeof($query_fields)) {
                $ids = array_to_sql_or(array_values($query_fields), 'columns');

                $common_graph_ids = array_rekey(db_fetch_assoc_prepared('SELECT
					snmp_query_graph_id, GROUP_CONCAT(snmp_field_name ORDER BY snmp_field_name) AS columns
					FROM snmp_query_graph_rrd
					GROUP BY snmp_query_graph_id
					HAVING ' . $ids), 'snmp_query_graph_id', 'columns');

                if (cacti_sizeof($common_graph_ids)) {
                    $ids = implode(',', array_map('intval', array_keys($common_graph_ids)));
                    $dqidInt = (int) $dqid;

                    $gtids = db_fetch_cell_prepared(
                        'SELECT GROUP_CONCAT(DISTINCT graph_template_id) AS gtids
						FROM snmp_query_graph
						WHERE snmp_query_id = ?
						AND id IN (' . $ids . ')',
                        array($dqidInt)
                    );

                    if ($gtids != '') {
                        $gtidsList = implode(',', array_map('intval', explode(',', (string) $gtids)));
                        $gtsql = "SELECT CONCAT_WS('', graph_template_id, '_', id, '') AS id, name
							FROM snmp_query_graph
							WHERE (snmp_query_id = $dqidInt AND id IN ($ids))
							OR graph_template_id IN ($gtidsList) ORDER BY name";
                    } else {
                        $gtsql = "SELECT CONCAT_WS('', graph_template_id, '_', id, '') AS id, name
							FROM snmp_query_graph
							WHERE (snmp_query_id = $dqidInt AND id IN ($ids))
							ORDER BY name";
                    }
                }
            }
        }
    }

    return $gtsql;
}

function is_multi_device_graph($local_graph_id)
{
    $devices = db_fetch_cell_prepared(
        'SELECT COUNT(DISTINCT host_id)
		FROM data_template_rrd AS dtr
		INNER JOIN graph_templates_item AS gti
		ON gti.task_item_id = dtr.id
		INNER JOIN data_local AS dl
		ON dl.id = dtr.local_data_id
		WHERE gti.local_graph_id = ?',
        array($local_graph_id)
    );

    return $devices > 1 ? true : false;
}

/**
 * Check that the user may see a graph and, when it has one, its device.
 *
 * @param int $local_graph_id Graph identifier.
 *
 * @return bool
 */
function graph_edit_graph_is_allowed($local_graph_id)
{
    if (!is_graph_allowed($local_graph_id)) {
        return false;
    }

    $host_id = db_fetch_cell_prepared('SELECT host_id FROM graph_local WHERE id = ?', array($local_graph_id));

    return !($host_id > 0 && !is_device_allowed($host_id));
}

/**
 * Deny access to a graph that is outside the current user's device scope.
 *
 * @return never
 */
function graph_edit_access_denied()
{
    cacti_log('User attempted to access an unauthorized graph', false, 'AUTH');
    raise_message('graph_access_denied', __('Graph access denied'), MESSAGE_LEVEL_ERROR);
    header('Location: graphs.php?header=false');
    exit;
}

function validate_graph_request_vars()
{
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
        'source' => array(
            'filter' => FILTER_VALIDATE_INT,
            'pageset' => true,
            'default' => '-1'
        ),
        'rfilter' => array(
            'filter' => FILTER_VALIDATE_IS_REGEX,
            'pageset' => true,
            'default' => '',
        ),
        'orphans' => array(
            'filter' => FILTER_CALLBACK,
            'default' => '',
            'options' => array('options' => 'sanitize_search_string')
        ),
        'sort_column' => array(
            'filter' => FILTER_CALLBACK,
            'default' => 'title_cache',
            'options' => array('options' => 'sanitize_search_string')
        ),
        'sort_direction' => array(
            'filter' => FILTER_CALLBACK,
            'default' => 'ASC',
            'options' => array('options' => 'sanitize_search_string')
        ),
        'host_id' => array(
            'filter' => FILTER_VALIDATE_INT,
            'pageset' => true,
            'default' => '-1'
        ),
        'site_id' => array(
            'filter' => FILTER_VALIDATE_INT,
            'pageset' => true,
            'default' => '-1'
        ),
        'template_id' => array(
            'filter' => FILTER_VALIDATE_REGEXP,
            'options' => array('options' => array('regexp' => '/^(cg_[0-9]+|dq_[0-9]+|-?[0-9]+)$/')),
            'pageset' => true,
            'default' => '-1'
        ),
        'custom' => array(
            'filter' => FILTER_VALIDATE_REGEXP,
            'options' => array('options' => array('regexp' => '(true|false)')),
            'pageset' => true,
            'default' => ''
        ),
        'local_graph_ids' => array(
            'filter' => FILTER_VALIDATE_IS_NUMERIC_LIST,
            'pageset' => true,
            'default' => ''
        )
    );

    validate_store_request_vars($filters, 'sess_graph');
}

function graphs_list_rfilter_where()
{
    if (get_request_var('rfilter') != '') {
        return "(gtg.title_cache " . db_qstr_rlike(get_request_var('rfilter')) .
            " OR gt.name " . db_qstr_rlike(get_request_var('rfilter')) .
            " OR gl.id = " . (int) get_request_var('rfilter') . ")";
    }

    return '';
}

function api_graph_place_on_tree(array $selected_items): void
{
    get_filter_request_var('tree_id');
    get_filter_request_var('tree_item_id');
    $tree_id = (int) get_nfilter_request_var('tree_id');
    $branch_id = (int) get_nfilter_request_var('tree_item_id');
    if (!api_tree_node_access($tree_id, 'place_graph')) {
        $selected_items = array();
        raise_message('tree_access_denied', __('The selected Tree is not available.'), MESSAGE_LEVEL_ERROR);
        return;
    }
    $tree_row = db_fetch_row_prepared('SELECT id, locked, modified_by FROM graph_tree WHERE id = ?', array($tree_id));
    if (!cacti_sizeof($tree_row) || (!empty($tree_row['locked']) && (int) ($tree_row['modified_by'] ?? 0) !== (int) ($_SESSION['sess_user_id'] ?? 0))) {
        raise_message('tree_access_denied', __('The selected Tree is not available.'), MESSAGE_LEVEL_ERROR);
        return;
    }
    if ($branch_id < 0 || ($branch_id > 0 && !api_tree_is_header_branch($tree_id, $branch_id))) {
        raise_message('tree_branch_invalid', __('The selected Tree is not available.'), MESSAGE_LEVEL_ERROR);
        return;
    }
    for ($i = 0; ($i < cacti_count($selected_items)); $i++) {
        api_tree_item_save(0, $tree_id, TREE_ITEM_TYPE_GRAPH, $branch_id, '', $selected_items[$i], 0, 0, 0, 0, false);
    }
}

function api_graph_create_aggregate_action(array $selected_items): bool
{
    $allowed = get_allowed_management_selection('graph', $selected_items);
    if (count($allowed) !== count($selected_items)) {
        graph_edit_access_denied();
    }
    $verified = get_allowed_management_selection('graph', $allowed);
    if (count($verified) !== count($allowed)) {
        graph_edit_access_denied();
    }
    $local_graph_id = 0;
    if (!api_aggregate_create_from_request($verified, $local_graph_id)) {
        raise_message('aggregate_regeneration_failed', __('Aggregate graph creation could not be confirmed. Review the graph settings before retrying.'), MESSAGE_LEVEL_ERROR);
        return false;
    }

    return true;
}

function api_graph_form_save(): never
{
    get_filter_request_var('local_graph_id');
    get_filter_request_var('host_id_prev');
    get_filter_request_var('graph_template_graph_id');
    get_filter_request_var('local_graph_template_graph_id');

    if (!is_numeric(get_nfilter_request_var('host_id'))) {
        set_request_var('host_id', get_request_var('host_id_prev'));
    } else {
        get_filter_request_var('host_id');
    }

    $local_graph_id = get_request_var('local_graph_id');
    $host_id        = auth_resource_id(get_request_var('host_id'));
    if (!empty($local_graph_id) && !graph_edit_graph_is_allowed($local_graph_id)) {
        graph_edit_access_denied();
    }

    if (isset_request_var('save_component_graph') && !isempty_request_var('graph_template_graph_id')) {
        $owner = db_fetch_cell_prepared('SELECT local_graph_id FROM graph_templates_graph WHERE id = ?', array(get_request_var('graph_template_graph_id')));
        if (empty($local_graph_id) || $owner === false || $owner === null || (int) $owner !== (int) $local_graph_id) {
            graph_edit_access_denied();
        }
    }

    if ($host_id === null || ($host_id > 0 && !is_device_allowed($host_id))) {
        graph_edit_access_denied();
    }

    $device_change_required = false;
    if (isset_request_var('save_component_graph') && !empty($local_graph_id)) {
        $stored_host_id = auth_resource_id(db_fetch_cell_prepared('SELECT host_id FROM graph_local WHERE id = ?', array($local_graph_id)));
        if ($stored_host_id === null) {
            graph_edit_access_denied();
        }
        $device_change_required = $stored_host_id !== $host_id;
        if ($device_change_required && api_graph_device_change_scope($local_graph_id, $host_id) === false) {
            graph_edit_access_denied();
        }
    }

    $gt_id_unparsed = get_nfilter_request_var('graph_template_id');
    parse_validate_graph_template_id('graph_template_id');

    $input_list = array();
    if (isset_request_var('save_component_graph') || isset_request_var('save_component_graph_new')) {
        $input_template_id = get_request_var('graph_template_id');
    } elseif (isset_request_var('save_component_input')) {
        $input_template_id = db_fetch_cell_prepared('SELECT graph_template_id
			FROM graph_local WHERE id = ?', array(get_request_var('local_graph_id')));
    } else {
        $input_template_id = 0;
    }
    if ($input_template_id > 0) {
        $input_list = db_fetch_assoc_prepared('SELECT id, column_name
			FROM graph_template_input WHERE graph_template_id = ?', array($input_template_id));
        foreach ($input_list as $input) {
            if (graph_template_input_column($input['column_name'] ?? null) === null) {
                http_response_code(400);
                exit;
            }
        }
    }

    if (isset_request_var('save_component_graph_new') && !isempty_request_var('graph_template_id')) {
        $snmp_query_array  = array();
        $suggested_values  = array();
        $graph_template_id = get_request_var('graph_template_id');
        $host_id           = get_request_var('host_id');

        $return_array = create_complete_graph_from_template($graph_template_id, $host_id, $snmp_query_array, $suggested_values);

        if ($return_array !== false) {
            debug_log_insert('new_graphs', __esc('Created graph: %s', get_graph_title($return_array['local_graph_id'])));

            if (cacti_sizeof($return_array['local_data_id'])) {
                foreach ($return_array['local_data_id'] as $item) {
                    push_out_host($host_id, $item);
                }
            } else {
                debug_log_insert('new_graphs', __esc('ERROR: No Data Source associated. Check Template'));
            }
        }

        if (isset($return_array['local_graph_id'])) {
            $local_graph_id = $return_array['local_graph_id'];
            header('Location: graphs.php?action=graph_edit&header=false&id=' . $local_graph_id);
        } else {
            header('Location: graphs.php?header=false');
        }

        exit;
    }

    if (isset_request_var('save_component_graph')) {
        if (get_filter_request_var('host_id') == '-1') {
            set_request_var('host_id', '0');
        }

        $save1['id']                = get_nfilter_request_var('local_graph_id');
        $save1['host_id']           = get_request_var('host_id');
        $save1['graph_template_id'] = get_nfilter_request_var('graph_template_id');

        $save2['id']                            = get_nfilter_request_var('graph_template_graph_id');
        $save2['local_graph_template_graph_id'] = get_nfilter_request_var('local_graph_template_graph_id');
        $save2['graph_template_id']             = get_nfilter_request_var('graph_template_id');
        $save2['image_format_id']               = form_input_validate(get_nfilter_request_var('image_format_id'), 'image_format_id', '^[0-9]+$', true, 3);
        $save2['title']                         = form_input_validate(get_nfilter_request_var('title'), 'title', '', false, 3);
        $save2['height']                        = form_input_validate(get_nfilter_request_var('height'), 'height', '^[0-9]+$', false, 3);
        $save2['width']                         = form_input_validate(get_nfilter_request_var('width'), 'width', '^[0-9]+$', false, 3);
        $save2['upper_limit']                   = form_input_validate(get_nfilter_request_var('upper_limit'), 'upper_limit', "^(-?([0-9]+(\.[0-9]*)?|[0-9]*\.[0-9]+)([eE][+\-]?[0-9]+)?)|U$", ((strlen(get_nfilter_request_var('upper_limit')) === 0) ? true : false), 3);
        $save2['lower_limit']                   = form_input_validate(get_nfilter_request_var('lower_limit'), 'lower_limit', "^(-?([0-9]+(\.[0-9]*)?|[0-9]*\.[0-9]+)([eE][+\-]?[0-9]+)?)|U$", ((strlen(get_nfilter_request_var('lower_limit')) === 0) ? true : false), 3);
        $save2['vertical_label']                = form_input_validate(get_nfilter_request_var('vertical_label'), 'vertical_label', '', true, 3);
        $save2['slope_mode']                    = form_input_validate((isset_request_var('slope_mode') ? get_nfilter_request_var('slope_mode') : ''), 'slope_mode', '', true, 3);
        $save2['auto_scale']                    = form_input_validate((isset_request_var('auto_scale') ? get_nfilter_request_var('auto_scale') : ''), 'auto_scale', '', true, 3);
        $save2['auto_scale_opts']               = form_input_validate(get_nfilter_request_var('auto_scale_opts'), 'auto_scale_opts', '', true, 3);
        $save2['auto_scale_log']                = form_input_validate((isset_request_var('auto_scale_log') ? get_nfilter_request_var('auto_scale_log') : ''), 'auto_scale_log', '', true, 3);
        $save2['scale_log_units']               = form_input_validate((isset_request_var('scale_log_units') ? get_nfilter_request_var('scale_log_units') : ''), 'scale_log_units', '', true, 3);
        $save2['auto_scale_rigid']              = form_input_validate((isset_request_var('auto_scale_rigid') ? get_nfilter_request_var('auto_scale_rigid') : ''), 'auto_scale_rigid', '', true, 3);
        $save2['auto_padding']                  = form_input_validate((isset_request_var('auto_padding') ? get_nfilter_request_var('auto_padding') : ''), 'auto_padding', '', true, 3);
        $save2['base_value']                    = form_input_validate(get_nfilter_request_var('base_value'), 'base_value', '^[0-9]+$', false, 3);
        $save2['unit_value']                    = form_input_validate(get_nfilter_request_var('unit_value'), 'unit_value', '', true, 3);
        $save2['unit_exponent_value']           = form_input_validate(get_nfilter_request_var('unit_exponent_value'), 'unit_exponent_value', '^-?[0-9]+$', true, 3);
        $save2['alt_y_grid']                    = form_input_validate((isset_request_var('alt_y_grid') ? get_nfilter_request_var('alt_y_grid') : ''), 'alt_y_grid', '', true, 3);
        $save2['right_axis']                    = form_input_validate((isset_request_var('right_axis') ? get_nfilter_request_var('right_axis') : ''), 'right_axis', '^-?([0-9]+(\.[0-9]*)?|\.[0-9]+):-?([0-9]+(\.[0-9]*)?|\.[0-9]+)$', true, 3);
        $save2['right_axis_label']              = form_input_validate((isset_request_var('right_axis_label') ? get_nfilter_request_var('right_axis_label') : ''), 'right_axis_label', '', true, 3);
        $save2['right_axis_format']             = form_input_validate((isset_request_var('right_axis_format') ? get_nfilter_request_var('right_axis_format') : ''), 'right_axis_format', '^[0-9]+$', true, 3);
        $save2['no_gridfit']                    = form_input_validate((isset_request_var('no_gridfit') ? get_nfilter_request_var('no_gridfit') : ''), 'no_gridfit', '', true, 3);
        $save2['unit_length']                   = form_input_validate((isset_request_var('unit_length') ? get_nfilter_request_var('unit_length') : ''), 'unit_length', '^[0-9]+$', true, 3);
        $save2['tab_width']                     = form_input_validate((isset_request_var('tab_width') ? get_nfilter_request_var('tab_width') : ''), 'tab_width', '^[0-9]*$', true, 3);
        $save2['dynamic_labels']                = form_input_validate((isset_request_var('dynamic_labels') ? get_nfilter_request_var('dynamic_labels') : ''), 'dynamic_labels', '', true, 3);
        $save2['force_rules_legend']            = form_input_validate((isset_request_var('force_rules_legend') ? get_nfilter_request_var('force_rules_legend') : ''), 'force_rules_legend', '', true, 3);
        $save2['legend_position']               = form_input_validate((isset_request_var('legend_position') ? get_nfilter_request_var('legend_position') : ''), 'legend_position', '', true, 3);
        $save2['legend_direction']              = form_input_validate((isset_request_var('legend_direction') ? get_nfilter_request_var('legend_direction') : ''), 'legend_direction', '', true, 3);
        $save2['right_axis_formatter']          = form_input_validate((isset_request_var('right_axis_formatter') ? get_nfilter_request_var('right_axis_formatter') : ''), 'right_axis_formatter', '', true, 3);
        $save2['left_axis_formatter']           = form_input_validate((isset_request_var('left_axis_formatter') ? get_nfilter_request_var('left_axis_formatter') : ''), 'left_axis_formatter', '', true, 3);

        if (!is_error_message()) {
            $local_graph_id = sql_save($save1, 'graph_local');
            set_config_option('time_last_change_graph', time());
        }

        if (!is_error_message()) {
            $save2['local_graph_id'] = $local_graph_id;
            $graph_templates_graph_id = sql_save($save2, 'graph_templates_graph');

            if ($graph_templates_graph_id) {
                raise_message(1);
            } else {
                raise_message(2);
            }

            update_graph_title_cache($local_graph_id);

            if ($device_change_required) {
                if (!api_graph_change_device($local_graph_id, get_request_var('host_id'))) {
                    raise_message(34);
                }
            }
        }

        if (!is_error_message()) {
            $lg_template_id = db_fetch_cell_prepared(
                'SELECT graph_template_id
				FROM graph_local
				WHERE id = ?',
                array($local_graph_id)
            );

            if ($lg_template_id > 0) {
                change_graph_template($local_graph_id, $gt_id_unparsed, true);

                $lg_dq_id = db_fetch_cell_prepared(
                    'SELECT snmp_query_id
					FROM graph_local
					WHERE id = ?',
                    array($local_graph_id)
                );

                if ($lg_dq_id > 0) {
                    update_graph_data_query_cache($local_graph_id);
                }
            }
        }
    }

    if (isset_request_var('save_component_input')) {
        get_filter_request_var('local_graph_id');

        foreach ($input_list as $input) {
            $input_var = graph_template_input_column($input['column_name']) . '_' . $input['id'];

            if (isset_request_var($input_var) && !graph_template_input_value_is_allowed($input['column_name'], get_nfilter_request_var($input_var))) {
                cacti_log('ERROR: Graph save refused an invalid graph input value', false, 'SECURITY');
                raise_message('graph_input_invalid', __('A Graph Item Input contains an invalid value.'), MESSAGE_LEVEL_ERROR);
                $input_list = array();

                break;
            }
        }

        if ($input_template_id > 0) {
            if (cacti_sizeof($input_list)) {
                foreach ($input_list as $input) {
                    $column = graph_template_input_column($input['column_name']);
                    $item_list = db_fetch_assoc_prepared(
                        'SELECT gti.id
						FROM graph_template_input_defs AS gtid
						INNER JOIN graph_templates_item AS gti
						ON gtid.graph_template_item_id=gti.local_graph_template_item_id
						WHERE gti.local_graph_id = ?
						AND gtid.graph_template_input_id = ?',
                        array(get_nfilter_request_var('local_graph_id'), $input['id'])
                    );

                    if (cacti_sizeof($item_list)) {
                        foreach ($item_list as $item) {
                            if (isset_request_var($column . '_' . $input['id'])) {
                                db_execute_prepared(
                                    'UPDATE graph_templates_item
									SET `' . $column . '` = ?
									WHERE id = ?',
                                    array(graph_template_input_storage_value($column, get_nfilter_request_var($column . '_' . $input['id'])), $item['id'])
                                );
                            }
                        }
                    }
                }
            }
        }
    }

    if ((isset_request_var('save_component_graph_new')) && (isempty_request_var('graph_template_id'))) {
        header('Location: graphs.php?action=graph_edit&header=false&host_id=' . get_nfilter_request_var('host_id') . '&new=1');
    } elseif ((is_error_message()) || (isempty_request_var('local_graph_id')) || (get_nfilter_request_var('graph_template_id') != get_nfilter_request_var('graph_template_id_prev')) || (get_nfilter_request_var('host_id') != get_nfilter_request_var('host_id_prev'))) {
        header('Location: graphs.php?action=graph_edit&header=false&id=' . (empty($local_graph_id) ? get_nfilter_request_var('local_graph_id') : $local_graph_id) . (isset_request_var('host_id') ? '&host_id=' . get_nfilter_request_var('host_id') : ''));
    } elseif (!empty($local_graph_id)) {
        header('Location: graphs.php?action=graph_edit&header=false&id=' . $local_graph_id);
    } else {
        header('Location: graphs.php?header=false');
    }

    exit;
}
