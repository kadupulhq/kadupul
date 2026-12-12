<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Reporting\Infrastructure\Legacy;

/**
 * Called only by bin/legacy-report-admin.php and bin/legacy-report-user.php
 * after include/auth.php has resumed and authorized the actor's session for
 * the report page. Every report is rechecked with cacti_authorize_resource(),
 * as lib/html_reports.php did, and the choice lists come from the same
 * permission-filtered get_allowed_*() helpers.
 */
final class ReportWorkerRuntime
{
    public const array OPERATIONS = ['preview', 'events', 'send', 'choices', 'options', 'check', 'hidden'];
    public const array OPTION_KINDS = ['hosts', 'graph-templates', 'graphs', 'branches'];
    public const array FILTERS = ['site_id', 'host_id', 'host_template_id', 'graph_template_id', 'tree_id', 'branch_id', 'local_graph_id'];

    /**
     * True when the command keys and values have the shapes run() accepts.
     *
     * @param array<mixed> $command
     * @phpstan-assert-if-true array{operation: string, reports: list<int>, kind: string, term: string, filters: array<string, int>} $command
     */
    public static function valid(array $command): bool
    {
        $operation = $command['operation'] ?? null;
        $reports = $command['reports'] ?? null;
        $filters = $command['filters'] ?? null;
        if (!in_array($operation, self::OPERATIONS, true) || !is_array($reports) || !array_is_list($reports) || count($reports) > 1000
            || array_any($reports, static fn(mixed $id): bool => !is_int($id) || $id < 1)
            || !in_array($command['kind'] ?? null, ['', ...self::OPTION_KINDS], true)
            || !is_string($command['term'] ?? null) || strlen($command['term']) > 255
            || !is_array($filters) || array_diff(array_keys($filters), self::FILTERS) !== []
            || array_any($filters, static fn(mixed $value): bool => !is_int($value) || $value < -1)) {
            return false;
        }
        return match ($operation) {
            'preview', 'events', 'hidden' => count($reports) === 1 && $filters === [],
            'send' => $reports !== [],
            'choices' => $reports === [] && array_diff(array_keys($filters), ['tree_id', 'host_id', 'graph_template_id', 'local_graph_id']) === [],
            'options' => $reports === [] && $command['kind'] !== '' && !isset($filters['branch_id']),
            'check' => $reports === [],
        };
    }

    /**
     * @param array{operation: string, reports: list<int>, kind: string, term: string, filters: array<string, int>} $command
     * @return array<string, mixed>
     */
    public function run(array $command, int $actorId): array
    {
        return match ($command['operation']) {
            'preview' => $this->preview($command['reports'][0], $actorId),
            'events' => $this->events($command['reports'][0], $actorId),
            'send' => ['results' => array_map(fn(int $id): array => $this->send($id, $actorId), $command['reports'])],
            'choices' => $this->choices($command['filters'], $actorId),
            'check' => ['rejected' => $this->check($command['filters'], $actorId)],
            'hidden' => $this->hidden($command['reports'][0], $actorId),
            default => ['options' => $this->options($command['kind'], $command['term'], $command['filters'])],
        };
    }

