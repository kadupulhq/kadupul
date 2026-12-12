<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Symfony\Controller;

use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Port\GraphRuleStore;
use Kadupul\Automation\Domain\GraphRule;
use Kadupul\Automation\Domain\GraphRuleChange;
use Kadupul\Automation\Infrastructure\Symfony\Form\GraphRuleType;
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

/** The settings of an automation_graph_rules.php rule; its criteria and previews remain legacy. */
final class GraphRuleEditController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'graph_rule';

    #[Route('/automation/graph-rules/new', name: 'automation_graph_rule_create', methods: ['GET', 'HEAD', 'POST'])]
    public function create(Request $request, ConsoleAccess $console, AutomationTemplateAccess $access, GraphRuleStore $store, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $loaded = AutomationEditSubmission::load($console, $access, self::messages($translator), $store->choices(...));
        if ($loaded instanceof Response) {
            return $loaded;
        }
        [$actorId, $choices] = $loaded;
        return $this->edit($actorId, null, ['name' => '', 'snmp_query_id' => array_key_first($choices['queries']), 'graph_type_id' => null, 'enabled' => false], $choices, $request, $store, $forms, $twig, $urls, $translator);
    }

    #[Route('/automation/graph-rules/{id}/edit', name: 'automation_graph_rule_edit', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD', 'POST'])]
    public function update(int $id, Request $request, ConsoleAccess $console, AutomationTemplateAccess $access, GraphRuleStore $store, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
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
            return new Response($translator->trans('Graph rule not found.', [], self::DOMAIN), 404, self::HEADERS);
        }
        return $this->edit($actorId, $rule, ['name' => $rule->name, 'snmp_query_id' => $rule->snmpQueryId, 'graph_type_id' => $rule->graphTypeId, 'enabled' => $rule->enabled], $choices, $request, $store, $forms, $twig, $urls, $translator);
    }

    /**
     * @param array<string, bool|int|string|null> $settings
     * @param array{queries: array<int, string>, graphTypes: array<int, array{query: int, name: string}>} $choices
     */
    private function edit(int $actorId, ?GraphRule $rule, array $settings, array $choices, Request $request, GraphRuleStore $store, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $form = $forms->create(GraphRuleType::class, $settings + ['revision' => $rule->revision ?? ''], [
            'queries' => $choices['queries'],
            'graph_types' => $choices['graphTypes'],
            'action' => $rule === null ? $urls->generate('automation_graph_rule_create') : $urls->generate('automation_graph_rule_edit', ['id' => $rule->id]),
            'csrf_token_id' => $rule === null ? 'automation_graph_rule_create' : 'automation_graph_rule_edit',
        ]);
        $outcome = AutomationEditSubmission::handle($request, $form, static fn(string $message, array $parameters): string => $translator->trans($message, $parameters, self::DOMAIN), self::messages($translator), function (array $data) use ($actorId, $rule, $store, $urls): Response {
            $change = new GraphRuleChange(
                is_string($data['name'] ?? null) ? $data['name'] : '',
                is_int($data['snmp_query_id'] ?? null) ? $data['snmp_query_id'] : 0,
                is_int($data['graph_type_id'] ?? null) ? $data['graph_type_id'] : 0,
                ($data['enabled'] ?? false) === true,
            );
            $saved = $store->save($actorId, $rule?->id, $change, $rule === null ? null : (is_string($data['revision'] ?? null) ? $data['revision'] : ''));
            // Legacy returned to the rule after saving.
            return new RedirectResponse($urls->generate('automation_graph_rule_edit', ['id' => $saved, 'saved' => 1]), 303, self::HEADERS);
        });
        if ($outcome instanceof Response) {
            return $outcome;
        }
        return AutomationEditSubmission::page($request, $twig, 'automation/graph_rule_edit.html.twig', ['rule' => $rule], $form, $outcome);
    }

    /** @return array{unexpected: string, denied: string, uncertain: string, unavailable: string} this page's fixed messages, in its own domain */
    private static function messages(TranslatorInterface $translator): array
    {
        return [
            'unexpected' => $translator->trans('Unexpected fields were submitted.', [], self::DOMAIN),
            'denied' => $translator->trans('Access denied.', [], self::DOMAIN),
            'uncertain' => $translator->trans('Save outcome is uncertain. Reload before retrying.', [], self::DOMAIN),
            'unavailable' => $translator->trans('Unable to load the graph rule. Reload before retrying.', [], self::DOMAIN),
        ];
    }
}
