<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\AggregateTemplateEditorAccess;
use Kadupul\Graphing\Application\Port\GraphEditorGateway;
use Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied;
use Kadupul\Graphing\Domain\GraphConflict;
use Kadupul\Graphing\Domain\GraphEdit;
use Kadupul\Graphing\Domain\GraphNotFound;
use Kadupul\Graphing\Domain\GraphRejected;
use Kadupul\Graphing\Infrastructure\Symfony\Form\GraphActionType;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final readonly class GraphActionController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'graph';
    private const string UNAVAILABLE = 'Unable to load Graphs. Reload before retrying.';
    private const string NOT_FOUND = 'One or more selected Graphs no longer exist.';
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
        if ($console->consoleActor() === null) {
            return $this->text('Access denied.', 401, $translator);
        }
        try {
            $actor = $access->authorize();
        } catch (AggregateTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }

        $query = $request->query->all();
        $postData = $request->request->all()['graph_action'] ?? [];
        $ids = $request->isMethod('POST')
            ? self::parseSelectionIds(is_array($postData) ? ($postData['selection'] ?? null) : null, GraphEdit::ID_MAX)
            : self::parseSelectionIds($query['id'] ?? null, GraphEdit::ID_MAX);

        if ($ids === null || count($ids) > GraphEdit::MAX_BATCH) {
            return $this->text(
                $ids !== null && count($ids) > GraphEdit::MAX_BATCH ? 'Select up to %count% rows at a time.' : 'Invalid Graph selection.',
                $request->isMethod('POST') ? 422 : 400,
                $translator,
                $ids !== null && count($ids) > GraphEdit::MAX_BATCH ? ['%count%' => GraphEdit::MAX_BATCH] : [],
            );
        }
        if ($ids === []) {
            return $request->isMethod('POST')
                ? $this->text('Invalid Graph selection.', 422, $translator)
                : new RedirectResponse($urls->generate('graph_list'), 303, self::HEADERS);
        }

        $treeId = 0;
        $rawTree = $request->isMethod('POST')
            ? (is_array($postData) ? ($postData['tree_id'] ?? '0') : '0')
            : ($query['tree_id'] ?? '0');
        if (is_int($rawTree)) {
            $rawTree = (string) $rawTree;
        }
        if (!is_string($rawTree) || preg_match('/\A(?:0|[1-9][0-9]{0,9})\z/', $rawTree) !== 1 || (int) $rawTree > GraphEdit::ID_MAX) {
            return $this->text('Invalid Graph selection.', $request->isMethod('POST') ? 422 : 400, $translator);
        }
        $treeId = (int) $rawTree;

        try {
            $selection = $gateway->select($actor->id, $operation, $ids, $treeId);
        } catch (AggregateTemplateAccessDenied $error) {
            return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (GraphNotFound) {
            return $this->text(self::NOT_FOUND, 404, $translator);
        } catch (GraphRejected $error) {
            return $this->text($error->getMessage(), $request->isMethod('POST') ? 422 : 400, $translator, $error->parameters);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }

        $items = [];
        $revisions = [];
        if (is_array($selection['items'] ?? null)) {
            foreach ($selection['items'] as $item) {
                if (is_array($item) && is_int($item['id'] ?? null) && is_string($item['revision'] ?? null)) {
                    $items[] = [
                        'id' => $item['id'],
                        'title' => is_scalar($item['title'] ?? null) ? (string) $item['title'] : '',
                    ];
                    $revisions[$item['id']] = $item['revision'];
                }
            }
        }
        $deleteModes = self::intStringMap($selection['delete_modes'] ?? []);
        $templates = self::strStringMap($selection['templates'] ?? []);
        $devices = self::intStringMap($selection['devices'] ?? []);
        $aggregateTemplates = self::intStringMap($selection['aggregate_templates'] ?? []);
        $reports = self::intStringMap($selection['reports'] ?? []);
        $timespans = self::intStringMap($selection['timespans'] ?? []);
        $alignments = self::intStringMap($selection['alignments'] ?? []);
        $trees = self::intStringMap($selection['trees'] ?? []);
        $branches = self::intStringMap($selection['branches'] ?? []);
        $referencedDataSources = [];
        if (is_array($selection['referenced_data_sources'] ?? null)) {
            foreach ($selection['referenced_data_sources'] as $dsName) {
                if (is_scalar($dsName)) {
                    $referencedDataSources[] = (string) $dsName;
                }
            }
        }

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
            'aggregate_graph_type' => 0,
            'aggregate_total' => 2,
            'aggregate_total_type' => 1,
            'aggregate_total_prefix' => 'Total',
            'aggregate_order_type' => 1,
            'tree_id' => $defaultTree,
            'tree_item_id' => 0,
        ];

        $form = $forms->create(GraphActionType::class, $defaults, [
            'operation' => $operation,
            'delete_modes' => $deleteModes,
            'templates' => $templates,
            'devices' => $devices,
            'aggregate_templates' => $aggregateTemplates,
            'reports' => $reports,
            'timespans' => $timespans,
            'alignments' => $alignments,
            'trees' => $trees,
            'branches' => $branches,
            'action' => $urls->generate('graph_action', ['operation' => $operation]),
        ]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;

        if ($form->isSubmitted()) {
            if (TemplateEditorForm::hasExtraData($form)) {
                $form->addError(new FormError($translator->trans('Unexpected fields were submitted.', [], self::DOMAIN)));
            }
            $submittedRevisions = self::parseRevisions($form->get('revisions')->getData(), $ids);
            if ($submittedRevisions === null) {
                $form->addError(new FormError($translator->trans('Invalid Graph selection.', [], self::DOMAIN)));
            }
            if ($form->isValid() && $submittedRevisions !== null) {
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
                try {
                    $applied = $gateway->apply($actor->id, $operation, $submittedRevisions, $options);
                    if (isset($applied['aggregate_graph_id']) && $applied['aggregate_graph_id'] > 0) {
                        return new RedirectResponse(
                            $urls->generate('aggregate_graph_edit', ['id' => $applied['aggregate_graph_id']]),
                            303,
                            self::HEADERS,
                        );
                    }

                    return new RedirectResponse($urls->generate('graph_list'), 303, self::HEADERS);
                } catch (AggregateTemplateAccessDenied $error) {
                    return $this->text('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
                } catch (GraphRejected $error) {
                    TemplateEditorForm::target($form, $error->field)->addError(new FormError($translator->trans($error->getMessage(), $error->parameters, self::DOMAIN)));
                } catch (GraphConflict) {
                    $status = 409;
                    $form->addError(new FormError($translator->trans(self::STALE, [], self::DOMAIN)));
                } catch (GraphNotFound) {
                    return $this->text(self::NOT_FOUND, 404, $translator);
                } catch (\Throwable) {
                    $status = 502;
                    $form->addError(new FormError($translator->trans('Action outcome is uncertain. Reload before retrying.', [], self::DOMAIN)));
                }
            }
        }

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('graphing/graph_action.html.twig', [
            'operation' => $operation,
            'items' => $items,
            'referencedDataSources' => $referencedDataSources,
            'form' => $form->createView(),
        ]), $status, self::HEADERS);
    }

    /**
     * @return list<int>|null
     */
    private static function parseSelectionIds(mixed $raw, int $max): ?array
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }
        $parts = is_string($raw) ? explode(',', $raw) : (is_array($raw) && array_is_list($raw) ? $raw : null);
        if ($parts === null) {
            return null;
        }
        $ids = [];
        foreach ($parts as $part) {
            if (is_int($part)) {
                $part = (string) $part;
            }
            if (!is_string($part) || preg_match('/\A[1-9][0-9]{0,9}\z/', $part) !== 1 || (int) $part > $max) {
                return null;
            }
            $ids[(int) $part] = (int) $part;
        }

        return array_values($ids);
    }

    /**
     * @param list<int> $expectedIds
     * @return array<int, string>|null
     */
    private static function parseRevisions(mixed $raw, array $expectedIds): ?array
    {
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        try {
            $decoded = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($decoded) || count($decoded) !== count($expectedIds)) {
            return null;
        }
        $revisions = [];
        foreach ($expectedIds as $id) {
            $rev = $decoded[$id] ?? $decoded[(string) $id] ?? null;
            if (!is_string($rev) || preg_match('/\A[a-f0-9]{64}\z/D', $rev) !== 1) {
                return null;
            }
            $revisions[$id] = $rev;
        }

        return $revisions;
    }

    /** @return array<int, string> */
    private static function intStringMap(mixed $raw): array
    {
        $map = [];
        if (is_array($raw)) {
            foreach ($raw as $k => $v) {
                if ((is_int($k) || preg_match('/\A-?[0-9]+\z/', $k) === 1) && is_scalar($v)) {
                    $map[(int) $k] = (string) $v;
                }
            }
        }

        return $map;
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

    private function unavailable(TranslatorInterface $translator): Response
    {
        return new Response($translator->trans(self::UNAVAILABLE, [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
    }

    /** @param array<string, string|int> $params */
    private function text(string $message, int $status, TranslatorInterface $translator, array $params = []): Response
    {
        return new Response($translator->trans($message, $params, self::DOMAIN), $status, self::HEADERS);
    }
}