    /** @return array<string, mixed> */
    private function preview(int $reportId, int $actorId): array
    {
        if (!$this->allowed($reportId, $actorId)) {
            return ['outcome' => 'denied'];
        }
        $level = ob_get_level();
        ob_start();
        try {
            $html = reports_generate_html($reportId, self::REPORTS_OUTPUT_STDOUT);
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
        return ['html' => is_string($html) ? $html : ''];
    }

    /** @return array<string, mixed> */
    private function events(int $reportId, int $actorId): array
    {
        if (!$this->allowed($reportId, $actorId)) {
            return ['outcome' => 'denied'];
        }
        $report = db_fetch_row_prepared('SELECT intrvl, `count`, `offset`, mailtime FROM reports WHERE id = ?', [$reportId]);
        $int = static fn(string $key): int => is_array($report) && is_numeric($report[$key] ?? null) ? (int) $report[$key] : 0;
        $interval = self::number(read_config_option('poller_interval'));
        $interval = $interval > 0 ? $interval : 300;
        // The Events tab started from the stored time rounded to the minute and then to the polling interval.
        $start = strtotime(date('Y-m-d H:i:00', $int('mailtime')));
        $next = intdiv($start === false ? time() : $start, $interval) * $interval;
        $format = reports_date_time_format();
        $format = (is_string($format) ? $format : 'Y-m-d H:i:s') . ' - l';
        $events = [];
        for ($i = 0; $i < 14; $i++) {
            $next = self::number(reports_interval_start($int('intrvl'), $int('count'), $int('offset'), $next));
            $events[] = date($format, $next);
        }
        return ['events' => $events];
    }

    /** @return array{report: int, sent: bool, message: string} */
    private function send(int $reportId, int $actorId): array
    {
        if (!$this->allowed($reportId, $actorId)) {
            return ['report' => $reportId, 'sent' => false, 'message' => 'denied'];
        }
        $owner = db_fetch_cell_prepared('SELECT user_id FROM reports WHERE id = ?', [$reportId]);
        // reports_send() sends only the actor's own reports and ignores the rest.
        if (self::number($owner) !== $actorId) {
            return ['report' => $reportId, 'sent' => false, 'message' => 'not-owner'];
        }
        self::forgetMessage();
        // generate_report() raises a mail failure only for a request naming the report, as Send Report's did.
        set_request_var('id', (string) $reportId);
        $level = ob_get_level();
        ob_start();
        try {
            reports_send($reportId);
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
        $messages = $_SESSION['sess_messages'] ?? null;
        $raised = is_array($messages) ? ($messages['report_message'] ?? null) : null;
        self::forgetMessage();
        // generate_report() raises an info message only after the mail was accepted.
        $message = is_array($raised) && is_string($raised['message'] ?? null) ? html_entity_decode($raised['message'], ENT_QUOTES | ENT_HTML5, 'UTF-8') : '';
        $sent = is_array($raised) && self::number($raised['level'] ?? self::MESSAGE_LEVEL_ERROR) !== self::MESSAGE_LEVEL_ERROR && $message !== '';
        return ['report' => $reportId, 'sent' => $sent, 'message' => $message];
    }

    /**
     * @param array<string, int> $selected
     * @return array<string, mixed>
     */
    private function choices(array $selected, int $actorId): array
    {
        $trees = self::pairs(get_allowed_trees(), 'id', 'name');
        $treeId = $selected['tree_id'] ?? 0;
        // reports_item_edit() fell back to the first allowed tree.
        if ($treeId <= 0 && $trees !== []) {
            $treeId = array_key_first($trees);
        }
        // Only an allowed tree lists its branches; get_allowed_branches() filters them again.
        $branches = isset($trees[$treeId]) ? self::pairs(get_allowed_branches('gt.id=' . $treeId), 'id', 'name') : [];
        $labels = [];
        $allowed = [
            'host_id' => static fn(int $id): bool => is_device_allowed($id, $actorId),
            'graph_template_id' => static fn(int $id): bool => is_graph_template_allowed($id, $actorId),
            'local_graph_id' => static fn(int $id): bool => is_graph_allowed($id, $actorId),
        ];
        foreach (['host_id' => 'SELECT description FROM host WHERE id = ?', 'graph_template_id' => 'SELECT name FROM graph_templates WHERE id = ?', 'local_graph_id' => 'SELECT title_cache FROM graph_templates_graph WHERE local_graph_id = ?'] as $key => $sql) {
            $id = $selected[$key] ?? 0;
            if ($id === -1 && $key !== 'local_graph_id') {
                $labels[$key] = 'Any';
            } elseif ($id <= 0) {
                $labels[$key] = 'None';
            } elseif (!$allowed[$key]($id)) {
                // A stored object the actor may not see keeps its id and nothing else.
                $labels[$key] = '#' . $id;
            } else {
                $label = db_fetch_cell_prepared($sql, [$id]);
                $labels[$key] = is_scalar($label) ? (string) $label : '';
            }
        }
        return ['tree_id' => $treeId, 'trees' => $trees, 'branches' => $branches, 'sites' => self::sites(), 'device_templates' => self::deviceTemplates(), 'labels' => $labels];
    }

    /**
     * The submitted item fields the actor may not choose: the same sets the
     * pickers offer. -1 (Any) and 0 (None) are always accepted.
     *
     * @param array<string, int> $ids
     * @return list<string>
     */
    private function check(array $ids, int $actorId): array
    {
        $trees = self::pairs(get_allowed_trees(), 'id', 'name');
        $rejected = [];
        foreach ($ids as $field => $id) {
            if ($id <= 0) {
                continue;
            }
            $allowed = match ($field) {
                'tree_id' => isset($trees[$id]),
                'branch_id' => isset($trees[$ids['tree_id'] ?? 0]) && isset(self::pairs(get_allowed_branches('gt.id=' . ($ids['tree_id'] ?? 0)), 'id', 'name')[$id]),
                'site_id' => isset(self::sites()[$id]),
                'host_template_id' => isset(self::deviceTemplates()[$id]),
                'host_id' => is_device_allowed($id, $actorId),
                'graph_template_id' => is_graph_template_allowed($id, $actorId),
                default => is_graph_allowed($id, $actorId),
            };
            if (!$allowed) {
                $rejected[] = $field;
            }
        }
        return $rejected;
    }

    /**
     * For every item of the report, the stored ids the actor may no longer
     * see, judged as check() judges a new choice. Sites and device templates
     * are not permission-controlled, so they are never hidden.
     *
     * @return array<string, mixed>
     */
    private function hidden(int $reportId, int $actorId): array
    {
        if (!$this->allowed($reportId, $actorId)) {
            return ['outcome' => 'denied'];
        }
        $trees = self::pairs(get_allowed_trees(), 'id', 'name');
        $branches = [];
        $hidden = [];
        $rows = db_fetch_assoc_prepared('SELECT id, tree_id, branch_id, host_id, graph_template_id, local_graph_id FROM reports_items WHERE report_id = ?', [$reportId]);
        foreach (is_array($rows) ? $rows : [] as $row) {
            $id = static fn(string $key): int => is_array($row) && is_numeric($row[$key] ?? null) ? (int) $row[$key] : 0;
            $tree = $id('tree_id');
            $fields = [];
            if ($tree > 0 && !isset($trees[$tree])) {
                $fields[] = 'tree_id';
            }
            if ($id('branch_id') > 0) {
                $branches[$tree] ??= isset($trees[$tree]) ? self::pairs(get_allowed_branches('gt.id=' . $tree), 'id', 'name') : [];
                if (!isset($branches[$tree][$id('branch_id')])) {
                    $fields[] = 'branch_id';
                }
            }
            if ($id('host_id') > 0 && !is_device_allowed($id('host_id'), $actorId)) {
                $fields[] = 'host_id';
            }
            if ($id('graph_template_id') > 0 && !is_graph_template_allowed($id('graph_template_id'), $actorId)) {
                $fields[] = 'graph_template_id';
            }
            if ($id('local_graph_id') > 0 && !is_graph_allowed($id('local_graph_id'), $actorId)) {
                $fields[] = 'local_graph_id';
            }
            $hidden[$id('id')] = $fields;
        }
        return ['items' => $hidden];
    }

    /** @return array<int, string> every site, as the legacy item form listed them */
    private static function sites(): array
    {
        return self::pairs(db_fetch_assoc('SELECT id, name FROM sites ORDER BY name'), 'id', 'name');
    }

    /** @return array<int, string> templates of enabled, undeleted devices, as the legacy item form listed them */
    private static function deviceTemplates(): array
    {
        return self::pairs(db_fetch_assoc("SELECT DISTINCT ht.id, ht.name FROM host_template AS ht INNER JOIN host AS h ON h.host_template_id = ht.id WHERE h.deleted = '' AND h.disabled = '' ORDER BY ht.name"), 'id', 'name');
    }

    /**
     * @param array<string, int> $filters
     * @return list<array{id: int, label: string}>
     */
    private function options(string $kind, string $term, array $filters): array
    {
        if ($kind === 'branches') {
            $tree = $filters['tree_id'] ?? 0;
            // Without a tree, every allowed tree's branches. get_allowed_branches('')
            // builds invalid SQL under per-device permissions, so name all trees.
            $branches = self::pairs(get_allowed_branches($tree > 0 ? 'gt.id=' . $tree : 'gt.id > 0'), 'id', 'name');
            return array_map(static fn(int $id, string $name): array => ['id' => $id, 'label' => $name], array_keys($branches), $branches);
        }
        // The legacy AJAX actions: every filter is an integer, and only positive ones narrow the list.
        $columns = match ($kind) {
            'hosts' => ['site_id' => 'h.site_id', 'host_template_id' => 'h.host_template_id'],
            'graphs' => ['site_id' => 'h.site_id', 'host_id' => 'gl.host_id', 'graph_template_id' => 'gl.graph_template_id', 'host_template_id' => 'h.host_template_id'],
            default => ['site_id' => 'h.site_id', 'host_id' => 'h.id', 'host_template_id' => 'h.host_template_id'],
        };
        $where = [];
        foreach ($columns as $filter => $column) {
            if (($filters[$filter] ?? 0) > 0) {
                $where[] = $column . ' = ' . $filters[$filter];
            }
        }
        set_request_var('term', $term);
        $level = ob_get_level();
        ob_start();
        try {
            match ($kind) {
                'hosts' => get_allowed_ajax_hosts(true, true, implode(' AND ', $where)),
                'graphs' => get_allowed_ajax_graphs(implode(' AND ', $where)),
                default => get_allowed_ajax_graph_templates(true, true, implode(' AND ', $where)),
            };
            $printed = (string) ob_get_contents();
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
        $rows = json_decode($printed, true);
        $options = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row) && is_numeric($row['id'] ?? null) && is_string($row['label'] ?? null)) {
                // The helpers HTML-escape labels for jQuery UI; the page escapes them itself.
                $options[] = ['id' => (int) $row['id'], 'label' => html_entity_decode($row['label'], ENT_QUOTES | ENT_HTML5, 'UTF-8')];
            }
        }
        return $options;
    }

    private function allowed(int $reportId, int $actorId): bool
    {
        return db_fetch_cell_prepared('SELECT id FROM reports WHERE id = ?', [$reportId]) !== false
            && cacti_authorize_resource($actorId, $reportId, 'reports');
    }

    /** REPORTS_OUTPUT_STDOUT and MESSAGE_LEVEL_ERROR in include/global_constants.php. */
    private const int REPORTS_OUTPUT_STDOUT = 1;
    private const int MESSAGE_LEVEL_ERROR = 3;

    private static function number(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private static function forgetMessage(): void
    {
        if (isset($_SESSION['sess_messages']) && is_array($_SESSION['sess_messages'])) {
            unset($_SESSION['sess_messages']['report_message']);
        }
    }

    /**
     * @param mixed $rows
     * @return array<int, string>
     */
    private static function pairs(mixed $rows, string $key, string $value): array
    {
        $pairs = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row) && is_numeric($row[$key] ?? null)) {
                $pairs[(int) $row[$key]] = is_scalar($row[$value] ?? null) ? (string) $row[$value] : '';
            }
        }
        return $pairs;
    }
}
