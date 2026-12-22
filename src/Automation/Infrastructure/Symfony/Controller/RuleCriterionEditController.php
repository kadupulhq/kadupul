<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Symfony\Controller;

use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Port\RuleCriteriaStore;
use Kadupul\Automation\Application\Port\RuleFieldChoices;
use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Domain\RuleCriteriaKind;
use Kadupul\Automation\Domain\RuleCriterion;
use Kadupul\Automation\Domain\RuleCriterionChange;
use Kadupul\Automation\Domain\RuleCriterionRejected;
use Kadupul\Automation\Domain\RuleOperation;
use Kadupul\Automation\Domain\RuleOperator;
use Kadupul\Automation\Infrastructure\Symfony\Form\RuleCriterionType;
use Kadupul\Automation\Infrastructure\Symfony\RuleCriteriaContext;
use Kadupul\Automation\Infrastructure\Symfony\RuleCriteriaGate;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/** Adds or edits one graph or tree rule criterion. */
final class RuleCriterionEditController
{
    #[Route('/automation/graph-rules/{id}/criteria/{kind}/new', name: 'automation_graph_rule_criterion_create', requirements: ['id' => '[1-9][0-9]{0,9}', 'kind' => 'device|graph'], defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[Route('/automation/tree-rules/{id}/criteria/{kind}/new', name: 'automation_tree_rule_criterion_create', requirements: ['id' => '[1-9][0-9]{0,9}', 'kind' => 'object|tree'], defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_23')]
    public function create(int $id, string $kind, Request $request, ConsoleAccess $console, AutomationTemplateAccess $access, RuleCriteriaGate $gate, RuleCriteriaStore $store, RuleFieldChoices $choices, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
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
        $context = $gate->open($actor, $kind, $id);
        return $context instanceof Response ? $context : $this->edit($context, null, $request, $gate, $store, $choices, $forms, $twig, $urls, $translator);
    }

    #[Route('/automation/graph-rules/{id}/criteria/{kind}/{item}/edit', name: 'automation_graph_rule_criterion_edit', requirements: ['id' => '[1-9][0-9]{0,9}', 'kind' => 'device|graph', 'item' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[Route('/automation/tree-rules/{id}/criteria/{kind}/{item}/edit', name: 'automation_tree_rule_criterion_edit', requirements: ['id' => '[1-9][0-9]{0,9}', 'kind' => 'object|tree', 'item' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_23')]
    public function update(int $id, string $kind, int $item, Request $request, ConsoleAccess $console, AutomationTemplateAccess $access, RuleCriteriaGate $gate, RuleCriteriaStore $store, RuleFieldChoices $choices, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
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
        $context = $gate->open($actor, $kind, $id);
        if ($context instanceof Response) {
            return $context;
        }
        try {
            $criterion = $store->find($context->kind, $context->rule->id, $item);
        } catch (\Throwable) {
            return $gate->message('Unable to load the rule. Reload before retrying.', 502);
        }
        return $criterion === null ? $gate->message('Criterion not found.', 404) : $this->edit($context, $criterion, $request, $gate, $store, $choices, $forms, $twig, $urls, $translator);
    }

