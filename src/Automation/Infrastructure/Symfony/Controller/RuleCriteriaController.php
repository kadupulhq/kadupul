<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Symfony\Controller;

use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Port\RuleCriteriaStore;
use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Domain\RuleCriteriaKind;
use Kadupul\Automation\Domain\RuleOperation;
use Kadupul\Automation\Domain\RuleOperator;
use Kadupul\Automation\Infrastructure\Symfony\Form\RuleCriterionConfirmType;
use Kadupul\Automation\Infrastructure\Symfony\RuleCriteriaContext;
use Kadupul\Automation\Infrastructure\Symfony\RuleCriteriaGate;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/** The two ordered criterion lists of an automation graph or tree rule. */
final class RuleCriteriaController
{
    #[Route('/automation/graph-rules/{id}/criteria', name: 'automation_graph_rule_criteria', requirements: ['id' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD'])]
    #[Route('/automation/tree-rules/{id}/criteria', name: 'automation_tree_rule_criteria', requirements: ['id' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console', 'family' => 'tree'], methods: ['GET', 'HEAD'])]
    #[IsGranted('KADUPUL_REALM_23')]
    public function __invoke(int $id, Request $request, ConsoleAccess $console, AutomationTemplateAccess $access, RuleCriteriaGate $gate, RuleCriteriaStore $store, FormFactoryInterface $forms, Environment $twig, TranslatorInterface $translator, string $family = 'graph'): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], RuleCriteriaGate::DOMAIN), 401, RuleCriteriaGate::HEADERS);
        }
        try {
            $actor = $access->authorize();
        } catch (AutomationTemplateAccessDenied $error) {
            return new Response($translator->trans('Access denied.', [], RuleCriteriaGate::DOMAIN), $error->unauthenticated ? 401 : 403, RuleCriteriaGate::HEADERS);
        } catch (\Throwable) {
            return new Response($translator->trans('Unable to load the rule. Reload before retrying.', [], RuleCriteriaGate::DOMAIN), 502, RuleCriteriaGate::HEADERS);
        }
        $kinds = $family === 'tree' ? [RuleCriteriaKind::ObjectMatch, RuleCriteriaKind::TreeCreation] : [RuleCriteriaKind::DeviceMatch, RuleCriteriaKind::GraphCreation];
        $context = $gate->open($actor, $kinds[0]->value, $id);
        if ($context instanceof Response) {
            return $context;
        }
        return $this->page($context, $kinds, $request, $gate, $store, $forms, $twig);
    }

    /** @param list<RuleCriteriaKind> $kinds */
    private function page(RuleCriteriaContext $context, array $kinds, Request $request, RuleCriteriaGate $gate, RuleCriteriaStore $store, FormFactoryInterface $forms, Environment $twig): Response
    {
        try {
            $tables = [];
            foreach ($kinds as $kind) {
                $criteria = $store->criteria($kind, $context->rule->id);
                $moves = [];
                foreach ($criteria->items as $item) {
                    $moves[$item->id] = $forms->createNamed('automation_rule_criterion_order_' . $kind->value . '_' . $item->id, RuleCriterionConfirmType::class, ['revision' => $criteria->order])->createView();
                }
                $tables[] = ['kind' => $kind, 'criteria' => $criteria, 'moves' => $moves];
            }
        } catch (\Throwable) {
            return $gate->message('Unable to load the rule. Reload before retrying.', 502);
        }
        return new Response($request->isMethod('HEAD') ? '' : $twig->render('automation/rule_criteria.html.twig', [
            'rule' => $context->rule,
            'prefix' => RuleCriteriaGate::routePrefix($context->kind),
            'tables' => $tables,
            'operations' => self::labels(RuleOperation::cases()),
            'operators' => self::labels(RuleOperator::cases()),
            // Read without InputBag::get(), which throws on arrays.
            'notice' => self::notice($request->query->all()['criterion'] ?? null),
        ]), 200, RuleCriteriaGate::HEADERS);
    }

    /**
     * @param list<RuleOperation|RuleOperator> $cases
     * @return array<int, string> stored value => label
     */
    private static function labels(array $cases): array
    {
        $labels = [];
        foreach ($cases as $case) {
            $labels[$case->value] = $case->label();
        }
        return $labels;
    }

    private static function notice(mixed $value): ?string
    {
        return in_array($value, ['saved', 'moved', 'deleted'], true) ? $value : null;
    }
}
