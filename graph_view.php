<?php
/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

$guest_account = true;

include('./include/auth.php');
include_once('./lib/html_tree.php');
include_once('./lib/html_graph.php');
include_once('./lib/api_tree.php');
include_once('./lib/graphs.php');
include_once('./lib/reports.php');
include_once('./lib/timespan_settings.php');

/* set the default graph action */
set_default_graph_action();

require_once __DIR__ . '/lib/graph_display.php';
$action = get_nfilter_request_var('action');
graph_display_forward(new \Kadupul\Graphing\Infrastructure\Legacy\GraphViewRequest(
    is_string($action) ? $action : '',
    (int) ($_SESSION['sess_user_id'] ?? 0),
    $item_rows ?? [],
    $graph_timespans ?? [],
    $alignment ?? [],
    $graph_sources ?? []
));

function get_matching_nodes()
{
    $my_matches = array();

    $filter = '%' . get_nfilter_request_var('str') . '%';

    if (get_nfilter_request_var('str') != '') {
        $matching = db_fetch_assoc_prepared(
            "SELECT gti.parent, gti.graph_tree_id
			FROM graph_tree_items AS gti
			LEFT JOIN host AS h
			ON h.id = gti.host_id
			LEFT JOIN (
				SELECT DISTINCT site_id
				FROM host
				WHERE description LIKE ?
				OR hostname LIKE ?
			) AS h2
			ON h2.site_id = gti.site_id
			LEFT JOIN (
				SELECT local_graph_id
				FROM graph_templates_graph
				WHERE local_graph_id > 0
				AND title_cache LIKE ?
			) AS gtg
			ON gtg.local_graph_id = gti.local_graph_id
			LEFT JOIN (
				SELECT id
				FROM sites
				WHERE name LIKE ?
			) AS site
			ON site.id = gti.site_id
			WHERE (gti.title LIKE ?)
			OR (h.description LIKE ? AND (gti.host_id > 0 OR gti.site_id > 0))
			OR (h.hostname LIKE ? AND (gti.host_id > 0 OR gti.site_id > 0))
			OR (h2.site_id > 0)
			OR (gtg.local_graph_id > 0)
			OR (site.id > 0)",
            array($filter, $filter, $filter, $filter, $filter, $filter, $filter)
        );
    } else {
        $matching = db_fetch_assoc("SELECT parent, graph_tree_id FROM graph_tree_items");
    }

    if (cacti_sizeof($matching)) {
        foreach ($matching as $row) {
            $match   = array();
            $visited = array();
            while ($row['parent'] != '0') {
                // Branches that hold each other have no way to the root.
                if (isset($visited[$row['parent']])) {
                    $row = array();
                    break;
                }
                $visited[$row['parent']] = true;
                $match[] = 'tbranch-' . $row['parent'];

                $row = db_fetch_row_prepared(
                    'SELECT parent, graph_tree_id
					FROM graph_tree_items
					WHERE id = ?',
                    array($row['parent'])
                );

                if (!cacti_sizeof($row)) {
                    break;
                }
            }

            if (cacti_sizeof($row)) {
                $match[]      = 'tree_anchor-' . $row['graph_tree_id'];
                $my_matches[] = array_reverse($match);
            }
        }

        // Now flatten the list of nodes
        $final_array = array();
        $level = 0;
        while (true) {
            $found = 0;
            foreach ($my_matches as $match) {
                if (isset($match[$level])) {
                    if ($level == 0) {
                        $final_array[$match[$level]][$match[$level]] = 1;
                    } else {
                        $final_array[$match[0]][$match[$level]] = 1;
                    }
                    $found++;
                }
            }
            $level++;

            if ($found == 0) {
                break;
            }
        }

        $fa = array();

        if (cacti_sizeof($final_array)) {
            foreach ($final_array as $key => $matches) {
                foreach ($matches as $branch => $dnc) {
                    $fa[] = $branch;
                }
            }
        }

        header('Content-Type: application/json; charset=utf-8');

        print json_encode($fa);
    }
}