    private function edit(RuleCriteriaContext $context, ?RuleCriterion $criterion, Request $request, RuleCriteriaGate $gate, RuleCriteriaStore $store, RuleFieldChoices $choices, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $kind = $context->kind;
        try {
            $fields = $choices->choices($kind, $context->rule);
        } catch (\Throwable) {
            return $gate->message('Unable to load the rule. Reload before retrying.', 502);
        }
        $stored = $criterion?->value('field') ?? '';
        if ($stored !== '' && $kind->permitsField($stored) && !array_key_exists($stored, $fields)) {
            // An item saved before its field was dropped from the offered columns stays editable, as the legacy form's "Unknown" entry did.
            $fields = [$stored => $translator->trans('Unknown: %field%', ['%field%' => $stored], RuleCriteriaGate::DOMAIN)] + $fields;
        }
        $route = RuleCriteriaGate::routePrefix($kind);
        $tree = $kind === RuleCriteriaKind::TreeCreation;
        if ($tree && isset($fields[0])) {
            $fields[0] = $translator->trans('Fixed String', [], RuleCriteriaGate::DOMAIN);
        }
        $initial = $tree ? [
            'field' => $stored !== '' ? $stored : '0',
            'sort_type' => $criterion === null ? 1 : (int) $criterion->value('sort_type'),
            'propagate_changes' => $criterion?->value('propagate_changes') === 'on',
            'search_pattern' => $criterion?->value('search_pattern') ?? '',
            'replace_pattern' => $criterion?->value('replace_pattern') ?? '',
        ] : [
            'operation' => RuleOperation::tryFrom((int) ($criterion?->value('operation') ?? 0)) ?? RuleOperation::None,
            'field' => $stored,
            'operator' => RuleOperator::tryFrom((int) ($criterion?->value('operator') ?? 0)) ?? RuleOperator::None,
            'pattern' => $criterion?->value('pattern') ?? '',
        ];
        $initial['revision'] = $criterion->revision ?? '';
        $form = $forms->create(RuleCriterionType::class, $initial, [
            'tree_creation' => $tree,
            'fields' => $fields,
            'action' => $criterion === null
                ? $urls->generate($route . '_criterion_create', ['id' => $context->rule->id, 'kind' => $kind->value])
                : $urls->generate($route . '_criterion_edit', ['id' => $context->rule->id, 'kind' => $kind->value, 'item' => $criterion->id]),
        ]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if ($form->isSubmitted()) {
            if ($form->getExtraData() !== []) {
                $form->addError(new FormError($translator->trans('Unexpected fields were submitted.', [], RuleCriteriaGate::DOMAIN)));
            }
            if ($form->isValid()) {
                $data = RuleCriteriaGate::data($form);
                try {
                    $change = $tree ? RuleCriterionChange::treeCreation(
                        RuleCriteriaGate::field($data, 'field'),
                        is_int($data['sort_type']) ? $data['sort_type'] : -1,
                        $data['propagate_changes'] === true,
                        RuleCriteriaGate::field($data, 'search_pattern'),
                        RuleCriteriaGate::field($data, 'replace_pattern'),
                    ) : RuleCriterionChange::selection(
                        $kind,
                        $data['operation'] instanceof RuleOperation ? $data['operation'] : RuleOperation::None,
                        RuleCriteriaGate::field($data, 'field'),
                        $data['operator'] instanceof RuleOperator ? $data['operator'] : RuleOperator::None,
                        RuleCriteriaGate::field($data, 'pattern'),
                    );
                    $change->requireField();
                    $store->save($context->actor->id, $kind, $context->rule, $criterion?->id, $change, $criterion === null ? null : RuleCriteriaGate::field($data, 'revision'));
                    // Legacy returned to the rule after saving a criterion.
                    return new RedirectResponse($urls->generate($route . '_criteria', ['id' => $context->rule->id, 'criterion' => 'saved']), 303, RuleCriteriaGate::HEADERS);
                } catch (AutomationTemplateAccessDenied $error) {
                    return $gate->denied($error);
                } catch (RuleCriterionRejected $error) {
                    $target = $error->field !== null && $form->has($error->field) ? $form->get($error->field) : $form;
                    $target->addError(new FormError($translator->trans($error->getMessage(), $error->parameters, RuleCriteriaGate::DOMAIN)));
                } catch (\InvalidArgumentException $error) {
                    $form->addError(new FormError($translator->trans($error->getMessage(), [], RuleCriteriaGate::DOMAIN)));
                    $status = RuleCriteriaGate::status($error);
                } catch (\Throwable) {
                    $status = 502;
                    $form->addError(new FormError($translator->trans('Save outcome is uncertain. Reload before retrying.', [], RuleCriteriaGate::DOMAIN)));
                }
            }
        }
        return new Response($request->isMethod('HEAD') ? '' : $twig->render('automation/rule_criterion_edit.html.twig', [
            'rule' => $context->rule,
            'prefix' => RuleCriteriaGate::routePrefix($context->kind),
            'kind' => $kind,
            'criterion' => $criterion,
            'form' => $form->createView(),
        ]), $status, RuleCriteriaGate::HEADERS);
    }
}
