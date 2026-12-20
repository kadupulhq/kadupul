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

/** Confirms, then deletes, one criterion. */
final class RuleCriterionDeleteController
{
    #[Route('/automation/graph-rules/{id}/criteria/{kind}/{item}/delete', name: 'automation_graph_rule_criterion_delete', requirements: ['id' => '[1-9][0-9]{0,9}', 'kind' => 'device|graph', 'item' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[Route('/automation/tree-rules/{id}/criteria/{kind}/{item}/delete', name: 'automation_tree_rule_criterion_delete', requirements: ['id' => '[1-9][0-9]{0,9}', 'kind' => 'object|tree', 'item' => '[1-9][0-9]{0,9}'], defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD', 'POST'])]
    #[IsGranted('KADUPUL_REALM_23')]
    public function __invoke(int $id, string $kind, int $item, Request $request, ConsoleAccess $console, AutomationTemplateAccess $access, RuleCriteriaGate $gate, RuleCriteriaStore $store, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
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
        if ($criterion === null) {
            return $gate->message('Criterion not found.', 404);
        }
        $form = $forms->create(RuleCriterionConfirmType::class, ['revision' => $criterion->revision], [
            'action' => $urls->generate(RuleCriteriaGate::routePrefix($context->kind) . '_criterion_delete', ['id' => $context->rule->id, 'kind' => $context->kind->value, 'item' => $criterion->id]),
            'csrf_token_id' => 'automation_rule_criterion_delete',
        ]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if ($form->isSubmitted()) {
            if ($form->getExtraData() !== []) {
                $form->addError(new FormError($translator->trans('Unexpected fields were submitted.', [], RuleCriteriaGate::DOMAIN)));
            }
            if ($form->isValid()) {
                try {
                    $store->delete($context->actor->id, $context->kind, $context->rule->id, $criterion->id, RuleCriteriaGate::field(RuleCriteriaGate::data($form), 'revision'));
                    return new RedirectResponse($urls->generate(RuleCriteriaGate::routePrefix($context->kind) . '_criteria', ['id' => $context->rule->id, 'criterion' => 'deleted']), 303, RuleCriteriaGate::HEADERS);
                } catch (AutomationTemplateAccessDenied $error) {
                    return $gate->denied($error);
                } catch (\InvalidArgumentException $error) {
                    $form->addError(new FormError($translator->trans($error->getMessage(), [], RuleCriteriaGate::DOMAIN)));
                    $status = RuleCriteriaGate::status($error);
                } catch (\Throwable) {
                    $status = 502;
                    $form->addError(new FormError($translator->trans('Delete outcome is uncertain. Reload the rule before retrying.', [], RuleCriteriaGate::DOMAIN)));
                }
            }
        }
        return new Response($request->isMethod('HEAD') ? '' : $twig->render('automation/rule_criterion_delete.html.twig', [
            'rule' => $context->rule,
            'prefix' => RuleCriteriaGate::routePrefix($context->kind),
            'kind' => $context->kind,
            'criterion' => $criterion,
            'form' => $form->createView(),
        ]), $status, RuleCriteriaGate::HEADERS);
    }
}
