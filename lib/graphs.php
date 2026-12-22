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

function graphs_list_rfilter_where()
{
    if (get_request_var('rfilter') != '') {
        return "(gtg.title_cache " . db_qstr_rlike(get_request_var('rfilter')) .
            " OR gt.name " . db_qstr_rlike(get_request_var('rfilter')) .
            " OR gl.id = " . (int) get_request_var('rfilter') . ")";
    }

    return '';
}