function graph_view_ajax_reports(): void
{
    // Add to a report
    get_filter_request_var('report_id');
    get_filter_request_var('timespan');
    get_filter_request_var('align');

    if (isset_request_var('graph_list')) {
        $items = explode(',', get_request_var('graph_list'));

        if (cacti_sizeof($items)) {
            $good = true;

            foreach ($items as $item) {
                if (!reports_add_graphs(get_filter_request_var('report_id'), $item, get_request_var('timespan'), get_request_var('align'))) {
                    raise_message('reports_add_error');
                    $good = false;
                    break;
                }
            }

            if ($good) {
                raise_message('reports_graphs_added');
            }
        }
    } else {
        raise_message('reports_no_graph');
    }

    header('Location: graph_view.php?action=list&header=false');
}

function graph_view_update_timespan(): void
{
    $_SESSION['sess_current_date1'] = get_request_var('date1');
    $_SESSION['sess_current_date2'] = get_request_var('date2');
}

function graph_view_save(): void
{
    if (is_view_allowed('graph_settings')) {
        get_filter_request_var('columns');
        get_filter_request_var('predefined_timespan');
        get_filter_request_var('predefined_timeshift');
        get_filter_request_var('graphs');
        get_filter_request_var('thumbnails', FILTER_VALIDATE_REGEXP, array('options' => array('regexp' => '^(true|false)$')));

        if (isset_request_var('predefined_timespan')) {
            set_graph_config_option('default_timespan', get_request_var('predefined_timespan'));
        }

        if (isset_request_var('predefined_timeshift')) {
            set_graph_config_option('default_timeshift', get_request_var('predefined_timeshift'));
        }

        if (isset_request_var('section') && get_nfilter_request_var('section') == 'preview') {
            if (isset_request_var('columns')) {
                set_graph_config_option('num_columns', get_request_var('columns'));
            }
            if (isset_request_var('graphs')) {
                set_graph_config_option('preview_graphs_per_page', get_request_var('graphs'));
            }
            if (isset_request_var('thumbnails')) {
                set_graph_config_option('thumbnail_section_preview', get_nfilter_request_var('thumbnails') == 'true' ? 'on' : '');
            }
        } else {
            if (isset_request_var('columns')) {
                set_graph_config_option('num_columns_tree', get_request_var('columns'));
            }
            if (isset_request_var('graphs')) {
                set_graph_config_option('treeview_graphs_per_page', get_request_var('graphs'));
            }
            if (isset_request_var('thumbnails')) {
                set_graph_config_option('thumbnail_section_tree_2', get_request_var('thumbnails') == 'true' ? 'on' : '');
            }
        }
    }
}

function graph_view_tree(\Twig\Environment $twig): void
{
    html_validate_tree_vars();

    if (isset_request_var('tree_id')) {
        $_SESSION['sess_tree_id'] = get_filter_request_var('tree_id');
    }

    top_graph_header();

    print $twig->render('graphing/view_tree_widths.html.twig', [
        'minimum' => (int) read_user_setting('min_tree_width'),
        'maximum' => (int) read_user_setting('max_tree_width'),
        'nonce' => CactiSecureHeaders::getNonce(),
    ]);
    bottom_footer();
}

function graph_view_get_node(): void
{
    $parent  = -1;
    $tree_id = 0;

    if (isset_request_var('tree_id')) {
        if (get_nfilter_request_var('tree_id') == 0 && strstr(get_nfilter_request_var('id'), 'tbranch-') !== false) {
            $tree_id = db_fetch_cell_prepared(
                'SELECT graph_tree_id
				FROM graph_tree_items
				WHERE id = ?',
                array(str_replace('tbranch-', '', get_nfilter_request_var('id')))
            );
        } else if (get_nfilter_request_var('tree_id') == 'default' ||
            get_nfilter_request_var('tree_id') == 'undefined' ||
            get_nfilter_request_var('tree_id') == '') {

            $tree_id = read_user_setting('default_tree_id');
        } elseif (get_nfilter_request_var('tree_id') == 0 &&
            substr_count(get_nfilter_request_var('id'), 'tree_anchor') > 0) {

            $ndata = explode('-', get_nfilter_request_var('id'));
            $tree_id = $ndata[1];
            input_validate_input_number($tree_id);
        }
    } else {
        $tree_id = read_user_setting('default_tree_id');
    }

    if (isset_request_var('id') && get_nfilter_request_var('id') != '#') {
        if (substr_count(get_nfilter_request_var('id'), 'tree_anchor')) {
            $parent = -1;
        } else {
            $ndata = explode('_', get_nfilter_request_var('id'));

            foreach ($ndata as $node) {
                $pnode = explode('-', $node);

                if ($pnode[0] == 'tbranch') {
                    $parent = $pnode[1];
                    input_validate_input_number($parent);

                    $tree_id = db_fetch_cell_prepared(
                        'SELECT graph_tree_id
						FROM graph_tree_items
						WHERE id = ?',
                        array($parent)
                    );

                    break;
                }
            }
        }
    }

    api_tree_get_main($tree_id, $parent);
}

