<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Reporting\Infrastructure\Symfony\Controller;

use Kadupul\Navigation\Contract\Management\CatalogFilters;
use Kadupul\Navigation\Contract\Management\CatalogScreen;
use Kadupul\Reporting\Application\Command\SaveReport;
use Kadupul\Reporting\Application\Port\ReportEngine;
use Kadupul\Reporting\Application\Port\ReportSettings;
use Kadupul\Reporting\Application\Port\ReportStore;
use Kadupul\Reporting\Domain\ReportChanged;
use Kadupul\Reporting\Domain\ReportChoices;
use Kadupul\Reporting\Domain\ReportOperation;
use Kadupul\Reporting\Domain\ReportScope;
use Kadupul\Reporting\Infrastructure\Persistence\DbalReportManagementCatalog;
use Kadupul\Reporting\Infrastructure\Symfony\Form\ReportActionType;
use Kadupul\Reporting\Infrastructure\Symfony\Form\ReportType;
use Kadupul\Reporting\Infrastructure\Symfony\ReportGate;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/** The report list, the report's Details, Items, Preview and Events tabs, and Send Report. */
final readonly class ReportController
{
    private const array TABS = ['details', 'items', 'preview', 'events'];

    /** The list with its bulk actions; the read model is the existing report catalog. */
    #[Route('/reports/admin', name: 'reporting_reports_admin', defaults: ['scope' => 'admin'], methods: ['GET', 'HEAD'])]
    #[Route('/reports/user', name: 'reporting_reports_user', defaults: ['scope' => 'user'], methods: ['GET', 'HEAD'])]
    public function list(ReportScope $scope, Request $request, ReportGate $gate, DbalReportManagementCatalog $catalog, Environment $twig): Response
    {
        $actor = $gate->admit($scope);
        if ($actor instanceof Response) {
            return $actor;
        }
        $screen = $scope === ReportScope::Admin ? CatalogScreen::AdminReports : CatalogScreen::MyReports;
        try {
            // done= reports a finished bulk action back to the list.
            $filters = CatalogFilters::fromQuery($screen, array_diff_key($request->query->all(), ['done' => true]));
        } catch (\InvalidArgumentException) {
            return $gate->refuse(400, 'Invalid report selection.');
        }
        try {
            $records = $catalog->read($screen, $filters, $actor->id, 0)->records;
        } catch (\Throwable) {
            return $gate->refuse(502, 'Unable to load this list. Reload before retrying.');
        }
        $operations = array_filter(ReportOperation::cases(), static fn(ReportOperation $operation): bool => !$operation->requiresAdministrator() || $gate->administers());
        return $this->render($twig, $request, 'reporting/list.html.twig', [
            'scope' => $scope, 'screen' => $screen, 'records' => array_slice($records, 0, $filters->rows),
            'hasNext' => count($records) > $filters->rows, 'filters' => $filters->query(), 'operations' => $operations,
            'intervals' => ReportChoices::INTERVALS, 'attachments' => ReportChoices::attachmentTypes(true, true),
        ]);
    }

    #[Route('/reports/{scope}/new', name: 'reporting_report_create', requirements: ['scope' => 'admin|user'], methods: ['GET', 'HEAD', 'POST'])]
    public function create(ReportScope $scope, Request $request, ReportGate $gate, ReportSettings $settings, SaveReport $save, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $actor = $gate->admit($scope);
        if ($actor instanceof Response) {
            return $actor;
        }
        try {
            $defaults = $settings->defaults();
            $interval = $settings->pollerInterval();
        } catch (\Throwable) {
            return $gate->refuse(502, 'Unable to load the report. Reload before retrying.');
        }
        $now = time();
        $initial = [
            'name' => $translator->trans('New Report', [], 'reporting'), 'enabled' => false, 'cformat' => false, 'format_file' => 'default.format',
            'font_size' => 16, 'alignment' => 1, 'graph_linked' => false, 'graph_columns' => 1, 'graph_width' => 300, 'graph_height' => 125,
            'thumbnails' => false, 'mailtime' => date('Y-m-d H:i', intdiv($now, $interval) * $interval), 'intrvl' => 1, 'count' => 1,
            'subject' => $translator->trans('Kadupul Report', [], 'reporting'), 'from_name' => $defaults['from_name'], 'from_email' => $defaults['from_email'],
            'email' => '', 'bcc' => '', 'attachment_type' => $defaults['attachment_type'], 'revision' => '',
        ];
        return $this->details($scope, null, null, $actor->id, $initial, $request, $gate, $settings, $save, $forms, $twig, $urls, $translator);
    }

    #[Route('/reports/{scope}/{id}', name: 'reporting_report_edit', requirements: ['scope' => 'admin|user', 'id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD', 'POST'])]
    public function edit(ReportScope $scope, int $id, Request $request, ReportGate $gate, ReportStore $store, ReportEngine $engine, ReportSettings $settings, SaveReport $save, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $actor = $gate->admit($scope);
        if ($actor instanceof Response) {
            return $actor;
        }
        $report = $gate->report($id);
        if ($report instanceof Response) {
            return $report;
        }
        $tab = $request->query->all()['tab'] ?? 'details';
        if (!in_array($tab, self::TABS, true)) {
            return $gate->refuse(400, 'Invalid report selection.');
        }
        if ($request->isMethod('POST') && $tab !== 'details') {
            return $gate->refuse(405, 'Invalid report selection.');
        }
        $view = ['scope' => $scope, 'report' => $report, 'tab' => $tab];
        try {
            return match ($tab) {
                'details' => $this->details($scope, $report, $id, self::number($report['user_id'] ?? null), self::initial($report), $request, $gate, $settings, $save, $forms, $twig, $urls, $translator),
                'items' => $this->render($twig, $request, 'reporting/edit.html.twig', $view + [
                    'items' => self::masked($store->items($id), $engine->hiddenItemFields($scope, $actor->id, $id)), 'timespans' => ReportChoices::TIMESPANS,
                    'send' => $forms->create(ReportActionType::class, ['selection' => (string) $id], ['action' => $urls->generate('reporting_report_send', ['scope' => $scope->value, 'id' => $id])])->createView(),
                ]),
                'events' => $this->render($twig, $request, 'reporting/edit.html.twig', $view + ['events' => $engine->events($scope, $actor->id, $id)]),
                default => $this->render($twig, $request, 'reporting/edit.html.twig', $view),
            };
        } catch (\Throwable) {
            return $gate->refuse(502, 'Unable to load the report. Reload before retrying.');
        }
    }

    /**
     * The report as legacy previewed it, in its own document: the edit page
     * frames it sandboxed without scripts, so format files and stored text
     * cannot run in the console.
     */
    #[Route('/reports/{scope}/{id}/preview', name: 'reporting_report_preview', requirements: ['scope' => 'admin|user', 'id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    public function preview(ReportScope $scope, int $id, Request $request, ReportGate $gate, ReportEngine $engine): Response
    {
        $actor = $gate->admit($scope);
        if ($actor instanceof Response) {
            return $actor;
        }
        $report = $gate->report($id);
        if ($report instanceof Response) {
            return $report;
        }
        try {
            $html = $engine->preview($scope, $actor->id, $id);
        } catch (\Throwable) {
            return $gate->refuse(502, 'Unable to load the report. Reload before retrying.');
        }
        return new Response($request->isMethod('HEAD') ? '' : $html, 200, ReportGate::HEADERS + [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; frame-ancestors 'self'; sandbox allow-same-origin",
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Send Report on the report's tabs: a confirmed POST that mails the report now. */
    #[Route('/reports/{scope}/{id}/send', name: 'reporting_report_send', requirements: ['scope' => 'admin|user', 'id' => '[1-9][0-9]{0,9}'], methods: ['POST'])]
    public function send(ReportScope $scope, int $id, Request $request, ReportGate $gate, ReportEngine $engine, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls): Response
    {
        $actor = $gate->admit($scope);
        if ($actor instanceof Response) {
            return $actor;
        }
        $report = $gate->report($id);
        if ($report instanceof Response) {
            return $report;
        }
        $form = $forms->create(ReportActionType::class);
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid() || ($form->getData()['selection'] ?? null) !== (string) $id) {
            return $gate->refuse(400, 'The form was not submitted. Reload before retrying.');
        }
        try {
            $results = $engine->send($scope, $actor->id, [$id]);
        } catch (\Throwable) {
            return $gate->refuse(502, 'The send outcome is uncertain. Check the log before sending again.');
        }
        return $this->render($twig, $request, 'reporting/sent.html.twig', [
            'scope' => $scope, 'results' => $results, 'names' => [$id => $report['name']],
            'return' => $urls->generate('reporting_report_edit', ['scope' => $scope->value, 'id' => $id, 'tab' => 'items']),
        ]);
    }

    /**
     * @param array<string, mixed>|null $report
     * @param array<string, mixed> $initial
     */
    private function details(ReportScope $scope, ?array $report, ?int $id, int $ownerId, array $initial, Request $request, ReportGate $gate, ReportSettings $settings, SaveReport $save, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        try {
            $formats = $settings->formatFiles();
            $types = $settings->attachmentTypes();
        } catch (\Throwable) {
            return $gate->refuse(502, 'Unable to load the report. Reload before retrying.');
        }
        // A stored value the installation no longer offers stays selectable, so saving keeps it.
        if (is_string($initial['format_file']) && $initial['format_file'] !== '' && !isset($formats[$initial['format_file']])) {
            $formats[$initial['format_file']] = $initial['format_file'];
        }
        if (is_int($initial['attachment_type']) && !isset($types[$initial['attachment_type']])) {
            $types[$initial['attachment_type']] = (string) $initial['attachment_type'];
        }
        $form = $forms->create(ReportType::class, $initial, [
            'formats' => $formats + ($formats === [] ? ['' => ''] : []),
            'attachment_types' => $types,
            'action' => $id === null ? $urls->generate('reporting_report_create', ['scope' => $scope->value]) : $urls->generate('reporting_report_edit', ['scope' => $scope->value, 'id' => $id]),
        ]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if ($request->isMethod('POST') && !$form->isSubmitted()) {
            return $gate->refuse(400, 'The form was not submitted. Reload before retrying.');
        }
        if ($form->isSubmitted() && $form->isValid()) {
            try {
                /** @var array{name: string, enabled: bool, cformat: bool, format_file: string, font_size: int, alignment: int, graph_linked: bool, graph_columns: int, graph_width: int, graph_height: int, thumbnails: bool, mailtime: string, intrvl: int, count: int, subject: string, from_name: string, from_email: string, email: string, bcc: string, attachment_type: int, revision: string} $data */
                $data = $form->getData();
                $saved = $save($id, $ownerId, $data, time());
            } catch (ReportChanged) {
                return $gate->refuse(409, 'The report changed since you opened this form. Reload before saving.');
            } catch (\InvalidArgumentException) {
                return $gate->refuse(404, 'Report not found.');
            } catch (\Throwable) {
                return $gate->refuse(502, 'Save outcome is uncertain. Reload before retrying.');
            }
            return new RedirectResponse($urls->generate('reporting_report_edit', ['scope' => $scope->value, 'id' => $saved['id'], 'saved' => 1, 'moved' => $saved['moved'] ? 1 : 0]), 303, ReportGate::HEADERS);
        }
        $query = $request->query->all();
        return $this->render($twig, $request, 'reporting/edit.html.twig', [
            'scope' => $scope, 'report' => $report, 'tab' => 'details', 'form' => $form->createView(),
            'saved' => ($query['saved'] ?? null) === '1', 'moved' => ($query['moved'] ?? null) === '1',
            'script' => true,
        ], $status);
    }

    /**
     * @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    private static function initial(array $report): array
    {
        $int = static fn(string $key): int => self::number($report[$key] ?? null);
        $text = static fn(string $key): string => is_scalar($report[$key] ?? null) ? (string) $report[$key] : '';
        return [
            'name' => $text('name'), 'enabled' => $text('enabled') === 'on', 'cformat' => $text('cformat') === 'on', 'format_file' => $text('format_file'),
            'font_size' => in_array($int('font_size'), ReportChoices::FONT_SIZES, true) ? $int('font_size') : 16,
            'alignment' => isset(ReportChoices::ALIGNMENTS[$int('alignment')]) ? $int('alignment') : 1,
            'graph_linked' => $text('graph_linked') === 'on',
            'graph_columns' => in_array($int('graph_columns'), ReportChoices::GRAPH_COLUMNS, true) ? $int('graph_columns') : 1,
            'graph_width' => in_array($int('graph_width'), ReportChoices::GRAPH_WIDTHS, true) ? $int('graph_width') : 300,
            'graph_height' => in_array($int('graph_height'), ReportChoices::GRAPH_HEIGHTS, true) ? $int('graph_height') : 125,
            'thumbnails' => $text('thumbnails') === 'on', 'mailtime' => date('Y-m-d H:i', $int('mailtime')),
            'intrvl' => isset(ReportChoices::INTERVALS[$int('intrvl')]) ? $int('intrvl') : 1, 'count' => $int('count'),
            'subject' => $text('subject'), 'from_name' => $text('from_name'), 'from_email' => $text('from_email'),
            'email' => $text('email'), 'bcc' => $text('bcc'), 'attachment_type' => $int('attachment_type'), 'revision' => $text('revision'),
        ];
    }

    /**
     * Replaces each name the actor may not see with its id, as the item form
     * does. An item the permission check did not cover hides every name.
     *
     * @param list<array<string, mixed>> $items
     * @param array<int, list<string>> $hidden
     * @return list<array<string, mixed>>
     */
    private static function masked(array $items, array $hidden): array
    {
        $names = ['tree_id' => 'tree_name', 'branch_id' => 'branch_name', 'host_id' => 'host_name', 'graph_template_id' => 'graph_template_name', 'local_graph_id' => 'graph_name'];
        foreach ($items as $index => $item) {
            foreach ($hidden[self::number($item['id'] ?? null)] ?? array_keys($names) as $field) {
                $stored = self::number($item[$field] ?? null);
                if ($stored > 0) {
                    $items[$index][$names[$field]] = '#' . $stored;
                }
            }
        }
        return $items;
    }

    private static function number(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /** @param array<string, mixed> $context */
    private function render(Environment $twig, Request $request, string $template, array $context, int $status = 200): Response
    {
        return new Response($request->isMethod('HEAD') ? '' : $twig->render($template, $context), $status, ReportGate::HEADERS);
    }
}
