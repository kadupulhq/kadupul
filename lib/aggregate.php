<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

function aggregate_build_children_url($local_graph_id, $graph_start = -1, $graph_end = -1, $rra_id = -1)
{
    global $config;

    aggregate_prune_graphs($local_graph_id);

    $aggregate_data = db_fetch_row_prepared(
        'SELECT *
		FROM aggregate_graphs
		WHERE local_graph_id = ?',
        array($local_graph_id)
    );

    if (cacti_sizeof($aggregate_data)) {
        $local_graph_ids = array_rekey(
            db_fetch_assoc_prepared(
                'SELECT local_graph_id
				FROM aggregate_graphs_items
				WHERE aggregate_graph_id = ?',
                array($aggregate_data['id'])
            ),
            'local_graph_id',
            'local_graph_id'
        );

        if (cacti_sizeof($local_graph_ids)) {
            $graph_select = 'graph_add=';

            foreach ($local_graph_ids as $graph) {
                $graph_select .= $graph . '%2C';
            }

            return "<a class='hyperLink aggregates' href='" . html_escape($config['url_path'] . 'graph_view.php?reset=1&page=1&graph_template_id=-1&host_id=-1&filter=&style=selective&action=preview' . ($graph_start >= 0 ? '&graph_start=' . $graph_start : '') . ($graph_end >= 0 ? '&graph_end=' . $graph_end : '') . ($rra_id >= 0 ? '&rra_id=' . $rra_id : '') . '&' . $graph_select) . "'><img src='" . $config['url_path'] . "images/view_aggregate_children.png' alt='' title='" . __esc('Display Graphs from this Aggregate') . "'></a><br/>" . PHP_EOL;
        }
    }
}

