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
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The Device Selection and Graph Creation criteria of one graph rule, in the
 * order lib/api_automation.php evaluates them. Device Selection criteria are
 * edited here; Graph Creation criteria keep their legacy screens until their
 * field choices (the Data Query's XML) have a native source.
 */
final class RuleCriteriaController
{
    /** The kinds this screen edits natively; the rest link to the legacy page. */
    private const array NATIVE = [RuleCriteriaKind::DeviceMatch];

    #[Route('/automation/graph-rules/{id}/criteria', name: 'automation_graph_rule_criteria', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    public function graph(int $id, Request $request, ConsoleAccess $console, AutomationTemplateAccess $access, RuleCriteriaGate $gate, RuleCriteriaStore $store, FormFactoryInterface $forms, Environment $twig, TranslatorInterface $translator): Response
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
        $context = $gate->open($actor, RuleCriteriaKind::DeviceMatch->value, $id);
        if ($context instanceof Response) {
            return $context;
        }
        return $this->page($context, [RuleCriteriaKind::DeviceMatch, RuleCriteriaKind::GraphCreation], $request, $gate, $store, $forms, $twig);
    }

    /** @param list<RuleCriteriaKind> $kinds */
    private function page(RuleCriteriaContext $context, array $kinds, Request $request, RuleCriteriaGate $gate, RuleCriteriaStore $store, FormFactoryInterface $forms, Environment $twig): Response
    {
        try {
            $tables = [];
            foreach ($kinds as $kind) {
                $criteria = $store->criteria($kind, $context->rule->id);
                $moves = [];
                if (in_array($kind, self::NATIVE, true)) {
                    foreach ($criteria->items as $item) {
                        $moves[$item->id] = $forms->createNamed('automation_rule_criterion_order_' . $kind->value . '_' . $item->id, RuleCriterionConfirmType::class, ['revision' => $criteria->order])->createView();
                    }
                }
                $tables[] = ['kind' => $kind, 'criteria' => $criteria, 'native' => in_array($kind, self::NATIVE, true), 'moves' => $moves];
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
