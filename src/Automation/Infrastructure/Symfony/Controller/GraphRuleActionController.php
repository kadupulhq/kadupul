<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Symfony\Controller;

use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Port\GraphRuleStore;
use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Domain\GraphRule;
use Kadupul\Automation\Infrastructure\Symfony\Form\GraphRuleActionType;
use Kadupul\Automation\Infrastructure\Symfony\RuleBulkAction;
use Kadupul\Automation\Infrastructure\Symfony\RuleBulkActionSpec;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Confirms, then applies, deleting, duplicating, enabling or disabling the Graph Rules selected on the list. */
final readonly class GraphRuleActionController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'graph_rule';

    #[Route('/automation/graph-rules/actions/{operation}', name: 'automation_graph_rule_action', requirements: ['operation' => 'delete|duplicate|enable|disable'], methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(string $operation, Request $request, ConsoleAccess $console, AutomationTemplateAccess $access, GraphRuleStore $store, RuleBulkAction $action, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], 'graph_rule'), 401, self::HEADERS);
        }
        try {
            $actor = $access->authorize();
        } catch (AutomationTemplateAccessDenied $error) {
            return new Response($translator->trans('Access denied.', [], 'graph_rule'), $error->unauthenticated ? 401 : 403, self::HEADERS);
        } catch (\Throwable) {
            return new Response($translator->trans('Unable to load Graph Rules. Reload before retrying.', [], 'graph_rule'), 502, self::HEADERS);
        }
        return $action->handle($request, $operation, $actor->id, new RuleBulkActionSpec(
            domain: self::DOMAIN,
            route: 'automation_graph_rule_action',
            returnRoute: 'admin_graph_rules',
            formType: GraphRuleActionType::class,
            template: 'automation/graph_rule_action.html.twig',
            duplicate: $operation === 'duplicate',
            nameFormat: GraphRule::NAME_FORMAT,
            maxSelection: GraphRuleStore::MAX_SELECTION,
            find: $store->findRules(...),
            apply: static fn(array $ids, array $revisions, string $nameFormat) => match ($operation) {
                'duplicate' => $store->duplicateRules($actor->id, $ids, $revisions, $nameFormat),
                'enable', 'disable' => $store->setEnabled($actor->id, $ids, $revisions, $operation === 'enable'),
                default => $store->deleteRules($actor->id, $ids, $revisions),
            },
            empty: 'Select at least one Graph Rule.',
            tooMany: 'Select at most 100 Graph Rules at a time.',
            invalid: 'Invalid Graph Rule selection.',
            unexpected: 'Unexpected fields were submitted.',
            missing: 'One or more selected Graph Rules no longer exist.',
            unavailable: 'Unable to load Graph Rules. Reload before retrying.',
            uncertain: match ($operation) {
                'duplicate' => 'Duplicate outcome is uncertain. Check the Graph Rule list before retrying.',
                'enable' => 'Enable outcome is uncertain. Check the Graph Rule list before retrying.',
                'disable' => 'Disable outcome is uncertain. Check the Graph Rule list before retrying.',
                default => 'Delete outcome is uncertain. Check the Graph Rule list before retrying.',
            },
        ));
    }
}
