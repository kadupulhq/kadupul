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
use Kadupul\Automation\Infrastructure\Symfony\Form\RuleCriterionConfirmType;
use Kadupul\Automation\Infrastructure\Symfony\RuleCriteriaGate;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Moves one criterion up or down its list. */
final class RuleCriterionMoveController
{
    #[Route('/automation/graph-rules/{id}/criteria/{kind}/{item}/move/{direction}', name: 'automation_graph_rule_criterion_move', requirements: ['id' => '[1-9][0-9]{0,9}', 'kind' => 'device|graph', 'item' => '[1-9][0-9]{0,9}', 'direction' => 'up|down'], defaults: ['_native_session' => 'console'], methods: ['POST'])]
    #[Route('/automation/tree-rules/{id}/criteria/{kind}/{item}/move/{direction}', name: 'automation_tree_rule_criterion_move', requirements: ['id' => '[1-9][0-9]{0,9}', 'kind' => 'object|tree', 'item' => '[1-9][0-9]{0,9}', 'direction' => 'up|down'], defaults: ['_native_session' => 'console'], methods: ['POST'])]
    #[IsGranted('KADUPUL_REALM_23')]
    public function __invoke(int $id, string $kind, int $item, string $direction, Request $request, ConsoleAccess $console, AutomationTemplateAccess $access, RuleCriteriaGate $gate, RuleCriteriaStore $store, FormFactoryInterface $forms, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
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
        $form = $forms->createNamed('automation_rule_criterion_order_' . $context->kind->value . '_' . $item, RuleCriterionConfirmType::class);
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            return $gate->message('Invalid criteria order.', 422);
        }
        try {
            $store->move($context->actor->id, $context->kind, $context->rule->id, $item, $direction === 'up' ? -1 : 1, RuleCriteriaGate::field(RuleCriteriaGate::data($form), 'revision'));
            return new RedirectResponse($urls->generate(RuleCriteriaGate::routePrefix($context->kind) . '_criteria', ['id' => $context->rule->id, 'criterion' => 'moved']), 303, RuleCriteriaGate::HEADERS);
        } catch (AutomationTemplateAccessDenied $error) {
            return $gate->denied($error);
        } catch (\InvalidArgumentException $error) {
            return $gate->message($error->getMessage(), RuleCriteriaGate::status($error));
        } catch (\Throwable) {
            return $gate->message('Move outcome is uncertain. Reload before retrying.', 502);
        }
    }
}
