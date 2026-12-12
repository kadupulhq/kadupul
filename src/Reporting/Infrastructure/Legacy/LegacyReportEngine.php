<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Reporting\Infrastructure\Legacy;

use Kadupul\Platform\Contract\BrowserWorkerMode;
use Kadupul\Platform\Contract\BrowserWorkerRunner;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Reporting\Application\Port\ReportEngine;
use Kadupul\Reporting\Domain\ReportScope;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\HttpFoundation\RequestStack;

/** Runs lib/reports.php in bin/legacy-report-{admin,user}.php as the signed-in user. */
#[AsAlias(ReportEngine::class)]
final readonly class LegacyReportEngine implements ReportEngine
{
    public function __construct(private BrowserWorkerRunner $runner, private LegacyConfiguration $configuration, private RequestStack $requests) {}

    #[\Override]
    public function preview(ReportScope $scope, int $actorId, int $reportId): string
    {
        $html = $this->run($scope, $actorId, 'preview', [$reportId])['html'] ?? null;
        return is_string($html) ? $html : throw new \RuntimeException('The report preview is unavailable.');
    }

    #[\Override]
    public function events(ReportScope $scope, int $actorId, int $reportId): array
    {
        $events = $this->run($scope, $actorId, 'events', [$reportId])['events'] ?? null;
        if (!is_array($events) || !array_is_list($events) || array_any($events, static fn(mixed $event): bool => !is_string($event))) {
            throw new \RuntimeException('The report schedule is unavailable.');
        }
        /** @var list<string> $events */
        return $events;
    }

    #[\Override]
    public function send(ReportScope $scope, int $actorId, array $reportIds): array
    {
        // Sending mails reports, so it runs only as a confirmed POST.
        $results = $this->run($scope, $actorId, 'send', $reportIds, mode: BrowserWorkerMode::Mutation)['results'] ?? null;
        $checked = [];
        foreach (is_array($results) ? $results : [] as $result) {
            if (!is_array($result) || !is_int($result['report'] ?? null) || !is_bool($result['sent'] ?? null) || !is_string($result['message'] ?? null)) {
                throw new \RuntimeException('The report send outcome is uncertain.');
            }
            $checked[] = ['report' => $result['report'], 'sent' => $result['sent'], 'message' => $result['message']];
        }
        if (array_column($checked, 'report') !== $reportIds) {
            throw new \RuntimeException('The report send outcome is uncertain.');
        }
        return $checked;
    }

    #[\Override]
    public function hiddenItemFields(ReportScope $scope, int $actorId, int $reportId): array
    {
        $items = $this->run($scope, $actorId, 'hidden', [$reportId])['items'] ?? null;
        if (!is_array($items)) {
            throw new \RuntimeException('The item permissions are unavailable.');
        }
        $checked = [];
        foreach ($items as $item => $fields) {
            if (!is_int($item) || $item < 1 || !is_array($fields) || !array_is_list($fields)
                || array_any($fields, static fn(mixed $field): bool => !in_array($field, ['tree_id', 'branch_id', 'host_id', 'graph_template_id', 'local_graph_id'], true))) {
                throw new \RuntimeException('The item permissions are unavailable.');
            }
            /** @var list<'tree_id'|'branch_id'|'host_id'|'graph_template_id'|'local_graph_id'> $fields */
            $checked[$item] = $fields;
        }
        return $checked;
    }

    #[\Override]
    public function itemChoices(ReportScope $scope, int $actorId, int $treeId, array $selected): array
    {
        $result = $this->run($scope, $actorId, 'choices', [], filters: ['tree_id' => $treeId] + $selected);
        $labels = is_array($result['labels'] ?? null) ? $result['labels'] : [];
        return [
            'tree_id' => is_int($result['tree_id'] ?? null) ? $result['tree_id'] : 0,
            'trees' => self::pairs($result['trees'] ?? null),
            'branches' => self::pairs($result['branches'] ?? null),
            'sites' => self::pairs($result['sites'] ?? null),
            'device_templates' => self::pairs($result['device_templates'] ?? null),
            'labels' => [
                'host_id' => is_string($labels['host_id'] ?? null) ? $labels['host_id'] : '',
                'graph_template_id' => is_string($labels['graph_template_id'] ?? null) ? $labels['graph_template_id'] : '',
                'local_graph_id' => is_string($labels['local_graph_id'] ?? null) ? $labels['local_graph_id'] : '',
            ],
        ];
    }

    #[\Override]
    public function rejectedItemFields(ReportScope $scope, int $actorId, array $ids): array
    {
        $rejected = $this->run($scope, $actorId, 'check', [], filters: $ids)['rejected'] ?? null;
        $checked = [];
        foreach (is_array($rejected) && array_is_list($rejected) ? $rejected : [null] as $field) {
            if (!is_string($field) || !array_key_exists($field, $ids)) {
                throw new \RuntimeException('The permission check is unavailable.');
            }
            $checked[] = $field;
        }
        return $checked;
    }

    #[\Override]
    public function options(ReportScope $scope, int $actorId, string $kind, string $term, array $filters): array
    {
        $options = $this->run($scope, $actorId, 'options', [], $kind, $term, $filters)['options'] ?? null;
        $checked = [];
        foreach (is_array($options) ? $options : [] as $option) {
            if (!is_array($option) || !is_int($option['id'] ?? null) || !is_string($option['label'] ?? null)) {
                throw new \RuntimeException('The choice list is unavailable.');
            }
            $checked[] = ['id' => $option['id'], 'label' => $option['label']];
        }
        return $checked;
    }

    /**
     * @param list<int> $reports
     * @param array<string, int> $filters
     * @return array<string, mixed>
     */
    private function run(ReportScope $scope, int $actorId, string $operation, array $reports, string $kind = '', string $term = '', array $filters = [], BrowserWorkerMode $mode = BrowserWorkerMode::Read): array
    {
        $path = $this->configuration->values()['url_path'] ?? '/';
        if (!is_string($path) || !str_starts_with($path, '/') || str_starts_with($path, '//') || preg_match('/[\x00-\x20\\\\?#]/', $path) === 1) {
            throw new \RuntimeException('Invalid installation path.');
        }
        $entry = ['page_path' => rtrim($path, '/') . '/' . $scope->legacyScript(), 'operation' => $operation, 'reports' => $reports, 'kind' => $kind, 'term' => $term, 'filters' => $filters];
        $script = $scope === ReportScope::Admin ? 'legacy-report-admin.php' : 'legacy-report-user.php';
        // The item save re-reads its permission-filtered choices and checks
        // the submitted ids while handling its POST. The runner admits only a
        // POST in mutation mode, so the read-only operations run in the mode
        // that matches the request; they write nothing in either.
        if ($mode === BrowserWorkerMode::Read && $this->requests->getCurrentRequest()?->isMethod('POST') === true) {
            $mode = BrowserWorkerMode::Mutation;
        }
        return $this->runner->run($script, $entry, $actorId, $operation === 'send' ? 300 : 60, false, $mode);
    }

    /** @return array<int, string> */
    private static function pairs(mixed $pairs): array
    {
        $checked = [];
        foreach (is_array($pairs) ? $pairs : [] as $id => $name) {
            if (is_int($id) && is_string($name)) {
                $checked[$id] = $name;
            }
        }
        return $checked;
    }
}
