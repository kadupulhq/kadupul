<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\AggregateTemplateEditorAccess;
use Kadupul\Graphing\Application\Port\GraphEditorGateway;
use Kadupul\Graphing\Domain\GraphEdit;
use Kadupul\Graphing\Infrastructure\Symfony\BulkSelection;
use Kadupul\Graphing\Infrastructure\Symfony\ConsolePage;
use Kadupul\Graphing\Infrastructure\Symfony\Form\GraphActionType;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final readonly class GraphActionController
{
    private const string DOMAIN = 'graph';
    private const string UNAVAILABLE = 'Unable to load Graphs. Reload before retrying.';
    private const string NOT_FOUND = 'One or more selected Graphs no longer exist.';
    private const string INVALID = 'Invalid Graph selection.';
    /** REPORTS_ALIGN_CENTER, the alignment the old page preselected. */
    private const int ALIGN_CENTER = 2;
    private const string STALE = 'One or more selected Graphs changed since you opened this page. Reload before retrying.';

    #[Route(
        '/graphing/graphs/actions/{operation}',
        name: 'graph_action',
        requirements: ['operation' => 'delete|change-template|change-device|reapply-names|duplicate|convert-to-template|create-aggregate|create-aggregate-from-template|apply-automation|place-on-report|place-on-tree'],
        defaults: ['_native_session' => 'console'],
        methods: ['GET', 'HEAD', 'POST'],
    )]
    #[IsGranted('KADUPUL_REALM_5')]
    public function __invoke(
        string $operation,
        Request $request,
        ConsoleAccess $console,
        AggregateTemplateEditorAccess $access,
        GraphEditorGateway $gateway,
        FormFactoryInterface $forms,
        Environment $twig,
        UrlGeneratorInterface $urls,
        TranslatorInterface $translator,
    ): Response {
        $page = $this->page($translator);
        $actor = $page->admit($console->consoleActor(), $access->authorize(...));
        if ($actor instanceof Response) {
            return $actor;
        }

        $query = $request->query->all();
        $postData = $request->request->all()['graph_action'] ?? [];
        $ids = $page->selection($request, BulkSelection::ids($request, 'graph_action', GraphEdit::ID_MAX), GraphEdit::MAX_BATCH, self::INVALID, $urls->generate('graph_list'));
        if ($ids instanceof Response) {
            return $ids;
        }

        $treeId = 0;
        $rawTree = $request->isMethod('POST')
            ? (is_array($postData) ? ($postData['tree_id'] ?? '0') : '0')
            : ($query['tree_id'] ?? '0');
        if (is_int($rawTree)) {
            $rawTree = (string) $rawTree;
        }
        if (!is_string($rawTree) || preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/', $rawTree) !== 1 || (int) $rawTree > GraphEdit::ID_MAX) {
            return $page->text(self::INVALID, $request->isMethod('POST') ? 422 : 400);
        }
        $treeId = (int) $rawTree;

        $selection = $page->read(fn(): array => $gateway->select($actor->id, $operation, $ids, $treeId), missing: self::NOT_FOUND, rejected: $request->isMethod('POST') ? 422 : 400);
        if ($selection instanceof Response) {
            return $selection;
        }

        [$items, $revisions] = BulkSelection::rows($selection['items'] ?? null, 'title');
        $deleteModes = BulkSelection::choicesById($selection['delete_modes'] ?? []);
        $templates = self::strStringMap($selection['templates'] ?? []);
        $devices = BulkSelection::choicesById($selection['devices'] ?? []);
        $aggregateTemplates = BulkSelection::choicesById($selection['aggregate_templates'] ?? []);
        $aggregate = is_array($selection['aggregate'] ?? null) ? $selection['aggregate'] : [];
        $aggregateChoices = array_map(BulkSelection::choicesById(...), is_array($aggregate['choices'] ?? null) ? $aggregate['choices'] : []);
        $aggregateDefaults = BulkSelection::integers($aggregate['defaults'] ?? []);
        $reports = BulkSelection::choicesById($selection['reports'] ?? []);
        $timespans = BulkSelection::choicesById($selection['timespans'] ?? []);
        $alignments = BulkSelection::choicesById($selection['alignments'] ?? []);
        $trees = BulkSelection::choicesById($selection['trees'] ?? []);
        $branches = BulkSelection::choicesById($selection['branches'] ?? []);
        $referencedDataSources = BulkSelection::names($selection['referenced_data_sources'] ?? []);

        $defaultTree = $treeId > 0 && isset($trees[$treeId]) ? $treeId : ($trees !== [] ? array_key_first($trees) : 0);
        $defaults = [
            'selection' => implode(',', array_keys($revisions)),
            'revisions' => json_encode($revisions, JSON_THROW_ON_ERROR),
            'delete_type' => is_int($selection['default_delete_mode'] ?? null) ? $selection['default_delete_mode'] : 1,
            'host_id' => 0,
            'title_format' => match ($operation) {
                'duplicate' => '<graph_title> (1)',
                'convert-to-template' => '<graph_title> Template',
                default => is_string($selection['default_title_format'] ?? null) ? $selection['default_title_format'] : '',
            },
            'gprint_prefix' => '|host_description|',
            'gprint_format' => false,
            'aggregate_graph_type' => $aggregateDefaults['graph_type'] ?? null,
            'aggregate_total' => $aggregateDefaults['total'] ?? null,
            'aggregate_total_type' => $aggregateDefaults['total_type'] ?? null,
            'aggregate_total_prefix' => 'Total',
            'aggregate_order_type' => $aggregateDefaults['order_type'] ?? null,
            'timespan' => is_int($selection['default_timespan'] ?? null) ? $selection['default_timespan'] : null,
            'align' => self::ALIGN_CENTER,
            'tree_id' => $defaultTree,
            'tree_item_id' => 0,
        ];

        $form = $forms->create(GraphActionType::class, $defaults, [
            'operation' => $operation,
            'delete_modes' => $deleteModes,
            'templates' => $templates,
            'devices' => $devices,
            'aggregate_templates' => $aggregateTemplates,
            'aggregate' => $aggregateChoices,
            'reports' => $reports,
            'timespans' => $timespans,
            'alignments' => $alignments,
            'trees' => $trees,
            'branches' => $branches,
            'action' => $urls->generate('graph_action', ['operation' => $operation]),
        ]);
        $status = $page->bulk($request, $form, $ids, self::INVALID, function (array $revisions) use ($page, $form, $gateway, $actor, $operation, $urls): Response {
            $data = $form->getData();
            $options = [
                'delete_type' => is_int($data['delete_type'] ?? null) ? $data['delete_type'] : 1,
                'template_spec' => is_string($data['template_spec'] ?? null) ? $data['template_spec'] : '',
                'host_id' => is_int($data['host_id'] ?? null) ? $data['host_id'] : -1,
                'title_format' => is_string($data['title_format'] ?? null) ? $data['title_format'] : '',
                'gprint_prefix' => is_string($data['gprint_prefix'] ?? null) ? $data['gprint_prefix'] : '',
                'gprint_format' => (bool) ($data['gprint_format'] ?? false),
                'aggregate_graph_type' => is_int($data['aggregate_graph_type'] ?? null) ? $data['aggregate_graph_type'] : 0,
                'aggregate_total' => is_int($data['aggregate_total'] ?? null) ? $data['aggregate_total'] : 1,
                'aggregate_total_type' => is_int($data['aggregate_total_type'] ?? null) ? $data['aggregate_total_type'] : 1,
                'aggregate_total_prefix' => is_string($data['aggregate_total_prefix'] ?? null) ? $data['aggregate_total_prefix'] : '',
                'aggregate_order_type' => is_int($data['aggregate_order_type'] ?? null) ? $data['aggregate_order_type'] : 1,
                'aggregate_template_id' => is_int($data['aggregate_template_id'] ?? null) ? $data['aggregate_template_id'] : 0,
                'report_id' => is_int($data['report_id'] ?? null) ? $data['report_id'] : 0,
                'timespan' => is_int($data['timespan'] ?? null) ? $data['timespan'] : 0,
                'align' => is_int($data['align'] ?? null) ? $data['align'] : 0,
                'tree_id' => is_int($data['tree_id'] ?? null) ? $data['tree_id'] : 0,
                'tree_item_id' => is_int($data['tree_item_id'] ?? null) ? $data['tree_item_id'] : 0,
            ];
            $applied = $gateway->apply($actor->id, $operation, $revisions, $options);

            return $page->redirect(isset($applied['aggregate_graph_id']) && $applied['aggregate_graph_id'] > 0
                ? $urls->generate('aggregate_graph_edit', ['id' => $applied['aggregate_graph_id']])
                : $urls->generate('graph_list'));
        }, self::NOT_FOUND, self::STALE);
        if ($status instanceof Response) {
            return $status;
        }

        return $page->html($request, fn(): string => $twig->render('graphing/graph_action.html.twig', [
            'operation' => $operation,
            'items' => $items,
            'referencedDataSources' => $referencedDataSources,
            'form' => $form->createView(),
        ]), $status);
    }

    /** @return array<string, string> */
    private static function strStringMap(mixed $raw): array
    {
        $map = [];
        if (is_array($raw)) {
            foreach ($raw as $k => $v) {
                if (is_scalar($v)) {
                    $map[(string) $k] = (string) $v;
                }
            }
        }

        return $map;
    }

    private function page(TranslatorInterface $translator): ConsolePage
    {
        return new ConsolePage($translator, self::DOMAIN, self::UNAVAILABLE);
    }
}