function api_aggregate_convert_template($graphs)
{
    if (!is_array($graphs) || !$graphs) {
        return false;
    }
    $saved = aggregate_graph_mutation(function () use ($graphs) {
        $aggregate_template_id = get_nfilter_request_var('aggregate_template_id');
        $aggregate_template    = aggregate_graph_fetch_row(
            'SELECT *
			FROM aggregate_graph_templates
			WHERE id = ?',
            array($aggregate_template_id)
        );

        if (!$aggregate_template) {
            return false;
        }
        foreach ($graphs as $graph) {
            $save                          = array();
            $save['id']                    = '';
            $save['local_graph_id']        = $graph;
            $save['aggregate_template_id'] = $aggregate_template_id;
            $save['template_propogation']  = 'on';
            $save['title_format']          = aggregate_graph_fetch_value('SELECT title_cache FROM graph_templates_graph WHERE local_graph_id = ?', array($graph));
            $save['graph_template_id']     = $aggregate_template['graph_template_id'];
            $save['gprint_prefix']         = $aggregate_template['gprint_prefix'];
            $save['graph_type']            = $aggregate_template['graph_type'];
            $save['total']                 = $aggregate_template['total'];
            $save['total_type']            = $aggregate_template['total_type'];
            $save['total_prefix']          = $aggregate_template['total_prefix'];
            $save['order_type']            = $aggregate_template['order_type'];
            $save['user_id']               = $_SESSION['sess_user_id'] ?? 0;

            $id = aggregate_graph_save_row($save, 'aggregate_graphs');

            $task_items = array_rekey(
                aggregate_graph_fetch_rows(
                    'SELECT DISTINCT task_item_id
					FROM graph_templates_item
					WHERE local_graph_id = ?
					ORDER BY sequence',
                    array($graph)
                ),
                'task_item_id',
                'task_item_id'
            );

            if (!$task_items) {
                return false;
            }
            $task_items = implode(',', $task_items);
            $member_graphs = array_rekey(aggregate_graph_fetch_rows("SELECT DISTINCT local_graph_id
				FROM graph_templates_item
				WHERE task_item_id IN ($task_items)
				AND graph_template_id>0 AND local_graph_id <> ?", array($graph)), 'local_graph_id', 'local_graph_id');

            $sequence = 1;

            foreach ($member_graphs as $mg) {
                aggregate_graph_execute(
                    'REPLACE INTO aggregate_graphs_items
					(aggregate_graph_id, local_graph_id, sequence)
					VALUES (?, ?, ?)',
                    array($id, $mg, $sequence)
                );
                $sequence++;
            }

            if (push_out_aggregates($aggregate_template_id, $graph) !== true) {
                return false;
            }

            /**
             * Save the last time a aggregate was altered/updated
             * for Caching.
             */
            aggregate_graph_execute('INSERT INTO settings (name,value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value=VALUES(value)', array('time_last_change_aggregate_graph', (string) time()));
        }

        return true;
    });
    if ($saved) {
        global $config;
        unset($config['config_options_array']['time_last_change_aggregate_graph'], $_SESSION['sess_config_array']['time_last_change_aggregate_graph']);
    }
    return $saved;
}

function api_aggregate_associate($local_graph_id, $graphs)
{
    if (!is_array($graphs) || !$graphs) {
        return false;
    }
    $saved = aggregate_graph_mutation(function () use ($local_graph_id, $graphs) {
        $aggregate_template = aggregate_graph_fetch_value(
            'SELECT aggregate_template_id
			FROM aggregate_graphs
			WHERE local_graph_id = ?',
            array($local_graph_id)
        );

        $aggregate_id = aggregate_graph_fetch_value(
            'SELECT id
			FROM aggregate_graphs
			WHERE local_graph_id = ?',
            array($local_graph_id)
        );

        if (empty($aggregate_id)) {
            return false;
        }
        if (!empty($aggregate_id)) {
            $max_sequence = aggregate_graph_fetch_value(
                'SELECT MAX(sequence)
				FROM aggregate_graphs_items
				WHERE aggregate_graph_id = ?',
                array($aggregate_id)
            );

            /* append after the last member, since MAX(sequence) itself ties with it */
            $max_sequence = ($max_sequence == '' ? 1 : $max_sequence + 1);

            foreach ($graphs as $graph) {
                aggregate_graph_execute(
                    'REPLACE INTO aggregate_graphs_items
					(aggregate_graph_id, local_graph_id, sequence)
					VALUES (?, ?, ?)',
                    array($aggregate_id, $graph, $max_sequence)
                );

                $max_sequence++;
            }

            if (push_out_aggregates($aggregate_template, $local_graph_id) !== true) {
                return false;
            }

            /**
             * Save the last time a aggregate was altered/updated
             * for Caching.
             */
            aggregate_graph_execute('INSERT INTO settings (name,value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value=VALUES(value)', array('time_last_change_aggregate_graph', (string) time()));
        }

        return true;
    });
    if ($saved) {
        global $config;
        unset($config['config_options_array']['time_last_change_aggregate_graph'], $_SESSION['sess_config_array']['time_last_change_aggregate_graph']);
    }
    return $saved;
}

function api_aggregate_disassociate($local_graph_id, $graphs)
{
    if (!is_array($graphs) || !$graphs) {
        return false;
    }
    $saved = aggregate_graph_mutation(function () use ($local_graph_id, $graphs) {
        $aggregate_template = aggregate_graph_fetch_value(
            'SELECT aggregate_template_id
			FROM aggregate_graphs
			WHERE local_graph_id = ?',
            array($local_graph_id)
        );

        $aggregate_id = aggregate_graph_fetch_value(
            'SELECT id
			FROM aggregate_graphs
			WHERE local_graph_id = ?',
            array($local_graph_id)
        );

        if (empty($aggregate_id)) {
            return false;
        }
        if (!empty($aggregate_id)) {
            foreach ($graphs as $graph) {
                aggregate_graph_execute(
                    'DELETE FROM aggregate_graphs_items
					WHERE aggregate_graph_id = ?
					AND local_graph_id = ?',
                    array($aggregate_id, $graph)
                );
            }

            if (push_out_aggregates($aggregate_template, $local_graph_id) !== true) {
                return false;
            }

            /**
             * Save the last time a aggregate was altered/updated
             * for Caching.
             */
            aggregate_graph_execute('INSERT INTO settings (name,value) VALUES (?, ?) ON DUPLICATE KEY UPDATE value=VALUES(value)', array('time_last_change_aggregate_graph', (string) time()));
        }

        return true;
    });
    if ($saved) {
        global $config;
        unset($config['config_options_array']['time_last_change_aggregate_graph'], $_SESSION['sess_config_array']['time_last_change_aggregate_graph']);
    }
    return $saved;
}

function api_aggregate_create($aggregate_name, $graphs, $agg_template_id = 0)
{
    if (!is_array($graphs) || !$graphs) {
        return false;
    }
    return aggregate_graph_mutation(function () use ($aggregate_name, $graphs, $agg_template_id) {
        /* get the first aggregate graph */
        if ($agg_template_id == 0) {
            $agg_template = aggregate_graph_fetch_row(
                'SELECT *
				FROM aggregate_graphs
				WHERE local_graph_id = ?',
                array($graphs[0])
            );

            /* get graph items */
            $graph_items = aggregate_graph_fetch_rows('SELECT DISTINCT local_graph_id
				FROM aggregate_graphs_items
				WHERE aggregate_graph_id IN(
					SELECT id
					FROM aggregate_graphs
					WHERE ' . array_to_sql_or($graphs, 'local_graph_id') . ')');
        } else {
            $agg_template = aggregate_graph_fetch_row(
                'SELECT *
				FROM aggregate_graph_templates
				WHERE id = ?',
                array($agg_template_id)
            );
            if (!$agg_template) {
                return false;
            }

            /* unset when dealing with a template */
            unset($agg_template['name']);

            $agg_template['aggregate_template_id'] = $agg_template_id;
            $agg_template['template_propogation']  = 'on';

            /* get graph items */
            foreach ($graphs as $graph) {
                $graph_items[]['local_graph_id'] = $graph;
            }
        }

        if (!$agg_template) {
            return false;
        }
        if (cacti_sizeof($agg_template)) {
            /* create new graph in cacti tables */
            $graph_template_graph = aggregate_graph_fetch_row(
                'SELECT *
				FROM graph_templates_graph
				WHERE local_graph_id = ?',
                array($graphs[0])
            );

            if (!$graph_template_graph || !$graph_items) {
                return false;
            }
            $graph_template_id = $graph_template_graph['graph_template_id'];

            $local_graph_id = aggregate_graph_save(0, $graph_template_id, $aggregate_name, $agg_template_id);

            /* create new graph in aggregate table */
            $save = array();
            $save = $agg_template;
            $save['id'] = 0;
            $save['local_graph_id'] = $local_graph_id;
            $save['title_format']   = $aggregate_name;

            $agg_id = aggregate_graph_save_row($save, 'aggregate_graphs');

            if (cacti_sizeof($graph_items)) {
                $aggs = 1;
                $sql  = '';
                foreach ($graph_items as $i) {
                    $sql .= ($aggs > 1 ? ',' : '') . "($agg_id, " . $i['local_graph_id'] . ", $aggs)";
                    $aggs++;
                }

                aggregate_graph_execute("INSERT INTO aggregate_graphs_items
					(aggregate_graph_id, local_graph_id, sequence) VALUES $sql");
            }

            if (push_out_aggregates($agg_template['aggregate_template_id'], $local_graph_id) !== true) {
                return false;
            }
        }

        return true;
    });
}


/** Validate only graph-template item identities admitted by the original form. */
function aggregate_graph_validate_request_items($graph_template_id): array
{
    $items = array_rekey(aggregate_graph_fetch_rows('SELECT id,sequence FROM graph_templates_item
		WHERE local_graph_id=0 AND graph_template_id = ? ORDER BY sequence', array($graph_template_id)), 'id', array('sequence'));
    aggregate_validate_graph_items($_POST, $items);
    return $items;
}

/** Create a graph from the validated legacy action 9/10 form on one connection. */
function api_aggregate_create_from_request(array $selected_items, int &$local_graph_id): bool
{
    if (!is_array($selected_items) || !$selected_items) {
        return false;
    }
    $previous_id = $local_graph_id;
    $saved = aggregate_graph_mutation(function () use ($selected_items, &$local_graph_id) {
        /* get common info - not dependent on template/no template*/
        $local_graph_id = 0; // this will be a new graph
        $member_graphs  = $selected_items;
        $graph_title    = form_input_validate(get_nfilter_request_var('title_format'), 'title_format', '', true, 3);

        /* future aggregate_graphs entry */
        $ag_data = array();
        $ag_data['id'] = 0;
        $ag_data['title_format'] = $graph_title;
        $ag_data['user_id']      = $_SESSION['sess_user_id'];

        if (get_request_var('drp_action') == '9') {
            if (!isset_request_var('aggregate_total_type')) {
                set_request_var('aggregate_total_type', 0);
            }
            if (!isset_request_var('aggregate_total')) {
                set_request_var('aggregate_total', 0);
            }
            if (!isset_request_var('aggregate_total_prefix')) {
                set_request_var('aggregate_total_prefix', '');
            }
            if (!isset_request_var('aggregate_order_type')) {
                set_request_var('aggregate_order_type', 0);
            }

            $item_no = form_input_validate(get_nfilter_request_var('item_no'), 'item_no', '^[0-9]+$', true, 3);

            $ag_data['aggregate_template_id'] = 0;
            $ag_data['template_propogation']  = '';
            $ag_data['graph_template_id']     = form_input_validate(get_nfilter_request_var('graph_template_id'), 'graph_template_id', '^[0-9]+$', true, 3);
            $ag_data['gprint_prefix']         = form_input_validate(get_nfilter_request_var('gprint_prefix'), 'gprint_prefix', '', true, 3);
            $ag_data['graph_type']            = form_input_validate(get_nfilter_request_var('aggregate_graph_type'), 'aggregate_graph_type', '^[0-9]+$', true, 3);
            $ag_data['total']                 = form_input_validate(get_nfilter_request_var('aggregate_total'), 'aggregate_total', '^[0-9]+$', true, 3);
            $ag_data['total_type']            = form_input_validate(get_nfilter_request_var('aggregate_total_type'), 'aggregate_total_type', '^[0-9]+$', true, 3);
            $ag_data['total_prefix']          = form_input_validate(get_nfilter_request_var('aggregate_total_prefix'), 'aggregate_total_prefix', '', true, 3);
            $ag_data['order_type']            = form_input_validate(get_nfilter_request_var('aggregate_order_type'), 'aggregate_order_type', '^[0-9]+$', true, 3);
        } else {
            $template_data = aggregate_graph_fetch_row(
                'SELECT *
								FROM aggregate_graph_templates
								WHERE id = ?',
                array(get_nfilter_request_var('aggregate_template_id'))
            );
            if (!$template_data) {
                return false;
            }

            $item_no = aggregate_graph_fetch_value(
                'SELECT COUNT(*)
								FROM aggregate_graph_templates_item
								WHERE aggregate_template_id = ?',
                array(get_nfilter_request_var('aggregate_template_id'))
            );

            $ag_data['aggregate_template_id'] = get_nfilter_request_var('aggregate_template_id');
            $ag_data['template_propogation']  = 'on';
            $ag_data['graph_template_id']     = $template_data['graph_template_id'];
            $ag_data['gprint_prefix']         = $template_data['gprint_prefix'];
            $ag_data['graph_type']            = $template_data['graph_type'];
            $ag_data['total']                 = $template_data['total'];
            $ag_data['total_type']            = $template_data['total_type'];
            $ag_data['total_prefix']          = $template_data['total_prefix'];
            $ag_data['order_type']            = $template_data['order_type'];
        }

        if (is_error_message()) {
            return false;
        }

        if (get_request_var('drp_action') == '9') {
            $graph_templates_items = aggregate_graph_validate_request_items($ag_data['graph_template_id']);
        }

        /* create graph in cacti tables */
        $local_graph_id = aggregate_graph_save(
            $local_graph_id,
            $ag_data['graph_template_id'],
            $graph_title,
            $ag_data['aggregate_template_id']
        );

        $ag_data['local_graph_id'] = $local_graph_id;
        $aggregate_graph_id = aggregate_graph_save_row($ag_data, 'aggregate_graphs');
        $ag_data['aggregate_graph_id'] = $aggregate_graph_id;

        /* save aggregate graph - graph items */
        if (get_request_var('drp_action') == '9') {

            $aggregate_graph_items = array();
            foreach ($graph_templates_items as $item_id => $data) {
                $item_new                            = array();
                $item_new['aggregate_graph_id']      = $aggregate_graph_id;
                $item_new['graph_templates_item_id'] = $item_id;

                $item_new['color_template']          = isset($data['color_template']) ? $data['color_template'] : 0;
                $item_new['item_skip']               = isset($data['item_skip']) ? 'on' : '';
                $item_new['item_total']              = isset($data['item_total']) ? 'on' : '';
                $item_new['sequence']                = isset($data['sequence']) ? $data['sequence'] : 0;

                $aggregate_graph_items[]             = $item_new;
            }

            if (!aggregate_graph_items_save($aggregate_graph_items, 'aggregate_graphs_graph_item')) {
                return false;
            }
        } else {
            $aggregate_graph_items = aggregate_graph_fetch_rows(
                'SELECT *
								FROM aggregate_graph_templates_item
								WHERE aggregate_template_id = ?',
                array($ag_data['aggregate_template_id'])
            );
        }

        $attribs = $ag_data;
        $attribs['graph_title'] = $ag_data['title_format'];
        $attribs['reorder'] = $ag_data['order_type'];
        $attribs['item_no'] = $item_no;
        $attribs['color_templates'] = array();
        $attribs['skipped_items']   = array();
        $attribs['total_items']     = array();
        $attribs['graph_item_types'] = array();
        $attribs['cdefs']           = array();

        foreach ($aggregate_graph_items as $item) {
            if (isset($item['color_template']) && $item['color_template'] > 0) {
                $attribs['color_templates'][ $item['sequence'] ] = $item['color_template'];
            }

            if (isset($item['item_skip']) && $item['item_skip'] == 'on') {
                $attribs['skipped_items'][ $item['sequence'] ] = $item['sequence'];
            }

            if (isset($item['item_total']) && $item['item_total'] == 'on') {
                $attribs['total_items'][ $item['sequence'] ] = $item['sequence'];
            }

            if (isset($item['cdef_id']) && isset($item['t_cdef_id']) && $item['t_cdef_id'] == 'on') {
                $attribs['cdefs'][ $item['sequence'] ] = $item['cdef_id'];
            }

            if (isset($item['graph_type_id']) && isset($item['t_graph_type_id']) && $item['t_graph_type_id'] == 'on') {
                $attribs['graph_item_types'][ $item['sequence'] ] = $item['graph_type_id'];
            }
        }

        /* create actual graph items */
        return aggregate_create_update($local_graph_id, $member_graphs, $attribs) === true;
    });
    if (!$saved) {
        $local_graph_id = $previous_id;
    }
    return $saved;
}


/**
 * aggregate_error_handler	- PHP error handler
 * @param int $errno		- error id
 * @param string $errmsg	- error message
 * @param string $filename	- file name
 * @param int $linenum		- line of error
 * @param array $vars		- additional variables
 */
function aggregate_error_handler($errno, $errmsg, $filename, $linenum, $vars = [])
{
    $errno = $errno & error_reporting();

    # return if error handling disabled by @
    if ($errno == 0) {
        return;
    }

    # define constants not available with PHP 4
    if (!defined('E_RECOVERABLE_ERROR')) {
        define('E_RECOVERABLE_ERROR', 4096);
    }

    if (read_config_option('log_verbosity') >= POLLER_VERBOSITY_DEBUG) {
        /* define all error types */
        $errortype = array(
            E_ERROR             => 'Error',
            E_WARNING           => 'Warning',
            E_PARSE             => 'Parsing Error',
            E_NOTICE            => 'Notice',
            E_CORE_ERROR        => 'Core Error',
            E_CORE_WARNING      => 'Core Warning',
            E_COMPILE_ERROR     => 'Compile Error',
            E_COMPILE_WARNING   => 'Compile Warning',
            E_USER_ERROR        => 'User Error',
            E_USER_WARNING      => 'User Warning',
            E_USER_NOTICE       => 'User Notice',
            // The former E_STRICT. PHP 8 never raises it; the literal avoids
            // the constant, which is deprecated since PHP 8.4.
            2048                => 'Runtime Notice',
            E_RECOVERABLE_ERROR => 'Catchable Fatal Error'
        );

        /* create an error string for the log */
        $err = "ERRNO:'" . $errno . "' TYPE:'" . $errortype[$errno] .
            "' MESSAGE:'" . $errmsg . "' IN FILE:'" . $filename .
            "' LINE NO:'" . $linenum . "'";

        /* let's ignore some lesser issues */
        if (substr_count($errmsg, 'date_default_timezone')) {
            return;
        }
        if (substr_count($errmsg, 'Only variables')) {
            return;
        }

        /* log the error to the Kadupul log */
        cacti_log('PROGERR: ' . $err, false, 'AGGREGATE', POLLER_VERBOSITY_DEBUG);
        print('PROGERR: ' . $err . '<br><pre>');

        # backtrace, if available
        cacti_debug_backtrace('AGGREGATE', true);

        if (isset($GLOBALS['error_fatal'])) {
            if ($GLOBALS['error_fatal'] & $errno) {
                die("Fatal error $errno" . PHP_EOL);
            }
        }
    }

    return;
}

/**
 * get_next_sequence 			- returns the next available sequence id
 *
 * @param int $id 				- the current id
 * @param string $field 		- the field name that contains the target id
 * @param string $table_name 	- the table name that contains the target id
 * @param string $group_query 	- an SQL 'where' clause to limit the query
 + @returns int					- the next available sequence id
 */
function get_next_sequence($id, $field, $table_name, $group_query, $key_field = 'id')
{
    cacti_log(__FUNCTION__ . '  called. Id: ' . $id . ' field: ' . $field . ' table: ' . $table_name, true, 'AGGREGATE', POLLER_VERBOSITY_DEVDBG);

    if (empty($id)) {
        $data = db_fetch_row("SELECT max($field)+1 AS seq FROM $table_name WHERE $group_query");

        if ($data['seq'] == '') {
            return 1;
        } else {
            return $data['seq'];
        }
    } else {
        $data = db_fetch_row("SELECT $field FROM $table_name WHERE $key_field = id");
        return $data[$field];
    }
}

/**
 * find out, if this is a pure STACKed graph
 * @param int $_local_graph_id	- graph to be examined
 * @return bool					- true, if pure STACKed graph
 */
function aggregate_is_pure_stacked_graph($_local_graph_id)
{
    cacti_log(__FUNCTION__ . ' local_graph: ' . $_local_graph_id, true, 'AGGREGATE', POLLER_VERBOSITY_DEVDBG);

    $_pure_stacked_graph = false;

    if (!empty($_local_graph_id)) {
        # fetch all AREA graph items
        $_count = aggregate_graph_fetch_value(
            'SELECT COUNT(id)
			FROM graph_templates_item
			WHERE graph_templates_item.local_graph_id = ?
			AND graph_templates_item.graph_type_id IN (?, ?, ?, ?)',
            array($_local_graph_id, GRAPH_ITEM_TYPE_AREA, GRAPH_ITEM_TYPE_LINE1, GRAPH_ITEM_TYPE_LINE2, GRAPH_ITEM_TYPE_LINE3)
        );

        cacti_log(__FUNCTION__ . ' #AREA/LINEx items: ' . $_count, true, 'AGGREGATE', POLLER_VERBOSITY_DEVDBG);

        /* if there's at least one AREA item, this is NOT a pure LINEx graph
         * if there's NO AREA item, this IS a pure LINEx graph
         * in case we find STACKs, there must be at least one AREA as well, or the graph itself is malformed
         * this would fail on a PURE GPRINT/HRULE/VRULE graph as well, but that is malformed, too
         */
        $_pure_stacked_graph = ($_count == 0);
    }

    return $_pure_stacked_graph;
}

/**
 * find out, if graph has a STACK
 * @param int $_local_graph_id	- graph to be examined
 * @return bool					- true, if pure STACKed graph
 */
function aggregate_is_stacked_graph($_local_graph_id)
{
    cacti_log(__FUNCTION__ . ' local_graph: ' . $_local_graph_id, true, 'AGGREGATE', POLLER_VERBOSITY_DEVDBG);

    $_pure_stacked_graph = false;

    if (!empty($_local_graph_id)) {
        # fetch all AREA graph items
        $_count = aggregate_graph_fetch_value(
            'SELECT COUNT(id)
			FROM graph_templates_item
			WHERE graph_templates_item.local_graph_id = ?
			AND graph_templates_item.graph_type_id = ?',
            array($_local_graph_id, GRAPH_ITEM_TYPE_STACK)
        );

        cacti_log(__FUNCTION__ . ' #AREA/LINEx items: ' . $_count, true, 'AGGREGATE', POLLER_VERBOSITY_DEVDBG);

        /* if there's at least one AREA item, this is NOT a pure LINEx graph
         * if there's NO AREA item, this IS a pure LINEx graph
         * in case we find STACKs, there must be at least one AREA as well, or the graph itself is malformed
         * this would fail on a PURE GPRINT/HRULE/VRULE graph as well, but that is malformed, too
         */
        $_stacked_graph = ($_count > 0);
    }

    return $_stacked_graph;
}

function aggregate_conditional_convert_graph_type($_graph_id, $_old_type, $_new_type)
{
    cacti_log(__FUNCTION__ . '  called: graph: ' . $_graph_id . ' old item type: ' . $_old_type . ' new item type: ' . $_new_type, true, 'AGGREGATE', POLLER_VERBOSITY_DEVDBG);

    if (!empty($_graph_id) && !empty($_old_type)) {
        /* fetch the first item of requested graph_type */
        $_graph_item_id = aggregate_graph_fetch_value(
            'SELECT id
			FROM graph_templates_item AS gti
			WHERE gti.local_graph_id = ?
			AND gti.graph_type_id = ?
			ORDER BY sequence
			LIMIT 1',
            array($_graph_id, $_old_type)
        );

        if ($_graph_item_id === false) {
            return;
        }

        /* and update it to the new graph_type */
        aggregate_graph_execute(
            'UPDATE graph_templates_item
			SET graph_templates_item.graph_type_id = ?
			WHERE graph_templates_item.id = ?',
            array($_new_type, $_graph_item_id)
        );
    }
}

function aggregate_change_graph_type($graph_index, $old_graph_type, $new_graph_type)
{
    cacti_log(__FUNCTION__ . ' called. Index ' . $graph_index . ' old type ' . $old_graph_type . ' Graph Type: ' . $new_graph_type, true, 'AGGREGATE', POLLER_VERBOSITY_DEVDBG);

    /* LEGEND entries and xRULEs stay unchanged
     * xRULEs honestly do not make much sense on an aggregated graph, though */
    switch ($old_graph_type) {
        case GRAPH_ITEM_TYPE_GPRINT:
        case GRAPH_ITEM_TYPE_GPRINT_LAST:
        case GRAPH_ITEM_TYPE_GPRINT_MIN:
        case GRAPH_ITEM_TYPE_GPRINT_MAX:
        case GRAPH_ITEM_TYPE_GPRINT_AVERAGE:
        case GRAPH_ITEM_TYPE_TEXTALIGN:
        case GRAPH_ITEM_TYPE_TIC:
        case GRAPH_ITEM_TYPE_COMMENT:
        case GRAPH_ITEM_TYPE_HRULE:
        case GRAPH_ITEM_TYPE_VRULE:
            return $old_graph_type;
            break;
    }

    /* this item is eligible to a type change */
    switch ($new_graph_type) {
        case AGGREGATE_GRAPH_TYPE_KEEP:
            /* keep entry as defined by the Graph */
            return $old_graph_type;
            break;
        case GRAPH_ITEM_TYPE_STACK:
            /* create an AREA/STACK graph
             * pay attention to AREA handling!
             * any AREA/STACKed graph needs a base AREA entry
             * but e.g. a graph that prints on both negative and positive y-axis may hold two AREAs
             * so it's a good idea to keep all AREA entries of the first aggregated elementary graph (index 0)*/
            if ($graph_index == 0 &&
                ($old_graph_type == GRAPH_ITEM_TYPE_STACK ||
                $old_graph_type == GRAPH_ITEM_TYPE_LINESTACK ||
                $old_graph_type == GRAPH_ITEM_TYPE_LINE1 ||
                $old_graph_type == GRAPH_ITEM_TYPE_LINE2 ||
                $old_graph_type == GRAPH_ITEM_TYPE_LINE3)) {
                /* if the graph type is a stack and the item is 1, it must be converted to area */
                return GRAPH_ITEM_TYPE_AREA;
            } elseif ($graph_index > 0 && $old_graph_type == GRAPH_ITEM_TYPE_AREA) {
                /* if the graph type is a stack and the item is 1, it must be converted to area */
                return GRAPH_ITEM_TYPE_STACK;
            } elseif ($graph_index == 0 && $old_graph_type == GRAPH_ITEM_TYPE_AREA) {
                /* don't change (multi-)AREAs on the first graph */
                return $old_graph_type;
            } else {
                /* this is either
                 * - not the first graph, any item type:	convert to STACK
                 * - the first graph and a LINEx item: 		convert to STACK
                 */
                return GRAPH_ITEM_TYPE_STACK;
            }

            /* for a pure LINEx graph,
             * this will result in a pure STACKed graph, without any AREA
             * we will take care of this at the very end, after adding the last graph to the aggregate, during post-processing
             */
            break;
        case AGGREGATE_GRAPH_TYPE_KEEP_STACKED:
            /* Like GRAPH_ITEM_TYPE_STACK but don't convert first item to AREA */
            if ($graph_index == 0) {
                if ($old_graph_type == GRAPH_ITEM_TYPE_STACK) {
                    return GRAPH_ITEM_TYPE_AREA;
                }
                return $old_graph_type;
            } else {
                return GRAPH_ITEM_TYPE_STACK;
            }
            break;
        case AGGREGATE_GRAPH_TYPE_LINE1_STACK:
            if ($graph_index == 0) {
                return GRAPH_ITEM_TYPE_LINE1;
            } else {
                return GRAPH_ITEM_TYPE_LINESTACK;
            }
            break;
        case AGGREGATE_GRAPH_TYPE_LINE2_STACK:
            if ($graph_index == 0) {
                return GRAPH_ITEM_TYPE_LINE2;
            } else {
                return GRAPH_ITEM_TYPE_LINESTACK;
            }
            break;
        case AGGREGATE_GRAPH_TYPE_LINE3_STACK:
            if ($graph_index == 0) {
                return GRAPH_ITEM_TYPE_LINE3;
            } else {
                return GRAPH_ITEM_TYPE_LINESTACK;
            }
            break;
        case GRAPH_ITEM_TYPE_LINE1:
        case GRAPH_ITEM_TYPE_LINE2:
        case GRAPH_ITEM_TYPE_LINE3:
        case GRAPH_ITEM_TYPE_LINESTACK:
            return $new_graph_type;
            break;
    }
}

/**
 * duplicate_color_template				- duplicate color template
 *
 * @param int $_color_template_id		- id of the base color template
 * @param string $color_template_title	- title of the duplicated color template
 */
function duplicate_color_template($_color_template_id, $color_template_title)
{
    cacti_log(__FUNCTION__ . ' called. Color Template Id: ' . $_color_template_id . ' Title: ' . $color_template_title, true, 'AGGREGATE', POLLER_VERBOSITY_DEVDBG);

    /* fetch data from table color_templates */
    $color_template = db_fetch_row_prepared(
        'SELECT *
		FROM color_templates
		WHERE color_template_id = ?',
        array($_color_template_id)
    );

    /* fetch data from table color_template_items */
    $color_template_items = db_fetch_assoc_prepared(
        'SELECT *
		FROM color_template_items
		WHERE color_template_id = ?',
        array($_color_template_id)
    );

    $save = array();

    /* create new entry: color_templates */
    $save['color_template_id'] = 0;

    /* substitute the title variable */
    $save['name'] = str_replace('<template_title>', $color_template['name'], $color_template_title);

    cacti_log(__FUNCTION__ . ' called. Id:' . $_color_template_id . ' Title: ' . $color_template_title . ' Replaced: ' . $save['name'], true, 'AGGREGATE', POLLER_VERBOSITY_DEVDBG);

    $new_color_template_id = sql_save($save, 'color_templates', 'color_template_id');

    /* create new entry(s): color_template_items */
    if (cacti_sizeof($color_template_items)) {
        foreach ($color_template_items as $color_template_item) {
            $save = array();
            $save['color_template_item_id'] = 0;
            $save['color_template_id'] = $new_color_template_id;
            $save['color_id'] = $color_template_item['color_id'];
            $save['sequence'] = $color_template_item['sequence'];

            cacti_log(__FUNCTION__ . ' called. Id:' . $new_color_template_id . ' Color: ' . $save['color_id'] . ' sequence: ' . $save['sequence'], true, 'AGGREGATE', POLLER_VERBOSITY_DEBUG);

            $new_color_template_item_id = sql_save($save, 'color_template_items', 'color_template_item_id');
        }
    }
}

/**
 * aggregate_cdef_make0			- return the id of a 'Make 0' cdef, create that cdef if necessary
 */
function aggregate_cdef_make0()
{
    global $config;

    include_once($config['base_path'] . '/lib/cdef.php');

    cacti_log(__FUNCTION__ . ' called', true, 'AGGREGATE', POLLER_VERBOSITY_DEVDBG);

    # magic name of new cdef
    $magic   = '_MAKE 0';

    # search the 'magic' cdef
    $cdef_id = aggregate_graph_fetch_value(
        'SELECT id
		FROM cdef
		WHERE name = ?',
        array($magic)
    );

    if (isset($cdef_id) && $cdef_id > 0) {
        return $cdef_id;	# hoping, that nobody changed the cdef_items!
    }

    # create a new cdef entry
    $save           = array();
    $save['id']     = 0;
    $save['hash']   = get_hash_cdef(0);
    $save['system'] = 1;
    $save['name']   = $magic;

    # save the cdef itself
    $new_cdef_id  = aggregate_graph_save_row($save, 'cdef');

    cacti_log(__FUNCTION__ . ' created new cdef: ' . $new_cdef_id . ' name: ' . $magic, true, 'AGGREGATE', POLLER_VERBOSITY_DEBUG);

    # create a new cdef item entry
    $save             = array();
    $save['id']       = 0;
    $save['hash']     = get_hash_cdef(0, 'cdef_item');
    $save['cdef_id']  = $new_cdef_id;
    $save['sequence'] = 1;
    $save['type']     = 6; # this will be replaced by a define as soon as it exists for a pure text field
    $save['value']    = 'CURRENT_DATA_SOURCE,0,*';

    # save the cdef item, there's only one!
    $cdef_item_id = aggregate_graph_save_row($save, 'cdef_items');

    cacti_log(__FUNCTION__ . ' created new cdef item: ' . $cdef_item_id, true, 'AGGREGATE', POLLER_VERBOSITY_DEBUG);

    return $new_cdef_id;
}

/** Resolve totalling expressions without treating a failed read as an empty CDEF. */
function aggregate_graph_cdef_text($cdef_id, $path = array())
{
    global $cdef_functions, $cdef_operators;
    $key = (string) $cdef_id;
    if (isset($path[$key])) {
        throw new RuntimeException('Aggregate CDEF recursion is cyclic.');
    }
    $path[$key] = true;
    if (!aggregate_graph_fetch_row('SELECT id FROM cdef WHERE id = ?', array($cdef_id))) {
        throw new RuntimeException('Aggregate CDEF parent is unavailable.');
    }
    $items = aggregate_graph_fetch_rows('SELECT id,type,value FROM cdef_items WHERE cdef_id = ? ORDER BY sequence', array($cdef_id));
    $values = array();
    foreach ($items as $item) {
        switch ((int) $item['type']) {
            case 1:
                if (!isset($cdef_functions[$item['value']])) {
                    throw new RuntimeException('Aggregate CDEF function is unavailable.');
                }
                $values[] = $cdef_functions[$item['value']];
                break;
            case 2:
                if (!isset($cdef_operators[$item['value']])) {
                    throw new RuntimeException('Aggregate CDEF operator is unavailable.');
                }
                $values[] = $cdef_operators[$item['value']];
                break;
            case 5:
                $values[] = aggregate_graph_cdef_text($item['value'], $path);
                break;
            case 4:
            case 6:
                $values[] = $item['value'];
                break;
            default:
                throw new RuntimeException('Aggregate CDEF item type is unavailable.');
        }
    }
    return implode(',', $values);
}

/**
 * aggregate_cdef_totalling			- create a totalling CDEF, if need be
 * @param int $_new_graph_id		- id of new graph
 * @param int $_graph_item_sequence	- current graph item sequence
 * @param int $_total_type			- what type of totalling is required?
 */
function aggregate_cdef_totalling($_new_graph_id, $_graph_item_sequence, $_total_type)
{
    global $config;

    include_once($config['base_path'] . '/lib/cdef.php');

    cacti_log(__FUNCTION__ . ' called. Working on Graph: ' . $_new_graph_id . ' sequence: ' . $_graph_item_sequence . ' totalling: ' . $_total_type, true, 'AGGREGATE', POLLER_VERBOSITY_DEVDBG);

    # take graph item data for the totalling items
    if (!empty($_new_graph_id)) {
        // Legends must use the same total CDEF as their corresponding lines.
        $graph_template_items = aggregate_graph_fetch_rows(
            "SELECT id, cdef_id
			FROM graph_templates_item
			WHERE local_graph_id = ?
			AND sequence >= ?
			ORDER BY sequence",
            [$_new_graph_id, $_graph_item_sequence]
        );

        cacti_log(__FUNCTION__ . " totalling query: graph=$_new_graph_id seq=$_graph_item_sequence", true, 'AGGREGATE', POLLER_VERBOSITY_DEBUG);
    }

    # now get the list of cdefs
    $_cdefs = aggregate_graph_fetch_rows('SELECT id, name FROM cdef ORDER BY id');
    $cdefs  = array();

    # build cdefs array to allow for indexing on cdef_id
    foreach ($_cdefs as $_cdef) {
        $cdefs[$_cdef['id']]['id'] = $_cdef['id'];
        $cdefs[$_cdef['id']]['name'] = $_cdef['name'];
        $cdefs[$_cdef['id']]['cdef_text'] = aggregate_graph_cdef_text($_cdef['id']);
    }

    # add pseudo CDEF for CURRENT_DATA_SOURCE, in case CDEF=NONE
    # we then may apply the standard CDEF procedure to create a new CDEF
    $cdefs[0]['id']        = 0;
    $cdefs[0]['name']      = 'Items';
    $cdefs[0]['cdef_text'] = 'CURRENT_DATA_SOURCE';

    /* new CDEF(s) are required! */
    $num_items = cacti_sizeof($graph_template_items);
    if ($num_items > 0) {
        $i = 0;
        foreach ($graph_template_items as $graph_template_item) {
            # current cdef
            $cdef_id   = $graph_template_item['cdef_id'];
            $cdef_name = $cdefs[$cdef_id]['name'];
            $cdef_text = $cdefs[$cdef_id]['cdef_text'];

            cacti_log(__FUNCTION__ . ' cdef id: ' . $cdef_id . ' name: ' . $cdef_name . ' value: ' . $cdef_text, true, 'AGGREGATE', POLLER_VERBOSITY_DEBUG);

            # new cdef
            $new_cdef_text = 'INVALID';	# in case sth goes wrong
            switch ($_total_type) {
                case AGGREGATE_TOTAL_TYPE_SIMILAR:
                    $new_cdef_text = str_replace('CURRENT_DATA_SOURCE', 'SIMILAR_DATA_SOURCES_NODUPS', $cdef_text);
                    break;
                case AGGREGATE_TOTAL_TYPE_ALL:
                    $new_cdef_text = str_replace('CURRENT_DATA_SOURCE', 'ALL_DATA_SOURCES_NODUPS', $cdef_text);
                    break;
            }

            # is the new cdef already present?
            $new_cdef_id = '';
            foreach ($cdefs as $cdef) {
                cacti_log(__FUNCTION__ . ' verify matching cdef: ' . $cdef['id'] . ' on: ' . $cdef['cdef_text'], true, 'AGGREGATE', POLLER_VERBOSITY_DEBUG);

                if ($cdef['cdef_text'] == $new_cdef_text) {
                    $new_cdef_id = $cdef['id'];
                    cacti_log(__FUNCTION__ . ' matching cdef: ' . $new_cdef_id, true, 'AGGREGATE', POLLER_VERBOSITY_DEBUG);
                    # leave on first match
                    break;
                }
            }

            # in case, we have NO match
            if (empty($new_cdef_id)) {
                # create a new cdef entry
                $save           = array();
                $save['id']     = 0;
                $save['hash']   = get_hash_cdef(0);
                $save['system'] = 1;
                $new_cdef_name  = 'INVALID ' . $cdef_name; # in case anything goes wrong

                switch ($_total_type) {
                    case AGGREGATE_TOTAL_TYPE_SIMILAR:
                        $new_cdef_name = '_AGGREGATE SIMILAR ' . $cdef_name;
                        break;
                    case AGGREGATE_TOTAL_TYPE_ALL:
                        $new_cdef_name = '_AGGREGATE ALL ' . $cdef_name;
                        break;
                }

                $save['name']   = $new_cdef_name;

                # save the cdef itself
                $new_cdef_id  = aggregate_graph_save_row($save, 'cdef');

                cacti_log(__FUNCTION__ . ' created new cdef: ' . $new_cdef_id . ' name: ' . $new_cdef_name . ' value: ' . $new_cdef_text, true, 'AGGREGATE', POLLER_VERBOSITY_DEBUG);

                # create a new cdef item entry
                $save             = array();
                $save['id']       = 0;
                $save['hash']     = get_hash_cdef(0, 'cdef_item');
                $save['cdef_id']  = $new_cdef_id;
                $save['sequence'] = 1;
                $save['type']     = 6; # this will be replaced by a define as soon as it exists for a pure text field
                $save['value']    = $new_cdef_text;

                # save the cdef item, there's only one!
                $cdef_item_id     = aggregate_graph_save_row($save, 'cdef_items');

                cacti_log(__FUNCTION__ . ' created new cdef item: ' . $cdef_item_id, true, 'AGGREGATE', POLLER_VERBOSITY_DEBUG);

                # now extend the cdef array to learn the newly entered cdef for the next loop
                $cdefs[$new_cdef_id]['id']        = $new_cdef_id;
                $cdefs[$new_cdef_id]['name']      = $new_cdef_name;
                $cdefs[$new_cdef_id]['cdef_text'] = $new_cdef_text;
            }

            # now that we have a new cdef id, update record accordingly
            aggregate_graph_execute(
                'UPDATE graph_templates_item
				SET cdef_id = ?
				WHERE id = ?',
                array($new_cdef_id, $graph_template_item['id'])
            );

            cacti_log(__FUNCTION__ . ' updated new cdef id: ' . $new_cdef_id . ' for item: ' . $graph_template_item['id'], true, 'AGGREGATE', POLLER_VERBOSITY_DEBUG);
        }
    }
}

/** auto_hr			- set a new hr when items are skipped
 * @param array $s	- array of skipped items
 * @param array $h	- array of items with HR
 * returns array	- array with new HR markers
 */
function auto_hr($s, $h)
{
    cacti_log(__FUNCTION__ . ' called', true, 'AGGREGATE', POLLER_VERBOSITY_DEVDBG);

    # start at end of array, both arrays are from 1 .. cacti_count(array)
    $i = cacti_count($h);

    # make sure, that last item always has a HR, even if template does not have any
    $h[$i] = true;

    do {
        # if skipped item has a HR
        if (isset($s[$i]) && ($s[$i] > 0) && $h[$i]) {
            # set previous item (if any) to HR
            if (isset($h[$i - 1])) {
                $h[$i - 1] = $h[$i];
            }
        }
    } while ($i-- > 0);

    return $h;
}

/** auto_title					- generate a title suggested to the user
 * @param int $_local_graph_id	- the id of the graph stanza
 * returns string				- the title
 */
function auto_title($_local_graph_id)
{
    cacti_log(__FUNCTION__ . ' called. Local Graph Id: ' . $_local_graph_id, true, 'AGGREGATE', POLLER_VERBOSITY_DEVDBG);

    # apply given graph title, but drop host and query variables
    $graph_title = 'Aggregate ';
    $graph_title .= db_fetch_cell_prepared(
        'SELECT title
		FROM graph_templates_graph
		WHERE local_graph_id = ?',
        array($_local_graph_id)
    );

    cacti_log('title:' . $graph_title, true, 'AGGREGATE', POLLER_VERBOSITY_DEBUG);

    # remove all '- |query_*|' occurrences
    $pattern = '/-?\s+\|query_\w+\|/';
    $graph_title = preg_replace($pattern, '', $graph_title);

    cacti_log('title:' . $graph_title, true, 'AGGREGATE', POLLER_VERBOSITY_DEBUG);

    # remove all '- |host_*|' occurrences
    $pattern = '/-?\s+\|host_\w+\|/';
    $graph_title = preg_replace($pattern, '', $graph_title);

    cacti_log('title:' . $graph_title, true, 'AGGREGATE', POLLER_VERBOSITY_DEBUG);

    return $graph_title;
}

function api_aggregate_remove_multi($graphs)
{
    global $config;

    include_once($config['base_path'] . '/lib/api_graph.php');

    if (cacti_sizeof($graphs)) {
        foreach ($graphs as $graph) {
            $ag = db_fetch_cell_prepared(
                'SELECT id
				FROM aggregate_graphs
				WHERE local_graph_id = ?',
                array($graph)
            );

            db_execute_prepared(
                'DELETE FROM aggregate_graphs
				WHERE local_graph_id = ?',
                array($graph)
            );

            db_execute_prepared(
                'DELETE FROM aggregate_graphs_items
				WHERE aggregate_graph_id = ?',
                array($ag)
            );

            db_execute_prepared(
                'DELETE FROM aggregate_graphs_graph_item
				WHERE aggregate_graph_id = ?',
                array($ag)
            );
        }

        api_graph_remove_multi($graphs);
    }
}

/* To-do remove orphaned elements */
function aggregate_prune_graphs($local_graph_id = 0)
{
    $aggregate_graphs = array();
    $local_graph_ids  = array();

    $sql_where        = '';
    if ($local_graph_id > 0) {
        $sql_where = "AND pagi.local_graph_id=$local_graph_id";
    }

    // Phase 1 Aggregate Graphs
    $pruneme = db_fetch_assoc("SELECT
		pagi.aggregate_graph_id,
		pagi.local_graph_id
		FROM aggregate_graphs_items AS pagi
		LEFT JOIN graph_local AS gl
		ON pagi.local_graph_id=gl.id
		WHERE gl.id IS NULL
		$sql_where");

    foreach ($pruneme as $p) {
        $local_graph_ids[$p['local_graph_id']]      = $p['local_graph_id'];
        $aggregate_graphs[$p['aggregate_graph_id']] = $p['aggregate_graph_id'];
    }

    if (cacti_sizeof($local_graph_ids)) {
        db_execute('DELETE FROM aggregate_graphs_items
			WHERE local_graph_id IN (' . implode(',', $local_graph_ids) . ')');
    }

    if (cacti_sizeof($aggregate_graphs) || $local_graph_id > 0) {
        if ($local_graph_id > 0) {
            $agg_graph = db_fetch_cell_prepared(
                'SELECT id
				FROM aggregate_graphs
				WHERE local_graph_id = ?',
                array($local_graph_id)
            );

            if (!empty($agg_graph)) {
                $aggregate_graphs[$agg_graph] = $agg_graph;
            }
        }

        // Phase 2 - Graphs based upon aggregates
        foreach ($aggregate_graphs as $a) {
            $graph_id = db_fetch_cell_prepared(
                'SELECT local_graph_id
				FROM aggregate_graphs
				WHERE id = ?',
                array($a)
            );

            $bad_graph_items = array_rekey(db_fetch_assoc_prepared('SELECT gti.id
				FROM graph_templates_item AS gti
				LEFT JOIN data_template_rrd AS dtr
				ON gti.task_item_id=dtr.id
				WHERE gti.local_graph_id = ?
				AND dtr.id IS NULL
				AND gti.graph_type_id IN (4,5,6,7,8,9)', array($graph_id)), 'id', 'id');

            if (cacti_sizeof($bad_graph_items)) {
                db_execute('DELETE FROM graph_templates_item
					WHERE id IN (' . implode(',', $bad_graph_items) . ')');
            }
        }
    }
}

function api_aggregate_convert_to_graph($graphs)
{
    if (cacti_sizeof($graphs)) {
        foreach ($graphs as $graph) {
            $ag = db_fetch_cell_prepared(
                'SELECT id
				FROM aggregate_graphs
				WHERE local_graph_id = ?',
                array($graph)
            );

            db_execute_prepared(
                'DELETE FROM aggregate_graphs
				WHERE local_graph_id = ?',
                array($graph)
            );

            db_execute_prepared(
                'DELETE FROM aggregate_graphs_items
				WHERE aggregate_graph_id = ?',
                array($ag)
            );

            db_execute_prepared(
                'DELETE FROM aggregate_graphs_graph_item
				WHERE aggregate_graph_id = ?',
                array($ag)
            );

            $graph_template = db_fetch_cell_prepared(
                'SELECT MAX(gl.graph_template_id)
				FROM graph_local AS gl
				INNER JOIN graph_templates_item AS gti
				ON gl.id = gti.local_graph_id
				INNER JOIN data_template_rrd AS dtr
				ON dtr.id = gti.task_item_id
				WHERE dtr.id IN (
					SELECT DISTINCT dtr.id FROM graph_local AS gl
					INNER JOIN graph_templates_item AS gti
					ON gti.local_graph_id = gl.id
					INNER JOIN data_template_rrd AS dtr
					ON dtr.id = gti.task_item_id
					WHERE gl.id = ?
				)',
                array($graph)
            );

            if ($graph_template > 0) {
                db_execute_prepared(
                    'UPDATE graph_local
					SET graph_template_id = ?
					WHERE id = ?',
                    array($graph_template, $graph)
                );
            }
        }
    }
}

function aggregate_make_sql_where($sql_where, $items, $field)
{
    if ($sql_where != '') {
        $sql_where .= ' AND (';
    } else {
        $sql_where = 'WHERE (';
    }

    $indentation = 0;
    $termcount   = 0;

    if (cacti_sizeof($items)) {
        foreach ($items as $i) {
            $i = trim($i);
            while (substr($i, 0, 1) == '(') {
                $indentation++;
                $termcount = 0;
                $sql_where .= '(';
                $i = substr($i, 1);
            }

            $split = strpos($i, ')');
            if ($split !== false) {
                $end = trim(substr($i, $split));
                $i   = substr($i, 0, $split);
            } else {
                $end = '';
            }

            if ($i != '') {
                if (strtolower($i) == 'and') {
                    $sql_where .= ' AND ';
                } elseif (strtolower($i) == 'or') {
                    $sql_where .= ' OR ';
                } else {
                    $sql_where .= ($termcount > 0 ? ' OR ' : '') . $field . ' LIKE ' . db_qstr('%' . db_like_escape(trim($i)) . '%');
                    $termcount++;
                }
            }

            if ($end != '') {
                while (substr($end, 0, 1) == ')') {
                    $indentation--;
                    $termcount = 0;
                    $sql_where .= ')';
                    $end = trim(substr($end, 1));
                }
            }
        }
    }

    $sql_where .= ')';

    return trim($sql_where);
}

function aggregate_items_filter_sql($sql_where, $rfilter, $field)
{
    if ($rfilter == '') {
        return $sql_where;
    }

    if (is_usable_regex($rfilter)) {
        return ($sql_where != '' ? $sql_where . ' AND ' : 'WHERE ') . $field . ' ' . db_qstr_rlike($rfilter);
    }

    return aggregate_make_sql_where($sql_where, explode(' ', $rfilter), $field);
}

function aggregate_migration_graph_templates(array $local_graph_ids): array
{
    if (!cacti_sizeof($local_graph_ids)) {
        return array();
    }

    $task_items = array_rekey(db_fetch_assoc_prepared(
        'SELECT DISTINCT task_item_id
		FROM graph_templates_item
		WHERE local_graph_id IN (' . trim(str_repeat('?, ', cacti_sizeof($local_graph_ids)), ', ') . ')',
        array_values($local_graph_ids)
    ), 'task_item_id', 'task_item_id');

    if (!cacti_sizeof($task_items)) {
        return array();
    }

    return db_fetch_assoc_prepared(
        'SELECT DISTINCT graph_template_id
		FROM graph_templates_item
		WHERE task_item_id IN (' . trim(str_repeat('?, ', cacti_sizeof($task_items)), ', ') . ') AND graph_template_id>0',
        array_values($task_items)
    );
}
