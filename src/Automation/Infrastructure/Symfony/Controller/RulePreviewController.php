<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Symfony\Controller;

use Kadupul\Automation\Application\Port\AutomationRulePreview;
use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Domain\RulePreviewFilters;
use Kadupul\Automation\Infrastructure\Symfony\RuleCriteriaGate;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Contract\BrowserWorkerAccessDenied;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final class RulePreviewController
{
    #[Route('/automation/graph-rules/{id}/preview/{panel}', name: 'automation_graph_rule_preview', requirements: ['id' => '[1-9][0-9]{0,9}', 'panel' => 'devices|graphs'], defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD'])]
    #[Route('/automation/tree-rules/{id}/preview/{panel}', name: 'automation_tree_rule_preview', requirements: ['id' => '[1-9][0-9]{0,9}', 'panel' => 'objects|trees'], defaults: ['_native_session' => 'console'], methods: ['GET', 'HEAD'])]
    #[IsGranted('KADUPUL_REALM_23')]
    public function __invoke(int $id, string $panel, Request $request, ConsoleAccess $console, AutomationTemplateAccess $access, AutomationRulePreview $preview, RuleCriteriaGate $gate, Environment $twig, TranslatorInterface $translator): Response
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
        try {
            $filters = RulePreviewFilters::from($request->query->all());
        } catch (\InvalidArgumentException) {
            return $gate->message('Invalid list filters.', 400);
        }
        if (($panel === 'trees') !== ($filters->item > 0)) {
            return $gate->message('Invalid list filters.', 400);
        }
        $family = in_array($panel, ['devices', 'graphs'], true) ? 'graph' : 'tree';
        try {
            $page = $preview->read($actor->id, $family, $id, $panel, $filters);
        } catch (BrowserWorkerAccessDenied $error) {
            return $gate->message('Access denied.', $error->sessionEnded() ? 401 : 403);
        } catch (\Throwable) {
            return $gate->message('Unable to load the rule. Reload before retrying.', 502);
        }
        if ($page === null) {
            return $gate->message('Rule not found.', 404);
        }
        return new Response($request->isMethod('HEAD') ? '' : $twig->render('automation/rule_preview.html.twig', [
            'result' => $page, 'id' => $id, 'panel' => $panel, 'filters' => $filters->query(), 'sizes' => array_unique(array_merge(RulePreviewFilters::SIZES, $filters->rows > 0 ? [$filters->rows] : [])),
            'prefix' => 'automation_' . $family . '_rule',
        ]), 200, RuleCriteriaGate::HEADERS);
    }
}