function graph_view_tree_content(\Twig\Environment $twig): void
{
    html_validate_tree_vars();

    top_graph_header();

    if (!is_view_allowed('show_tree')) {
        print "<font class='txtErrorTextBox'>" . __('YOU DO NOT HAVE RIGHTS FOR TREE VIEW') . '</font>';
        return;
    }

    if (!isempty_request_var('node')) {
        $_SESSION['sess_graph_node'] = sanitize_search_string(get_nfilter_request_var('node'));

        if (!isempty_request_var('hgd')) {
            $_SESSION['sess_graph_hgd'] = sanitize_search_string(get_nfilter_request_var('hgd'));
        } else {
            $_SESSION['sess_graph_hgd'] = '';
        }
    } elseif (isset($_SESSION['sess_graph_node'])) {
        set_request_var('node', $_SESSION['sess_graph_node']);
        set_request_var('hgd', $_SESSION['sess_graph_hgd']);
    }

    print $twig->render('graphing/view_tree_content.html.twig', [
        'start' => (int) get_current_graph_start(), 'end' => (int) get_current_graph_end(),
        'offset' => (int) date('Z'), 'refreshMs' => (int) read_user_setting('page_refresh') * 1000,
        'refreshUrl' => str_replace('tree_content', 'tree', validate_redirect_url($_SERVER['REQUEST_URI'] ?? '')),
        'nonce' => CactiSecureHeaders::getNonce(),
    ]);

    $access_denied = false;
    $tree_parameters = array();
    $tree_id = 0;
    $node_id = 0;
    $hgdata  = 0;

    if (isset_request_var('node')) {
        $parts = explode('-', sanitize_search_string(get_request_var('node')));

        // Check for tree anchor
        if (strpos(get_nfilter_request_var('node'), 'tree_anchor') !== false) {
            $tree_id = (int) $parts[1];
            $node_id = 0;
        } elseif (strpos(get_nfilter_request_var('node'), 'tbranch') !== false) {
            // Check for branch
            $node_id = (int) $parts[1];
            $tree_id = db_fetch_cell_prepared(
                'SELECT graph_tree_id
				FROM graph_tree_items
				WHERE id = ?',
                array($node_id)
            );
        }
    }

    if (isset_request_var('hgd')) {
        $hgdata = get_request_var('hgd');
    }

    if ($tree_id > 0) {
        if (!is_tree_allowed($tree_id, 0, true)) {
            header('Location: permission_denied.php');
            return;
        }

        grow_right_pane_tree($tree_id, $node_id, $hgdata);
    }

    bottom_footer();
}

