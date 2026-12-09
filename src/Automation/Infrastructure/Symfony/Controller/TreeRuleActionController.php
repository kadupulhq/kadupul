<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Symfony\Controller;

use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Port\TreeRuleStore;
use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Domain\TreeRule;
use Kadupul\Automation\Infrastructure\Symfony\Form\TreeRuleActionType;
use Kadupul\Automation\Infrastructure\Symfony\RuleBulkAction;
use Kadupul\Automation\Infrastructure\Symfony\RuleBulkActionSpec;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Confirms, then applies, deleting, duplicating, enabling or disabling the Tree Rules selected on the list. */
final readonly class TreeRuleActionController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'tree_rule';

    #[Route('/automation/tree-rules/actions/{operation}', name: 'automation_tree_rule_action', requirements: ['operation' => 'delete|duplicate|enable|disable'], methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(string $operation, Request $request, ConsoleAccess $console, AutomationTemplateAccess $access, TreeRuleStore $store, RuleBulkAction $action, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], 'tree_rule'), 401, self::HEADERS);
        }
        try {
            $actor = $access->authorize();
        } catch (AutomationTemplateAccessDenied $error) {
            return new Response($translator->trans('Access denied.', [], 'tree_rule'), $error->unauthenticated ? 401 : 403, self::HEADERS);
        } catch (\Throwable) {
            return new Response($translator->trans('Unable to load Tree Rules. Reload before retrying.', [], 'tree_rule'), 502, self::HEADERS);
        }
        return $action->handle($request, $operation, $actor->id, new RuleBulkActionSpec(
            domain: self::DOMAIN,
            route: 'automation_tree_rule_action',
            returnRoute: 'admin_tree_rules',
            formType: TreeRuleActionType::class,
            template: 'automation/tree_rule_action.html.twig',
            duplicate: $operation === 'duplicate',
            nameFormat: TreeRule::NAME_FORMAT,
            maxSelection: TreeRuleStore::MAX_SELECTION,
            find: $store->findRules(...),
            apply: static fn(array $ids, array $revisions, string $nameFormat) => match ($operation) {
                'duplicate' => $store->duplicateRules($actor->id, $ids, $revisions, $nameFormat),
                'enable', 'disable' => $store->setEnabled($actor->id, $ids, $revisions, $operation === 'enable'),
                default => $store->deleteRules($actor->id, $ids, $revisions),
            },
            empty: 'Select at least one Tree Rule.',
            tooMany: 'Select at most 100 Tree Rules at a time.',
            invalid: 'Invalid Tree Rule selection.',
            unexpected: 'Unexpected fields were submitted.',
            missing: 'One or more selected Tree Rules no longer exist.',
            unavailable: 'Unable to load Tree Rules. Reload before retrying.',
            uncertain: match ($operation) {
                'duplicate' => 'Duplicate outcome is uncertain. Check the Tree Rule list before retrying.',
                'enable' => 'Enable outcome is uncertain. Check the Tree Rule list before retrying.',
                'disable' => 'Disable outcome is uncertain. Check the Tree Rule list before retrying.',
                default => 'Delete outcome is uncertain. Check the Tree Rule list before retrying.',
            },
        ));
    }
}
