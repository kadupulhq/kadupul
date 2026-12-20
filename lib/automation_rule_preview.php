<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2004-2026 The Cacti Group
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-2.0-or-later
 */

use Kadupul\Automation\Domain\RuleCriteriaKind;
use Kadupul\Automation\Domain\RulePreviewFilters;

/** Read-only projections of the same rule predicates and replacement algorithm that the poller runs. */
function automation_rule_preview(string $family, int $id, string $panel, RulePreviewFilters $options): ?array
{
    if ($options->rows === -1) {
        $rows = (int) read_config_option('num_rows_table');
        $options = RulePreviewFilters::from(['rows' => $rows >= 1 && $rows <= 5000 ? $rows : 25] + $options->query());
    }
    if ($family === 'graph') {
        $rule = db_fetch_row_prepared('SELECT id, snmp_query_id, graph_type_id FROM automation_graph_rules WHERE id = ?', [$id]);
    } else {
        $rule = db_fetch_row_prepared('SELECT id, leaf_type FROM automation_tree_rules WHERE id = ?', [$id]);
    }
    if (!$rule) {
        return null;
    }
    if ($panel === 'graphs') {
        return ['per_page' => $options->rows] + automation_rule_preview_query_objects($rule, $options);
    }
    $graph = $family === 'tree' && (int) $rule['leaf_type'] === TREE_ITEM_TYPE_GRAPH;
    $tree = $panel === 'trees';
    $columns = $graph && !$tree ? [
        'description' => 'Device Description', 'hostname' => 'Hostname', 'host_template_name' => 'Device Template Name', 'status' => 'Status',
        'title_cache' => 'Graph Title', 'local_graph_id' => 'Graph ID', 'name' => 'Graph Template Name',
    ] : ['description' => 'Description', 'hostname' => 'Hostname', 'host_template_name' => 'Device Template Name', 'status' => 'Status'];
    $select = 'SELECT h.id AS id, h.description, h.hostname, ht.name AS host_template_name, h.status, h.disabled';
    $from = ' FROM host AS h LEFT JOIN host_template AS ht ON ht.id=h.host_template_id';
    $where = $graph && !$tree ? [] : ["h.deleted=''"];
    if ($graph) {
        $from = ' FROM graph_local AS gl INNER JOIN graph_templates_graph AS gtg ON gtg.local_graph_id=gl.id LEFT JOIN graph_templates AS gt ON gt.id=gl.graph_template_id LEFT JOIN host AS h ON h.id=gl.host_id LEFT JOIN host_template AS ht ON ht.id=h.host_template_id';
        $select .= ', gtg.title_cache, gtg.local_graph_id, gt.name';
    }
    $type = $family === 'graph' ? AUTOMATION_RULE_TYPE_GRAPH_MATCH : AUTOMATION_RULE_TYPE_TREE_MATCH;
    $where[] = '(' . build_matching_objects_filter($id, $type) . ')';
    $params = [];
    if ($options->filter !== '') {
        $search = $graph && !$tree ? ['h.hostname', 'h.description', 'gt.name', 'gtg.title_cache'] : ['h.hostname', 'h.description', 'ht.name'];
        $where[] = '(' . implode(' LIKE ? OR ', $search) . ' LIKE ?)';
        $params = array_fill(0, count($search), '%' . $options->filter . '%');
    }
    if ($graph && !$tree) {
        foreach (['gl.host_id' => $options->host_id, 'gtg.graph_template_id' => $options->template_id] as $column => $value) {
            if ($value !== -1) {
                $where[] = $column . '=?';
                $params[] = $value;
            }
        }
    } else {
        if ($options->host_template_id !== -1) {
            $where[] = 'h.host_template_id=?';
            $params[] = $options->host_template_id;
        }
        $status = match ($options->host_status) {
            -1 => null, -2 => "h.disabled='on'", -3 => "h.disabled=''", -4 => "(h.status!=3 OR h.disabled='on')",
            default => "h.status=? AND h.disabled=''",
        };
        if ($status !== null) {
            $where[] = $status;
        }
        if ($options->host_status >= 0) {
            $params[] = $options->host_status;
        }
    }
    $item = null;
    if ($tree) {
        $item = db_fetch_row_prepared('SELECT field, search_pattern, replace_pattern FROM automation_tree_rule_items WHERE rule_id=? AND id=?', [$id, $options->item]);
        if (!$item || !RuleCriteriaKind::TreeCreation->permitsField($item['field']) || $item['field'] === '' || $item['field'] === '0') {
            return null;
        }
        $tables = ['h' => 'host', 'ht' => 'host_template'];
        if ($graph) {
            $tables += ['gl' => 'graph_local', 'gt' => 'graph_templates', 'gtg' => 'graph_templates_graph'];
        }
        // Qualify the stored field against the same tables as the editor, including old rows.
        $parts = explode('.', $item['field']);
        if (count($parts) !== 2 || !isset($tables[$parts[0]]) || !preg_match('/^[a-zA-Z0-9_]+$/D', $parts[1]) || !db_column_exists($tables[$parts[0]], $parts[1])) {
            return ['columns' => [], 'rows' => [], 'total' => 0, 'choices' => [], 'links' => [], 'per_page' => $options->rows];
        }
        $select .= ', ' . automation_quote_field_identifier($item['field']) . ' AS source';
        $columns += ['source' => $item['field'], 'branch' => 'Resulting Branch'];
    } elseif (!$graph) {
        $select .= ', (SELECT COUNT(*) FROM graph_local g WHERE g.host_id=h.id) AS graphs, (SELECT COUNT(*) FROM data_local d WHERE d.host_id=h.id) AS data_sources';
        $columns += ['id' => 'ID', 'graphs' => 'Graphs', 'data_sources' => 'Data Sources'];
    }
    $from .= ' WHERE ' . implode(' AND ', $where);
    $sorts = ['description' => 'h.description', 'hostname' => 'INET_ATON(h.hostname)', 'host_template_name' => 'ht.name', 'status' => 'h.status', 'id' => 'h.id'];
    if ($graph) {
        $sorts += ['local_graph_id' => 'gtg.local_graph_id', 'title_cache' => 'gtg.title_cache', 'name' => 'gt.name'];
    }
    $order = $sorts[$options->sort_column] ?? $sorts['description'];
    $total = (int) db_fetch_cell_prepared('SELECT COUNT(*)' . $from, $params);
    $rows = db_fetch_assoc_prepared($select . $from . ' ORDER BY ' . $order . ' ' . $options->sort_direction . ', h.id' . ($graph ? ', gtg.local_graph_id' : '') . automation_rule_preview_limit($options), $params);
    foreach ($rows as &$row) {
        $row['status'] = automation_rule_preview_status($row);
        if ($item !== null) {
            $row['branch'] = implode(' / ', automation_string_replace($item['search_pattern'], $item['replace_pattern'], $row['source']));
        }
    }
    unset($row);
    $page = automation_rule_preview_rows($columns, $rows, $total);
    if ($graph && !$tree) {
        $unused = -1;
        $page['choices'] = [
            'host_id' => array_column(get_allowed_devices(), 'description', 'id'),
            'template_id' => array_column(get_allowed_graph_templates('', 'name', '', $unused), 'name', 'id'),
        ];
    } else {
        $page['choices'] = ['host_template_id' => array_column(db_fetch_assoc('SELECT id, name FROM host_template ORDER BY name'), 'name', 'id')];
    }
    return ['per_page' => $options->rows] + $page;
}