function graph_view_preview(): void
{
    if (!is_view_allowed('show_preview')) {
        print "<font class='txtErrorTextBox'>" . __('YOU DO NOT HAVE RIGHTS FOR PREVIEW VIEW') . "</font>";
        bottom_footer();
        return;
    }

    if (isset_request_var('external_id')) {
        $host_id = db_fetch_cell_prepared('SELECT id FROM host WHERE external_id = ?', array(get_nfilter_request_var('external_id')));
        if (!empty($host_id)) {
            set_request_var('host_id', $host_id);
            set_request_var('reset', true);
        }
    }

    html_graph_validate_preview_request_vars();

    top_graph_header();

    /* include graph view filter selector */
    html_start_box(__('Graph Preview Filters') . (isset_request_var('style') && get_request_var('style') != '' ? ' ' . __('[ Custom Graph List Applied - Filtering from List ]') : ''), '100%', '', '3', 'center', '');

    html_graph_preview_filter('graph_view.php', 'preview');

    html_end_box();

    /* the user select a bunch of graphs of the 'list' view and wants them displayed here */
    $sql_or = '';
    if (isset_request_var('style')) {
        if (get_request_var('style') == 'selective') {
            $graph_list = array();

            /* process selected graphs */
            if (!isempty_request_var('graph_list')) {
                foreach (explode(',', get_request_var('graph_list')) as $item) {
                    if (is_numeric($item)) {
                        $graph_list[$item] = 1;
                    }
                }
            }
            if (!isempty_request_var('graph_add')) {
                foreach (explode(',', get_request_var('graph_add')) as $item) {
                    if (is_numeric($item)) {
                        $graph_list[$item] = 1;
                    }
                }
            }
            /* remove items */
            if (!isempty_request_var('graph_remove')) {
                foreach (explode(',', get_request_var('graph_remove')) as $item) {
                    unset($graph_list[$item]);
                }
            }

            $i = 0;
            foreach ($graph_list as $item => $value) {
                $graph_array[$i] = $item;
                $i++;
            }

            if ((isset($graph_array)) && (cacti_sizeof($graph_array) > 0)) {
                /* build sql string including each graph the user checked */
                $sql_or = array_to_sql_or($graph_array, 'gtg.local_graph_id');
            }
        }
    }

    $total_graphs = 0;

    /* create filter for sql */
    $sql_where  = '';
    if (!isempty_request_var('rfilter')) {
        $sql_where .= ' gtg.title_cache ' . db_qstr_rlike(get_request_var('rfilter'));
    }

    $sql_where .= ($sql_or != '' && $sql_where != '' ? ' AND ' : '') . $sql_or;

    if (!isempty_request_var('host_id') && get_request_var('host_id') > 0) {
        $sql_where .= (empty($sql_where) ? '' : ' AND') . ' gl.host_id=' . get_request_var('host_id');
    } elseif (isempty_request_var('host_id')) {
        $sql_where .= (empty($sql_where) ? '' : ' AND') . ' gl.host_id=0';
    }

    if (!isempty_request_var('graph_template_id') && get_request_var('graph_template_id') != '-1' && get_request_var('graph_template_id') != '0') {
        $sql_where .= ($sql_where != '' ? ' AND ' : '') . ' (gl.graph_template_id IN (' . implode(',', array_map('intval', preg_split('/,/', (string) get_request_var('graph_template_id'), -1, PREG_SPLIT_NO_EMPTY))) . '))';
    } elseif (get_request_var('graph_template_id') == '0') {
        $sql_where .= ($sql_where != '' ? ' AND ' : '') . ' (gl.graph_template_id IN (0))';
    }

    $limit      = (get_request_var('graphs') * (get_request_var('page') - 1)) . ',' . get_request_var('graphs');
    $order      = 'gtg.title_cache';

    $graphs     = get_allowed_graphs($sql_where, $order, $limit, $total_graphs);

    $nav = html_nav_bar('graph_view.php', MAX_DISPLAY_PAGES, get_request_var('page'), get_request_var('graphs'), $total_graphs, get_request_var('columns'), __('Graphs'), 'page', 'main');

    print $nav;

    html_start_box('', '100%', '', '3', 'center', '');

    if (get_request_var('thumbnails') == 'true') {
        html_graph_thumbnail_area($graphs, '', 'graph_start=' . get_current_graph_start() . '&graph_end=' . get_current_graph_end(), '', get_request_var('columns'));
    } else {
        html_graph_area($graphs, '', 'graph_start=' . get_current_graph_start() . '&graph_end=' . get_current_graph_end(), '', get_request_var('columns'));
    }

    html_end_box();

    if ($total_graphs) {
        print $nav;
    }

    if (!isset_request_var('header') || get_nfilter_request_var('header') == 'false') {
        bottom_footer();
    }
}

