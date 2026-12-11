<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Reporting\Infrastructure\Symfony\Controller;

use Kadupul\Reporting\Application\Command\SaveReportItem;
use Kadupul\Reporting\Application\Port\ReportEngine;
use Kadupul\Reporting\Application\Port\ReportStore;
use Kadupul\Reporting\Domain\ReportChanged;
use Kadupul\Reporting\Domain\ReportChoices;
use Kadupul\Reporting\Domain\ReportScope;
use Kadupul\Reporting\Infrastructure\Symfony\Form\ReportItemType;
use Kadupul\Reporting\Infrastructure\Symfony\ReportGate;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/** A report's items: edit, move, remove, and the permission-filtered pickers. */
final readonly class ReportItemController
{
    #[Route('/reports/{scope}/{id}/items/new', name: 'reporting_report_item_create', requirements: ['scope' => 'admin|user', 'id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD', 'POST'])]
    #[Route('/reports/{scope}/{id}/items/{item}', name: 'reporting_report_item_edit', requirements: ['scope' => 'admin|user', 'id' => '[1-9][0-9]{0,9}', 'item' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD', 'POST'])]
    public function edit(ReportScope $scope, int $id, Request $request, ReportGate $gate, ReportStore $store, ReportEngine $engine, SaveReportItem $save, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator, ?int $item = null): Response
    {
        $actor = $gate->admit($scope);
        if ($actor instanceof Response) {
            return $actor;
        }
        $report = $gate->report($id);
        if ($report instanceof Response) {
            return $report;
        }
        $row = null;
        if ($item !== null) {
            $row = $store->item($id, $item);
            if ($row === null) {
                return $gate->refuse(404, 'Report item not found.');
            }
        }
        $initial = $row === null ? [
            'item_type' => ReportChoices::ITEM_GRAPH, 'tree_id' => 0, 'branch_id' => 0, 'tree_cascade' => false, 'graph_name_regexp' => '',
            'site_id' => -1, 'host_template_id' => -1, 'host_id' => -1, 'graph_template_id' => -1, 'local_graph_id' => 0,
            // A new item starts with the report's default alignment and font size.
            'timespan' => 7, 'align' => isset(ReportChoices::ALIGNMENTS[self::int($report, 'alignment')]) ? self::int($report, 'alignment') : 1, 'item_text' => '',
            'font_size' => in_array(self::int($report, 'font_size'), ReportChoices::FONT_SIZES, true) ? self::int($report, 'font_size') : 10, 'revision' => '',
        ] : self::initial($row);
        // A tree chosen on the page reloads it with that tree's branches.
        $query = $request->query->all();
        $chosenTree = null;
        if (isset($query['tree_id'])) {
            if (!is_string($query['tree_id']) || preg_match('/\A[0-9]{1,10}\z/', $query['tree_id']) !== 1) {
                return $gate->refuse(400, 'Invalid report selection.');
            }
            $chosenTree = (int) $query['tree_id'];
        }
        $stored = $initial;
        $tree = $chosenTree ?? $initial['tree_id'];
        try {
            $choices = $engine->itemChoices($scope, $actor->id, $tree, ['host_id' => $initial['host_id'], 'graph_template_id' => $initial['graph_template_id'], 'local_graph_id' => $initial['local_graph_id']]);
        } catch (\Throwable) {
            return $gate->refuse(502, 'Unable to load the report. Reload before retrying.');
        }
        // Only a tree the actor may see can be chosen; the stored one stays selectable below.
        if ($chosenTree !== null && $chosenTree !== $stored['tree_id'] && !isset($choices['trees'][$chosenTree])) {
            return $gate->refuse(400, 'Invalid report selection.');
        }
        $initial['tree_id'] = $choices['tree_id'];
        $keepBranch = $initial['tree_id'] === $stored['tree_id'] && $stored['branch_id'] > 0;
        if ($keepBranch && !isset($choices['branches'][$stored['branch_id']])) {
            $choices['branches'][$stored['branch_id']] = '#' . $stored['branch_id'];
        }
        if (!isset($choices['branches'][$initial['branch_id']])) {
            $initial['branch_id'] = 0;
        }
        // A stored choice the actor can no longer list stays selectable, so saving keeps it.
        if ($initial['site_id'] > 0 && !isset($choices['sites'][$initial['site_id']])) {
            $choices['sites'][$initial['site_id']] = '#' . $initial['site_id'];
        }
        if ($initial['host_template_id'] > 0 && !isset($choices['device_templates'][$initial['host_template_id']])) {
            $choices['device_templates'][$initial['host_template_id']] = '#' . $initial['host_template_id'];
        }
        if ($initial['tree_id'] > 0 && !isset($choices['trees'][$initial['tree_id']])) {
            $choices['trees'][$initial['tree_id']] = '#' . $initial['tree_id'];
        }
        $form = $forms->create(ReportItemType::class, $initial, [
            'trees' => $choices['trees'], 'branches' => $choices['branches'], 'sites' => $choices['sites'], 'device_templates' => $choices['device_templates'],
            // The chosen tree travels with the form, so its branches are the ones validated.
            'action' => $item === null
                ? $urls->generate('reporting_report_item_create', ['scope' => $scope->value, 'id' => $id] + ($chosenTree === null ? [] : ['tree_id' => $chosenTree]))
                : $urls->generate('reporting_report_item_edit', ['scope' => $scope->value, 'id' => $id, 'item' => $item] + ($chosenTree === null ? [] : ['tree_id' => $chosenTree])),
        ]);
        $form->handleRequest($request);
        if ($request->isMethod('POST') && !$form->isSubmitted()) {
            return $gate->refuse(400, 'The form was not submitted. Reload before retrying.');
        }
        $data = null;
        $rejected = [];
        if ($form->isSubmitted() && $form->isValid()) {
            /** @var array{item_type: int, tree_id: int, branch_id: int, tree_cascade: bool, graph_name_regexp: string, site_id: int, host_template_id: int, host_id: int, graph_template_id: int, local_graph_id: int, timespan: int, item_text: string, align: int, font_size: int, revision: string} $data */
            $data = $form->getData();
            // Every new id must be one the actor could pick; an unchanged stored id is kept as legacy kept it.
            $ids = [];
            foreach (['tree_id', 'branch_id', 'site_id', 'host_template_id', 'host_id', 'graph_template_id', 'local_graph_id'] as $field) {
                if ($data[$field] > 0 && ($row === null || $data[$field] !== $stored[$field])) {
                    $ids[$field] = $data[$field];
                }
            }
            // A branch belongs to a tree: a new tree re-checks the kept branch, and a
            // branch is always checked against the tree it will be saved with.
            $treeChanged = isset($ids['tree_id']);
            if ($treeChanged && $data['branch_id'] > 0) {
                $ids['branch_id'] = $data['branch_id'];
            }
            if (isset($ids['branch_id'])) {
                $ids['tree_id'] = $data['tree_id'];
            }
            try {
                $rejected = $ids === [] ? [] : $engine->rejectedItemFields($scope, $actor->id, $ids);
            } catch (\Throwable) {
                return $gate->refuse(502, 'Unable to load the report. Reload before retrying.');
            }
            if (!$treeChanged) {
                // The tree was sent only to scope the branch; an unchanged stored tree stays as legacy kept it.
                $rejected = array_values(array_diff($rejected, ['tree_id']));
            }
            foreach ($rejected as $field) {
                $form->get($field)->addError(new FormError($translator->trans('Access denied.', [], 'reporting')));
            }
        }
        if ($data !== null && $rejected === []) {
            try {
                $saved = $save($id, $item, $data);
            } catch (ReportChanged) {
                return $gate->refuse(409, 'The report changed since you opened this form. Reload before saving.');
            } catch (\InvalidArgumentException) {
                return $gate->refuse(404, 'Report item not found.');
            } catch (\Throwable) {
                return $gate->refuse(502, 'Save outcome is uncertain. Reload before retrying.');
            }
            return new RedirectResponse($urls->generate('reporting_report_item_edit', ['scope' => $scope->value, 'id' => $id, 'item' => $saved, 'saved' => 1]), 303, ReportGate::HEADERS);
        }
        return new Response($request->isMethod('HEAD') ? '' : $twig->render('reporting/item_edit.html.twig', [
            'scope' => $scope, 'report' => $report, 'item' => $row, 'form' => $form->createView(), 'labels' => $choices['labels'],
            'saved' => ($query['saved'] ?? null) === '1', 'css' => ($report['cformat'] ?? '') === 'on',
        ]), $form->isSubmitted() ? 422 : 200, ReportGate::HEADERS);
    }

    /** Move Up, Move Down and Delete on the Items tab; each is a POST with the page's CSRF token. */
    #[Route('/reports/{scope}/{id}/items/{item}/{operation}', name: 'reporting_report_item_operation', requirements: ['scope' => 'admin|user', 'id' => '[1-9][0-9]{0,9}', 'item' => '[1-9][0-9]{0,9}', 'operation' => 'up|down|remove'], methods: ['POST'])]
    public function operate(ReportScope $scope, int $id, int $item, string $operation, Request $request, ReportGate $gate, ReportStore $store, CsrfTokenManagerInterface $csrf, UrlGeneratorInterface $urls): Response
    {
        $actor = $gate->admit($scope);
        if ($actor instanceof Response) {
            return $actor;
        }
        $token = $request->request->all()['_token'] ?? null;
        if (!is_string($token) || !$csrf->isTokenValid(new CsrfToken('reporting_report_item', $token))) {
            return $gate->refuse(400, 'The form was not submitted. Reload before retrying.');
        }
        $report = $gate->report($id);
        if ($report instanceof Response) {
            return $report;
        }
        try {
            $done = $operation === 'remove' ? $store->removeItem($id, $item) : $store->moveItem($id, $item, $operation === 'up');
        } catch (\Throwable) {
            return $gate->refuse(502, 'Save outcome is uncertain. Reload before retrying.');
        }
        if (!$done) {
            return $gate->refuse(404, 'Report item not found.');
        }
        return new RedirectResponse($urls->generate('reporting_report_edit', ['scope' => $scope->value, 'id' => $id, 'tab' => 'items']), 303, ReportGate::HEADERS);
    }

    /** The legacy ajax_hosts, ajax_graph_template, ajax_graphs and ajax_get_branches choices, as JSON. */
    #[Route('/reports/{scope}/options/{kind}', name: 'reporting_report_options', requirements: ['scope' => 'admin|user', 'kind' => 'hosts|graph-templates|graphs|branches'], methods: ['GET'])]
    public function options(ReportScope $scope, string $kind, Request $request, ReportGate $gate, ReportEngine $engine): Response
    {
        $actor = $gate->admit($scope);
        if ($actor instanceof Response) {
            return $actor;
        }
        $query = $request->query->all();
        $term = $query['term'] ?? '';
        $filters = [];
        foreach (['site_id', 'host_id', 'host_template_id', 'graph_template_id', 'tree_id'] as $name) {
            $value = $query[$name] ?? '0';
            if (!is_string($value) || preg_match('/\A(-1|[0-9]{1,10})\z/', $value) !== 1) {
                return $gate->refuse(400, 'Invalid report selection.');
            }
            $filters[$name] = (int) $value;
        }
        if (!is_string($term) || strlen($term) > 255 || array_diff(array_keys($query), ['term', ...array_keys($filters)]) !== []) {
            return $gate->refuse(400, 'Invalid report selection.');
        }
        try {
            /** @var 'hosts'|'graph-templates'|'graphs'|'branches' $kind */
            return new JsonResponse($engine->options($scope, $actor->id, $kind, $term, $filters), 200, ReportGate::HEADERS);
        } catch (\Throwable) {
            return $gate->refuse(502, 'Unable to load this list. Reload before retrying.');
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array{item_type: int, tree_id: int, branch_id: int, tree_cascade: bool, graph_name_regexp: string, site_id: int, host_template_id: int, host_id: int, graph_template_id: int, local_graph_id: int, timespan: int, item_text: string, align: int, font_size: int, revision: string}
     */
    private static function initial(array $row): array
    {
        $choice = static fn(string $key, array $allowed, int $default): int => in_array(self::int($row, $key), $allowed, true) ? self::int($row, $key) : $default;
        return [
            'item_type' => $choice('item_type', array_keys(ReportChoices::ITEM_TYPES), ReportChoices::ITEM_GRAPH),
            'tree_id' => max(0, self::int($row, 'tree_id')), 'branch_id' => max(0, self::int($row, 'branch_id')),
            'tree_cascade' => ($row['tree_cascade'] ?? '') === 'on',
            'graph_name_regexp' => is_scalar($row['graph_name_regexp'] ?? null) ? (string) $row['graph_name_regexp'] : '',
            'site_id' => max(-1, self::int($row, 'site_id')), 'host_template_id' => max(-1, self::int($row, 'host_template_id')),
            'host_id' => max(-1, self::int($row, 'host_id')), 'graph_template_id' => max(-1, self::int($row, 'graph_template_id')),
            'local_graph_id' => max(0, self::int($row, 'local_graph_id')),
            'timespan' => $choice('timespan', array_keys(ReportChoices::TIMESPANS), 7),
            'item_text' => is_scalar($row['item_text'] ?? null) ? (string) $row['item_text'] : '',
            'align' => $choice('align', array_keys(ReportChoices::ALIGNMENTS), 1),
            'font_size' => $choice('font_size', ReportChoices::FONT_SIZES, 10),
            'revision' => is_string($row['revision'] ?? null) ? $row['revision'] : '',
        ];
    }

    /** @param array<string, mixed> $row */
    private static function int(array $row, string $key): int
    {
        return is_numeric($row[$key] ?? null) ? (int) $row[$key] : 0;
    }
}