function automation_rule_preview_limit(RulePreviewFilters $options): string
{
    return ' LIMIT ' . $options->rows . ' OFFSET ' . (($options->page - 1) * $options->rows);
}

function automation_rule_preview_status(array $row): string
{
    return $row['disabled'] === 'on' ? __('Disabled') : (automation_host_status_options()[(int) $row['status']] ?? __('Unknown'));
}

function automation_rule_preview_rows(array $columns, array $rows, int $total): array
{
    $values = [];
    $links = [];
    foreach ($rows as $row) {
        $record = [];
        foreach ($columns as $field => $label) {
            $record[] = (string) ($row[$field] ?? '');
        }
        $values[] = $record;
        $links[] = [
            'device' => isset($columns['description']) ? (int) ($row['id'] ?? 0) : 0,
            'graph' => isset($columns['title_cache']) && isset($columns['local_graph_id']) ? (int) ($row['local_graph_id'] ?? 0) : 0,
        ];
    }
    return ['columns' => array_values($columns), 'rows' => $values, 'links' => $links, 'total' => $total, 'choices' => []];
}

function automation_rule_preview_query_objects(array $rule, RulePreviewFilters $options): array
{
    $xml = get_data_query_array($rule['snmp_query_id']);
    $columns = ['automation_host' => 'Hostname', 'status' => 'Device Status', 'created' => 'Exists'];
    $fields = array_column(get_field_names($rule['snmp_query_id']), 'field_name');
    foreach ($xml['fields'] ?? [] as $name => $field) {
        if (in_array($field['direction'] ?? '', ['input', 'input-output'], true) && in_array($name, $fields, true)) {
            $columns += [$name => (string) $field['name']];
        }
    }
    $items = db_fetch_assoc_prepared('SELECT * FROM automation_graph_rule_items WHERE rule_id=? ORDER BY sequence, id', [$rule['id']]);
    foreach ($items as $item) {
        if ($item['field'] !== '' && !in_array($item['field'], $fields, true)) {
            return automation_rule_preview_rows($columns, [], 0);
        }
    }
    if (!$xml || !$fields) {
        return automation_rule_preview_rows($columns, [], 0);
    }
    $predicate = build_rule_item_filter($items, ' a.');
    $sql = 'SELECT * FROM (' . build_data_query_sql($rule) . ') AS a' . ($predicate !== '' ? ' WHERE (' . $predicate . ')' : '') . build_graph_object_sql_having($rule, $options->filter);
    $total = (int) db_fetch_cell('SELECT COUNT(*) FROM (' . $sql . ') AS matched');
    $sort = isset($xml['index_order_type']) ? build_sort_order($xml['index_order_type'], 'automation_host') : 'ORDER BY automation_host, snmp_index';
    $rows = db_fetch_assoc($sql . ' ' . $sort . automation_rule_preview_limit($options));
    $created = get_created_graphs($rule);
    foreach ($rows as &$row) {
        $row['created'] = isset($created[$row['host_id']][$row['snmp_index']]) ? __('Yes') : __('No');
        $row['status'] = automation_rule_preview_status($row);
    }
    unset($row);
    return automation_rule_preview_rows($columns, $rows, $total);
}
