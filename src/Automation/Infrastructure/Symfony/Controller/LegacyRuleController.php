<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Symfony\Controller;

use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Domain\RulePreviewFilters;
use Kadupul\Automation\Infrastructure\Symfony\RuleCriteriaGate;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Administration\ListScreen;
use Kadupul\Platform\Contract\LegacyRequestId;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final readonly class LegacyRuleController
{
    #[Route('/automation/graph-rules/legacy', name: 'automation_graph_rules_legacy', defaults: ['_native_session' => 'console', 'family' => 'graph'], methods: ['GET', 'HEAD', 'POST'])]
    #[Route('/automation/tree-rules/legacy', name: 'automation_tree_rules_legacy', defaults: ['_native_session' => 'console', 'family' => 'tree'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_23')]
    public function __invoke(string $family, Request $request, ConsoleAccess $console, AutomationTemplateAccess $access, RuleCriteriaGate $gate, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], RuleCriteriaGate::DOMAIN), 401, RuleCriteriaGate::HEADERS);
        }
        try {
            $access->authorize();
        } catch (AutomationTemplateAccessDenied $error) {
            return new Response($translator->trans('Access denied.', [], RuleCriteriaGate::DOMAIN), $error->unauthenticated ? 401 : 403, RuleCriteriaGate::HEADERS);
        } catch (\Throwable) {
            return new Response($translator->trans('Unable to load the rule. Reload before retrying.', [], RuleCriteriaGate::DOMAIN), 502, RuleCriteriaGate::HEADERS);
        }
        $query = $request->query->all();
        $action = $query['action'] ?? '';
        if ($request->isMethod('POST') || in_array($action, ['save', 'actions', 'qedit', 'change_leaf', 'item_moveup', 'item_movedown', 'item_remove'], true)
            || ($action === 'remove' && isset($query['confirm']))) {
            return $gate->message($family === 'graph' ? 'This Graph Rule form has expired. Open the rule again and use its current form.' : 'This Tree Rule form has expired. Open the rule again and use its current form.', 409);
        }
        $prefix = 'automation_' . $family . '_rule';
        $graph = $family === 'graph';
        try {
            $id = LegacyRequestId::parse($query['id'] ?? '', 'Invalid rule request.', 10);
            $item = LegacyRequestId::parse($query['item_id'] ?? '', 'Invalid rule request.', 10);
            $params = ['id' => $id];
            if ($action === '' || $action === 'list') {
                $raw = isset($query['clear']) ? [] : array_intersect_key($query, array_flip(['filter', 'rows', 'page', 'sort_column', 'sort_direction']));
                $params = $raw === [] ? [] : array_intersect_key(ListFilters::fromQuery($graph ? ListScreen::GraphRules : ListScreen::TreeRules, $raw)->query(), $raw);
                $name = 'admin_' . $family . '_rules';
            } elseif ($action === 'edit' && $id === 0) {
                $name = $prefix . '_create';
                $params = [];
            } elseif ($action === 'edit' && $id > 0) {
                $panel = match (true) {
                    $graph && ($query['show_graphs'] ?? '') === '1' => 'graphs',
                    ($query['show_hosts'] ?? '') === '1' => $graph ? 'devices' : 'objects',
                    !isset($query['show_hosts']) && (isset($query['paged']) || isset($query['filterd']) || isset($query['rowsd']) || isset($query['host_status']) || isset($query['host_template_id'])) => $graph ? 'devices' : 'objects',
                    !isset($query['show_graphs']) && (isset($query['page']) || isset($query['filter']) || isset($query['rows'])) => $graph ? 'graphs' : 'objects',
                    default => '',
                };
                $name = $prefix . ($panel === '' ? '_criteria' : '_preview');
                if ($panel !== '') {
                    $params += $this->preview($panel, $query);
                }
            } elseif ($action === 'item_edit' && $id > 0) {
                $kind = match ($query['rule_type'] ?? '') {
                    '1' => $graph ? 'device' : null, '2' => $graph ? 'graph' : null,
                    '3' => !$graph ? 'object' : null, '4' => !$graph ? 'tree' : null, default => null,
                };
                if ($kind === null) {
                    throw new \InvalidArgumentException();
                }
                if ($kind === 'tree' && $item > 0 && (($query['show_trees'] ?? '') === '1' || !isset($query['show_trees']) && (isset($query['page']) || isset($query['filter']) || isset($query['rows'])))) {
                    $name = $prefix . '_preview';
                    $params += ['item' => $item] + $this->preview('trees', $query);
                } else {
                    $name = $prefix . ($item > 0 ? '_criterion_edit' : '_criterion_create');
                    $params += ['kind' => $kind];
                    if ($item > 0) {
                        $params['item'] = $item;
                    }
                }
            } elseif ($action === 'remove' && $id > 0) {
                $name = $prefix . '_action';
                $params = ['operation' => 'delete', 'ids' => [$id]];
            } else {
                throw new \InvalidArgumentException();
            }
            return new RedirectResponse($urls->generate($name, $params), 302, RuleCriteriaGate::HEADERS);
        } catch (\InvalidArgumentException) {
            return $gate->message($graph ? 'Invalid Graph Rule selection.' : 'Invalid Tree Rule selection.', 400);
        }
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, int|string>
     */
    private function preview(string $panel, array $query): array
    {
        if ($panel === 'devices' || $panel === 'objects') {
            foreach (['filterd' => 'filter', 'paged' => 'page', 'rowsd' => 'rows'] as $old => $key) {
                if (isset($query[$old])) {
                    $query[$key] = $query[$old];
                }
            }
        }
        $normalized = RulePreviewFilters::from($query)->query();
        return ['panel' => $panel] + array_intersect_key($normalized, $query);
    }
}
