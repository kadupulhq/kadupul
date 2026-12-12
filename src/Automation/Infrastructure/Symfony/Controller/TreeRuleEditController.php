<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Symfony\Controller;

use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Port\TreeRuleStore;
use Kadupul\Automation\Domain\TreeRule;
use Kadupul\Automation\Domain\TreeRuleChange;
use Kadupul\Automation\Infrastructure\Symfony\Form\TreeRuleType;
use Kadupul\Automation\Infrastructure\Symfony\AutomationEditSubmission;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/** The settings of an automation_tree_rules.php rule; its criteria and previews remain legacy. */
final class TreeRuleEditController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'tree_rule';

    #[Route('/automation/tree-rules/new', name: 'automation_tree_rule_create', methods: ['GET', 'HEAD', 'POST'])]
    public function create(Request $request, ConsoleAccess $console, AutomationTemplateAccess $access, TreeRuleStore $store, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $loaded = AutomationEditSubmission::load($console, $access, self::messages($translator), $store->choices(...));
        if ($loaded instanceof Response) {
            return $loaded;
        }
        [$actorId, $choices] = $loaded;
        return $this->edit($actorId, null, ['name' => '', 'tree_id' => array_key_first($choices['trees']), 'tree_item_id' => 0, 'leaf_type' => 2, 'host_grouping_type' => 1, 'enabled' => false], $choices, $request, $store, $forms, $twig, $urls, $translator);
    }

    #[Route('/automation/tree-rules/{id}/edit', name: 'automation_tree_rule_edit', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD', 'POST'])]
    public function update(int $id, Request $request, ConsoleAccess $console, AutomationTemplateAccess $access, TreeRuleStore $store, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $loaded = AutomationEditSubmission::load($console, $access, self::messages($translator), static function () use ($store, $id): array {
            $rule = $store->find($id);

            return [$rule, $rule === null ? null : $store->choices()];
        });
        if ($loaded instanceof Response) {
            return $loaded;
        }
        [$actorId, [$rule, $choices]] = $loaded;
        if ($rule === null) {
            return new Response($translator->trans('Tree rule not found.', [], self::DOMAIN), 404, self::HEADERS);
        }
        return $this->edit($actorId, $rule, ['name' => $rule->name, 'tree_id' => $rule->treeId, 'tree_item_id' => $rule->treeItemId, 'leaf_type' => $rule->leafType,
            'host_grouping_type' => $rule->hostGroupingType, 'enabled' => $rule->enabled, 'remove_graph_criteria' => false], $choices, $request, $store, $forms, $twig, $urls, $translator);
    }

    /**
     * @param array<string, bool|int|string|null> $settings
     * @param array{trees: array<int, string>, headers: array<int, array{tree: int, title: string, depth: int}>} $choices
     */
    private function edit(int $actorId, ?TreeRule $rule, array $settings, array $choices, Request $request, TreeRuleStore $store, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $form = $forms->create(TreeRuleType::class, $settings + ['revision' => $rule->revision ?? ''], [
            'trees' => $choices['trees'],
            'headers' => $choices['headers'],
            'existing' => $rule !== null,
            'action' => $rule === null ? $urls->generate('automation_tree_rule_create') : $urls->generate('automation_tree_rule_edit', ['id' => $rule->id]),
            'csrf_token_id' => $rule === null ? 'automation_tree_rule_create' : 'automation_tree_rule_edit',
        ]);
        $outcome = AutomationEditSubmission::handle($request, $form, static fn(string $message, array $parameters): string => $translator->trans($message, $parameters, self::DOMAIN), self::messages($translator), function (array $data) use ($actorId, $rule, $store, $urls): Response {
            $change = new TreeRuleChange(
                is_string($data['name'] ?? null) ? $data['name'] : '',
                self::int($data, 'tree_id'),
                self::int($data, 'tree_item_id'),
                self::int($data, 'leaf_type'),
                self::int($data, 'host_grouping_type'),
                ($data['enabled'] ?? false) === true,
                ($data['remove_graph_criteria'] ?? false) === true,
            );
            $saved = $store->save($actorId, $rule?->id, $change, $rule === null ? null : (is_string($data['revision'] ?? null) ? $data['revision'] : ''));
            // Legacy returned to the rule after saving.
            return new RedirectResponse($urls->generate('automation_tree_rule_edit', ['id' => $saved, 'saved' => 1]), 303, self::HEADERS);
        });
        if ($outcome instanceof Response) {
            return $outcome;
        }
        return AutomationEditSubmission::page($request, $twig, 'automation/tree_rule_edit.html.twig', ['rule' => $rule], $form, $outcome);
    }

    /** @param array<string, mixed> $data */
    private static function int(array $data, string $field): int
    {
        // An unselected choice is null; the domain refuses it on its field.
        return is_int($data[$field] ?? null) ? $data[$field] : -1;
    }

    /** @return array{unexpected: string, denied: string, uncertain: string, unavailable: string} this page's fixed messages, in its own domain */
    private static function messages(TranslatorInterface $translator): array
    {
        return [
            'unexpected' => $translator->trans('Unexpected fields were submitted.', [], self::DOMAIN),
            'denied' => $translator->trans('Access denied.', [], self::DOMAIN),
            'uncertain' => $translator->trans('Save outcome is uncertain. Reload before retrying.', [], self::DOMAIN),
            'unavailable' => $translator->trans('Unable to load the tree rule. Reload before retrying.', [], self::DOMAIN),
        ];
    }
}
