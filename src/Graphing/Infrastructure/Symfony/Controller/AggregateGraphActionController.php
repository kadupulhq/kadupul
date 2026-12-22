<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Symfony\Controller;

use Kadupul\Graphing\Application\Port\AggregateGraphEditorGateway;
use Kadupul\Graphing\Application\Port\AggregateTemplateEditorAccess;
use Kadupul\Graphing\Domain\AggregateGraphEdit;
use Kadupul\Graphing\Domain\AggregateTemplateNotFound;
use Kadupul\Graphing\Domain\AggregateTemplateRegenerationFailed;
use Kadupul\Graphing\Domain\AggregateTemplateSelection;
use Kadupul\Graphing\Domain\EditRefusal;
use Kadupul\Graphing\Infrastructure\Symfony\ConsolePage;
use Kadupul\Graphing\Infrastructure\Symfony\Form\AggregateGraphActionType;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final readonly class AggregateGraphActionController
{
    private const string DOMAIN = 'aggregate_graph';
    private const string UNAVAILABLE = 'Unable to load Aggregate Graphs. Reload before retrying.';
    private const string STALE = 'One or more selected graphs changed since you opened this confirmation. Review the selection again.';

    #[Route(
        '/graphing/aggregates/actions/{operation}',
        name: 'aggregate_graph_action',
        requirements: ['operation' => 'delete|convert-to-normal|migrate-template|combine|add-to-report|place-on-tree|associate|disassociate'],
        defaults: ['_native_session' => 'console'],
        methods: ['GET', 'HEAD', 'POST'],
    )]
    #[IsGranted('KADUPUL_REALM_5')]
    public function __invoke(
        string $operation,
        Request $request,
        ConsoleAccess $console,
        AggregateTemplateEditorAccess $access,
        AggregateGraphEditorGateway $gateway,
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
        $memberOp = in_array($operation, ['associate', 'disassociate'], true);
        $aggregateId = 0;
        if ($memberOp) {
            $rawAgg = $query['aggregate_id'] ?? null;
            if ((!is_int($rawAgg) && !is_string($rawAgg)) || preg_match('/\A[1-9][0-9]{0,9}\z/', (string) $rawAgg) !== 1 || (int) $rawAgg > AggregateGraphEdit::ID_MAX) {
                return $page->text('Invalid graph selection.', 400);
            }
            $aggregateId = (int) $rawAgg;
        }

        try {
            $ids = TemplateSelectionForm::ids(
                $query['ids'] ?? null,
                'Select at least one graph.',
                'Select at most 100 graphs at a time.',
                'Invalid graph selection.',
                AggregateTemplateSelection::validateIds(...),
            );
        } catch (\InvalidArgumentException $error) {
            return $page->text($error->getMessage(), 400);
        }

        $snapshot = $page->read(function () use ($page, $gateway, $actor, $operation, $ids, $aggregateId): array|Response {
            try {
                return $gateway->select($actor->id, $operation, $ids, $aggregateId);
            } catch (AggregateTemplateNotFound $error) {
                return $page->text($error->getMessage(), 404);
            } catch (\InvalidArgumentException) {
                return $page->text('Invalid graph selection.', 400);
            }
        });
        if ($snapshot instanceof Response) {
            return $snapshot;
        }

        $graphs = is_array($snapshot['graphs'] ?? null) ? $snapshot['graphs'] : [];
        $revisionsMap = [];
        $names = [];
        foreach ($graphs as $row) {
            if (is_array($row) && is_int($row['id'] ?? null) && is_string($row['title'] ?? null) && is_string($row['revision'] ?? null)) {
                $revisionsMap[(string) $row['id']] = $row['revision'];
                $names[] = $row['title'];
            }
        }
        if (count($names) !== count($ids)) {
            return $page->unavailable();
        }

        $templateChoices = [];
        foreach (is_array($snapshot['aggregate_templates'] ?? null) ? $snapshot['aggregate_templates'] : [] as $tpl) {
            if (is_array($tpl) && is_int($tpl['id'] ?? null) && is_string($tpl['name'] ?? null)) {
                $templateChoices[$tpl['name'] . ' (#' . $tpl['id'] . ')'] = (string) $tpl['id'];
            }
        }
        $reportChoices = [];
        foreach (is_array($snapshot['reports'] ?? null) ? $snapshot['reports'] : [] as $rep) {
            if (is_array($rep) && is_int($rep['id'] ?? null) && is_string($rep['name'] ?? null)) {
                $reportChoices[$rep['name'] . ' (#' . $rep['id'] . ')'] = (string) $rep['id'];
            }
        }
        $timespanChoices = [];
        foreach (is_array($snapshot['timespans'] ?? null) ? $snapshot['timespans'] : [] as $ts) {
            if (is_array($ts) && is_string($ts['value'] ?? null) && is_string($ts['label'] ?? null)) {
                $timespanChoices[$ts['label']] = $ts['value'];
            }
        }
        $alignChoices = [];
        foreach (is_array($snapshot['alignments'] ?? null) ? $snapshot['alignments'] : [] as $al) {
            if (is_array($al) && is_string($al['value'] ?? null) && is_string($al['label'] ?? null)) {
                $alignChoices[$al['label']] = $al['value'];
            }
        }

        $selectedTreeId = 0;
        if (is_string($query['tree_id'] ?? null) && preg_match('/\A[1-9][0-9]{0,4}\z/', $query['tree_id']) === 1) {
            $selectedTreeId = (int) $query['tree_id'];
        }
        $treeChoices = [];
        $branchChoices = [];
        foreach (is_array($snapshot['trees'] ?? null) ? $snapshot['trees'] : [] as $tree) {
            if (!is_array($tree) || !is_int($tree['id'] ?? null) || !is_string($tree['name'] ?? null)) {
                continue;
            }
            $tid = $tree['id'];
            if ($selectedTreeId === 0) {
                $selectedTreeId = $tid;
            }
            $treeChoices[$tree['name'] . ' (#' . $tid . ')'] = (string) $tid;
            foreach (is_array($tree['branches'] ?? null) ? $tree['branches'] : [] as $br) {
                if (is_array($br) && is_int($br['id'] ?? null) && is_string($br['label'] ?? null)) {
                    $branchChoices[$tree['name'] . ': ' . $br['label']] = $tid . ':' . $br['id'];
                }
            }
        }

        $blockedMessage = null;
        if ($operation === 'migrate-template' && is_string($snapshot['migration_notice'] ?? null)) {
            $blockedMessage = $snapshot['migration_notice'];
        } elseif ($operation === 'add-to-report' && $reportChoices === []) {
            $blockedMessage = 'You currently have no reports defined.';
        } elseif ($operation === 'place-on-tree' && $treeChoices === []) {
            $blockedMessage = 'No permitted trees are available.';
        }

        $routeParams = ['operation' => $operation, 'ids' => $ids] + ($memberOp ? ['aggregate_id' => $aggregateId] : []);
        $initial = [
            'selection' => json_encode($ids, JSON_THROW_ON_ERROR),
            'revisions' => json_encode($revisionsMap, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT),
        ];
        if ($operation === 'combine') {
            $initial['aggregate_name'] = $translator->trans('New Aggregate', [], self::DOMAIN);
        } elseif ($operation === 'add-to-report' && $reportChoices !== []) {
            $defaultTsRaw = $snapshot['default_timespan'] ?? 7;
            $defaultTs = is_int($defaultTsRaw) || is_string($defaultTsRaw) ? (string) $defaultTsRaw : '7';
            if (in_array($defaultTs, $timespanChoices, true)) {
                $initial['timespan'] = $defaultTs;
            }
        } elseif ($operation === 'place-on-tree' && $selectedTreeId > 0) {
            $initial['tree_id'] = (string) $selectedTreeId;
            $initial['tree_item_id'] = $selectedTreeId . ':0';
        }

        $form = $forms->create(AggregateGraphActionType::class, $initial, [
            'action' => $urls->generate('aggregate_graph_action', $routeParams),
            'operation' => $operation,
            'template_choices' => $templateChoices,
            'report_choices' => $reportChoices,
            'timespan_choices' => $timespanChoices,
            'align_choices' => $alignChoices,
            'tree_choices' => $treeChoices,
            'branch_choices' => $branchChoices,
        ]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;

        if ($form->isSubmitted()) {
            if ($blockedMessage !== null) {
                $form->addError($page->error($blockedMessage));
            } else {
                $page->refuseExtraFields($form);
            }
            if ($form->isValid() && $blockedMessage === null) {
                $outcome = $page->submit($form, function () use ($page, $form, $gateway, $actor, $operation, $ids, $memberOp, $aggregateId, $urls): Response|int {
                    try {
                        $data = $form->getData();
                        $revisions = TemplateSelectionForm::revisions(
                            $ids,
                            TemplateSelectionForm::field($data, 'selection'),
                            TemplateSelectionForm::field($data, 'revisions'),
                            'Invalid graph selection.',
                        );
                        $options = $this->extractOptions($operation, $aggregateId, $data);
                        $gateway->apply($actor->id, $operation, $revisions, $options);
                    } catch (AggregateTemplateRegenerationFailed) {
                        $form->addError($page->error('Aggregate graph regeneration failed, so no changes were saved. Try again.'));

                        return 502;
                    } catch (\InvalidArgumentException $error) {
                        // A refusal is also an InvalidArgumentException, and the page draws it on its field.
                        if ($error instanceof EditRefusal) {
                            throw $error;
                        }
                        $form->addError($page->error($error->getMessage()));

                        return $error->getMessage() === self::STALE ? 409 : 422;
                    }

                    return $page->redirect($memberOp
                        ? $urls->generate('aggregate_graph_edit', ['id' => $aggregateId, 'tab' => 'items'])
                        : $urls->generate('aggregate_graph_list'));
                }, null, self::STALE, 'Operation outcome is uncertain. Reload before retrying.');
                if ($outcome instanceof Response) {
                    return $outcome;
                }
                $status = $outcome;
            }
        }

        $cancelUrl = $memberOp
            ? $urls->generate('aggregate_graph_edit', ['id' => $aggregateId, 'tab' => 'items'])
            : $urls->generate('aggregate_graph_list');

        return $page->html($request, fn(): string => $twig->render('graphing/aggregate_graph_action.html.twig', [
            'operation' => $operation,
            'names' => $names,
            'blocked' => $blockedMessage !== null,
            'blockedMessage' => $blockedMessage ?? '',
            'cancelUrl' => $cancelUrl,
            'form' => $form->createView(),
        ]), $status);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function extractOptions(string $operation, int $aggregateId, array $data): array
    {
        $options = ['aggregate_id' => $aggregateId];
        if ($operation === 'migrate-template') {
            $options['aggregate_template_id'] = is_string($data['aggregate_template_id'] ?? null) ? (int) $data['aggregate_template_id'] : 0;
        } elseif ($operation === 'combine') {
            $options['aggregate_name'] = is_string($data['aggregate_name'] ?? null) ? $data['aggregate_name'] : '';
        } elseif ($operation === 'add-to-report') {
            $options['report_id'] = is_string($data['report_id'] ?? null) ? (int) $data['report_id'] : 0;
            $options['timespan'] = is_string($data['timespan'] ?? null) ? (int) $data['timespan'] : 0;
            $options['align'] = is_string($data['align'] ?? null) ? (int) $data['align'] : 0;
        } elseif ($operation === 'place-on-tree') {
            $treeId = is_string($data['tree_id'] ?? null) ? (int) $data['tree_id'] : 0;
            $pair = is_string($data['tree_item_id'] ?? null) ? explode(':', $data['tree_item_id'], 2) : ['0', '0'];
            $branchTree = (int) $pair[0];
            $branchId = (int) ($pair[1] ?? 0);
            if ($branchTree > 0 && $treeId !== $branchTree) {
                $treeId = $branchTree;
            }
            $options['tree_id'] = $treeId;
            $options['tree_item_id'] = $branchId;
        }

        return $options;
    }

    private function page(TranslatorInterface $translator): ConsolePage
    {
        return new ConsolePage($translator, self::DOMAIN, self::UNAVAILABLE);
    }
}