function graph_view_list(\Twig\Environment $twig, \Kadupul\Graphing\Infrastructure\Legacy\GraphViewRequest $context): void
{
    if (!is_view_allowed('show_list')) {
        print "<font class='txtErrorTextBox'>" . __('YOU DO NOT HAVE RIGHTS FOR LIST VIEW') . '</font>';
        bottom_footer();
        return;
    }

    /* reset the graph list on a new viewing */
    if (!isset_request_var('page')) {
        set_request_var('graph_list', '');
    }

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
        'rfilter' => array(
            'filter' => FILTER_VALIDATE_IS_REGEX,
            'pageset' => true,
            'default' => '',
        ),
        'graph_template_id' => array(
            'filter' => FILTER_VALIDATE_IS_NUMERIC_LIST,
            'pageset' => true,
            'default' => '-1'
        ),
        'site_id' => array(
            'filter' => FILTER_VALIDATE_INT,
            'pageset' => true,
            'default' => '-1'
        ),
        'host_id' => array(
            'filter' => FILTER_VALIDATE_INT,
            'pageset' => true,
            'default' => '-1'
        ),
        'location' => array(
            'filter' => FILTER_CALLBACK,
            'pageset' => true,
            'default' => '-1',
            'options' => array('options' => 'sanitize_search_string')
        ),
        'graph_add' => array(
            'filter' => FILTER_VALIDATE_IS_NUMERIC_LIST,
            'default' => ''
        ),
        'graph_list' => array(
            'filter' => FILTER_VALIDATE_IS_NUMERIC_LIST,
            'default' => ''
        ),
        'graph_remove' => array(
            'filter' => FILTER_VALIDATE_IS_NUMERIC_LIST,
            'default' => ''
        )
    );

    validate_store_request_vars($filters, 'sess_gl');
    /* ================= input validation ================= */

    if (get_request_var('rows') == '-1') {
        $rows = read_config_option('num_rows_table');
    } else {
        $rows = get_request_var('rows');
    }

    /* check to see if site_id and location are mismatched */
    if (get_request_var('site_id') >= 0) {
        if (get_request_var('location') != '0' && get_request_var('location') != '-1') {
            $exists = db_fetch_cell_prepared(
                'SELECT COUNT(*)
				FROM host
				WHERE site_id = ?
				AND location = ?',
                array(get_request_var('site_id'), get_request_var('location'))
            );

            if (!$exists) {
                set_request_var('location', '-1');
            }
        }
    }

    $graph_list = array();
    $graph_list_changed = isset_request_var('graph_list') || isset_request_var('graph_add') || isset_request_var('graph_remove');

    /* save selected graphs into url */
    if (!isempty_request_var('graph_list')) {
        foreach (explode(',', get_request_var('graph_list')) as $item) {
            if (ctype_digit($item)) {
                $graph_list[(int) $item] = 1;
            }
        }
    }

    if (!isempty_request_var('graph_add')) {
        foreach (explode(',', get_request_var('graph_add')) as $item) {
            if (ctype_digit($item)) {
                $graph_list[(int) $item] = 1;
            }
        }
    }

    /* remove items */
    if (!isempty_request_var('graph_remove')) {
        foreach (explode(',', get_request_var('graph_remove')) as $item) {
            unset($graph_list[$item]);
        }
    }

    /* Keep invalid request data out of the request and session state. */
    if ($graph_list_changed) {
        set_request_var('graph_list', implode(',', array_keys($graph_list)));
    }
    load_current_session_value('graph_list', 'sess_gl_graph_list', '');

    /* Older sessions may contain graph_list values from before validation. */
    $graph_list = array();
    foreach (explode(',', (string) get_request_var('graph_list')) as $item) {
        if (ctype_digit($item)) {
            $graph_list[(int) $item] = 1;
        }
    }

    $normalized_graph_list = implode(',', array_keys($graph_list));
    set_request_var('graph_list', $normalized_graph_list);
    $_SESSION['sess_gl_graph_list'] = $normalized_graph_list;

    $reports = db_fetch_assoc_prepared(
        'SELECT *
		FROM reports
		WHERE user_id = ?',
        array($_SESSION['sess_user_id'])
    );

    top_graph_header();

    form_start('graph_view.php', 'chk');

    /* display graph view filter selector */
    html_start_box(__('Graph List View Filters') . (isset_request_var('style') && get_request_var('style') != '' ? ' ' . __('[ Custom Graph List Applied - Filter FROM List ]') : ''), '100%', '', '3', 'center', '');

    $site = get_request_var('site_id');
    $locationWhere = $site >= 0 ? 'WHERE site_id = ' . db_qstr($site) : '';
    $total_rows = -1;
    $templates = [];
    foreach (get_allowed_graph_templates('', 'name', '', $total_rows) ?: [] as $template) {
        if ($template['id'] && db_fetch_cell_prepared('SELECT id FROM graph_local WHERE graph_template_id = ? LIMIT 1', [$template['id']])) {
            $templates[] = $template;
        }
    }
    $filterModel = [ 'templates' => $templates, 'itemRows' => $context->itemRows,
        'filter' => get_request_var('rfilter'), 'rows' => get_request_var('rows'),
        'selected' => explode(',', (string) get_request_var('graph_template_id')),
        'graphList' => $normalized_graph_list, 'hasReports' => (bool) $reports,
        'labels' => ['search' => __('Search'), 'go' => __('Go'), 'refresh' => __('Set/Refresh Filters'),
            'clear' => __('Clear'), 'clearFilters' => __('Clear Filters'), 'view' => __('View'),
            'viewGraphs' => __('View Graphs'), 'report' => __('Report'), 'addReport' => __('Add to a Report'),
            'template' => __('Template'), 'all' => __('All Graphs & Templates'), 'none' => __('Not Templated'),
            'graphs' => __('Graphs'), 'default' => __('Default')],
    ];
    $filterTemplate = $twig->load('graphing/view_list_filters.html.twig');
    print $filterTemplate->renderBlock('search', $filterModel);
    html_host_filter(get_request_var('host_id'));
    print $filterTemplate->renderBlock('actions', $filterModel);
    html_site_filter($site);
    html_location_filter(get_request_var('location'), '', $locationWhere);
    print $filterTemplate->renderBlock('options', $filterModel);
    html_end_box();

    /* create filter for sql */
    $sql_where  = '';
    if (!isempty_request_var('rfilter')) {
        $sql_where .= ' gtg.title_cache ' . db_qstr_rlike(get_request_var('rfilter'));
    }

    if (!isempty_request_var('site_id') && get_request_var('site_id') > 0) {
        $sql_where .= ($sql_where == '' ? '' : ' AND') . ' h.site_id=' . get_request_var('site_id');
    } elseif (isempty_request_var('site_id')) {
        $sql_where .= ($sql_where == '' ? '' : ' AND') . ' h.site_id=0';
    }

    if (!isempty_request_var('host_id') && get_request_var('host_id') > 0) {
        $sql_where .= ($sql_where == '' ? '' : ' AND') . ' gl.host_id=' . get_request_var('host_id');
    } elseif (isempty_request_var('host_id')) {
        $sql_where .= ($sql_where == '' ? '' : ' AND') . ' gl.host_id=0';
    }

    if (get_request_var('location') != '' && get_request_var('location') != '-1' && get_request_var('location') != '0') {
        $sql_where .= ($sql_where == '' ? '' : ' AND') . ' h.location = ' . db_qstr(get_request_var('location'));
    } elseif (get_request_var('location') == '0') {
        $sql_where .= ($sql_where == '' ? '' : ' AND') . ' h.location = ""';
    }

    if (!isempty_request_var('graph_template_id') && get_request_var('graph_template_id') != '-1' && get_request_var('graph_template_id') != '0') {
        $sql_where .= ($sql_where != '' ? ' AND ' : '') . ' (gl.graph_template_id IN (' . implode(',', array_map('intval', preg_split('/,/', (string) get_request_var('graph_template_id'), -1, PREG_SPLIT_NO_EMPTY))) . '))';
    } elseif (get_request_var('graph_template_id') == '0') {
        $sql_where .= ($sql_where != '' ? ' AND ' : '') . ' (gl.graph_template_id IN (0))';
    }

    $total_rows = 0;
    $limit      = ($rows * (get_request_var('page') - 1)) . ',' . $rows;

    $graphs = get_allowed_graphs($sql_where, 'gtg.title_cache', $limit, $total_rows);

    $nav = html_nav_bar('graph_view.php?action=list', MAX_DISPLAY_PAGES, get_request_var('page'), $rows, $total_rows, 5, __('Graphs'), 'page', 'main');

    print $nav;

    html_start_box('', '100%', '', '3', 'center', '');

    if (is_realm_allowed(10)) {
        $display_text = array(
            'title_cache' => array(
                'display' => __('Graph Name'),
                'align'   => 'left',
                'tip'     => __('The Title of this Graph.  Generally programmatically generated from the Graph Template definition or Suggested Naming rules.  The max length of the Title is controlled under Settings->Visual.')
            ),
            'local_graph_id' => array(
                'display' => __('Device'),
                'align'   => 'left',
                'tip'     => __('The device for this Graph.')
            ),
            'source' => array(
                'display' => __('Source Type'),
                'align'   => 'right',
                'tip'     => __('The underlying source that this Graph was based upon.')
            ),
            'name' => array(
                'display' => __('Source Name'),
                'align'   => 'left',
                'tip'     => __('The Graph Template or Data Query that this Graph was based upon.')
            ),
            'height' => array(
                'display' => __('Size'),
                'align'   => 'left',
                'tip'     => __('The size of this Graph when not in Preview mode.')
            )
        );
    } else {
        $display_text = array(
            'title_cache' => array(
                'display' => __('Graph Name'),
                'align'   => 'left',
                'tip'     => __('The Title of this Graph.  Generally programmatically generated from the Graph Template definition or Suggested Naming rules.  The max length of the Title is controlled under Settings->Visual.')
            ),
            'height' => array(
                'display' => __('Size'),
                'align'   => 'left',
                'tip'     => __('The size of this Graph when not in Preview mode.')
            )
        );
    }

    html_header_checkbox($display_text, false);

    $i = 0;
    if (cacti_sizeof($graphs)) {
        foreach ($graphs as $graph) {
            /* we're escaping strings here, so no need to escape them on form_selectable_cell */
            $template_details = get_graph_template_details($graph['local_graph_id']);

            if ($graph['graph_source'] == '0') { //Not Templated, customize graph source and template details.
                $template_details = api_plugin_hook_function('customize_template_details', $template_details);
                $graph = api_plugin_hook_function('customize_graph', $graph);
            }

            if (isset($template_details['graph_name'])) {
                $graph['name'] = $template_details['graph_name'];
            }

            if (isset($template_details['graph_description'])) {
                $graph['description'] = $template_details['graph_description'];
            }

            form_alternate_row('line' . $graph['local_graph_id'], true);
            form_selectable_cell(filter_value($graph['title_cache'], get_request_var('rfilter'), 'graph.php?local_graph_id=' . $graph['local_graph_id'] . '&rra_id=0'), $graph['local_graph_id']);
            if (is_realm_allowed(10)) {
                form_selectable_ecell($graph['description'], $graph['local_graph_id']);
                form_selectable_cell(filter_value($context->sources[$template_details['source']], get_request_var('rfilter')), $graph['local_graph_id'], '', 'right');
                form_selectable_cell(filter_value($template_details['name'], get_request_var('rfilter'), $template_details['url']), $graph['local_graph_id'], '', 'left');
            }
            form_selectable_ecell($graph['height'] . 'x' . $graph['width'], $graph['local_graph_id']);
            form_checkbox_cell($graph['title_cache'], $graph['local_graph_id']);
            form_end_row();
        }
    }

    html_end_box(false);

    if (cacti_sizeof($graphs)) {
        print $nav;
    }

    form_end();

    print $twig->render('graphing/view_report_selection.html.twig', [
        'reports' => $reports, 'timespans' => $context->timespans, 'alignments' => $context->alignments,
        'timespan' => $reports ? read_user_setting('default_timespan') : null,
        'alignment' => $reports ? REPORTS_ALIGN_CENTER : null,
        'labels' => ['view' => __('View'), 'viewGraphs' => __('View Graphs'),
            'prompt' => __('Select the Report to add the selected Graphs to.'), 'report' => __('Report Name'),
            'timespan' => __('Timespan'), 'align' => __('Align')],
    ]);
    ?>
	<script type='text/javascript' <?php print CactiSecureHeaders::getNonceAttribute();?>>
	var refreshMSeconds=999999999;
	var graph_list_array = <?php print json_encode(array_values(array_filter(array_map('intval', explode(',', get_request_var('graph_list'))))));?>;

	function clearFilter() {
		strURL = 'graph_view.php?action=list&header=false&clear=1';
		loadPageNoHeader(strURL);
	}

	function applyFilter() {
		strURL = 'graph_view.php?action=list&header=false&page=1';
		strURL += '&site_id=' + $('#site_id').val();
		strURL += '&host_id=' + $('#host_id').val();
		strURL += '&location=' + $('#location').val();
		strURL += '&rows=' + $('#rows').val();
		strURL += '&graph_template_id=' + $('#graph_template_id').val();
		strURL += '&rfilter=' + base64_encode($('#rfilter').val());
		strURL += url_graph('');
		loadPageNoHeader(strURL);
	}

	function initializeChecks() {
		for (var i = 0; i < graph_list_array.length; i++) {
			$('#line'+graph_list_array[i]).addClass('selected');
			$('#chk_'+graph_list_array[i]).prop('checked', true);
			$('#chk_'+graph_list_array[i]).parent().addClass('selected');
		}
	}

	function viewGraphs() {
		graphList = $('#graph_list').val();
		$('input[id^=chk_]').each(function(data) {
			graphID = $(this).attr('id').replace('chk_','');
			if ($(this).is(':checked')) {
				graphList += (graphList.length > 0 ? ',':'') + graphID;
			}
		});
		$('#graph_list').val(graphList);

		strURL = urlPath+'graph_view.php?action=preview';
		$('#chk').find('select, input').each(function() {
			switch($(this).attr('id')) {
				case 'rfilter':
					strURL += '&' + $(this).attr('id') + '=' + base64_encode($(this).val());
					break;
				case 'graph_template_id':
				case 'host_id':
				case 'graph_add':
				case 'graph_remove':
				case 'graph_list':
				case 'style':
				case 'csrf_magic':
					strURL += '&' + $(this).attr('id') + '=' + $(this).val();
					break;
				default:
					break;
			}
		});

		strURL += '&reset=true&header=false';

		loadPageNoHeader(strURL);

		$('#breadcrumbs').empty().html('<li><a href="graph_view.php?action=preview"><?php print __('Preview Mode');?></a></li>');
		$('#listview').removeClass('selected');
		$('#preview').addClass('selected');
	}

	function url_graph(strNavURL) {
		if ($('#action').val() == 'list') {
			var strURL = '';
			var strAdd = '';
			var strDel = '';
			$('input[id^=chk_]').each(function(data) {
				graphID = $(this).attr('id').replace('chk_','');
				if ($(this).is(':checked')) {
					strAdd += (strAdd.length > 0 ? ',':'') + graphID;
				} else if (graphChecked(graphID)) {
					strDel += (strDel.length > 0 ? ',':'') + graphID;
				}
			});

			var graphList = <?php print json_encode(get_request_var('graph_list'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
			strURL = '&demon=1&graph_list=' + encodeURIComponent(graphList) + '&graph_add=' + strAdd + '&graph_remove=' + strDel;

			return strNavURL + strURL;
		} else {
			return strNavURL;
		}
	}

	function graphChecked(graph_id) {
		for(var i = 0; i < graph_list_array.length; i++) {
			if (graph_list_array[i] == graph_id) {
				return true;
			}
		}

		return false;
	}

	function addReport() {
		$('#addGraphs').dialog({
			title: '<?php print __('Add Selected Graphs to Report');?>',
			minHeight: 80,
			minWidth: 400,
			modal: true,
			resizable: false,
			draggable: false,
			buttons: [
				{
					text: '<?php print __('Cancel');?>',
					click: function() {
						$(this).dialog('close');
					}
				},
				{
					text: '<?php print __('Ok');?>',
					click: function() {
						graphList = $('#graph_list').val();
						$('input[id^=chk_]').each(function(data) {
							graphID = $(this).attr('id').replace('chk_','');
							if ($(this).is(':checked')) {
								graphList += (graphList.length > 0 ? ',':'') + graphID;
							}
						});
						$('#graph_list').val(graphList);

						$(this).dialog('close');

						strURL = 'graph_view.php?action=ajax_reports' +
							'&header=false' +
							'&report_id='   + $('#report_id').val()   +
							'&timespan='    + $('#timespan').val()    +
							'&align='       + $('#align').val()       +
							'&graph_list='  + $('#graph_list').val();

						loadPageUsingPost(strURL);
					}
				}
			],
			open: function() {
				$('.ui-dialog').css('z-index', 99);
				$('.ui-widget-overlay').css('z-index', 98);
			},
			close: function() {
				$('[title]').each(function() {
					if ($(this).tooltip('instance')) {
						$(this).tooltip('close');
					}
				});
			}
		});
	}

	$(function() {
		pageAction = 'list';

		initializeChecks();

		$('#site_id, #rows, #location, #host_id').on('change', function() {
			applyFilter();
		});

		$('#addreport').on('click', function() {
			addReport();
		});

		$('#clear').on('click', function() {
			clearFilter();
		});

		$('#view, #viewgr').on('click', function() {
			viewGraphs();
		});

		<?php html_graph_template_multiselect();?>
	});
	</script>
	<?php

    bottom_footer();
}
