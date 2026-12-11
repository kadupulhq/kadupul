<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Symfony;

use Kadupul\Automation\Application\Port\RuleCriteriaStore;
use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Domain\RuleCriteriaKind;
use Kadupul\IdentityAccess\Contract\Actor;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What every criteria screen shares once its action has authenticated and
 * authorized the account (the checks stay in each action, where the entry-point
 * classifier reads them): finding the rule, and the answers a stopped request
 * gets.
 */
final readonly class RuleCriteriaGate
{
    public const array HEADERS = ['Cache-Control' => 'private, no-store'];
    public const string DOMAIN = 'automation_rule';

    public function __construct(private RuleCriteriaStore $store, private TranslatorInterface $translator) {}

    /** Finds the rule for an actor the screen already authenticated and authorized. */
    public function open(Actor $actor, string $kind, int $ruleId): RuleCriteriaContext|Response
    {
        try {
            $kind = RuleCriteriaKind::from($kind);
            $rule = $this->store->rule($kind, $ruleId);
        } catch (\Throwable) {
            return $this->message('Unable to load the rule. Reload before retrying.', 502);
        }
        return $rule === null ? $this->message('Rule not found.', 404) : new RuleCriteriaContext($actor, $kind, $rule);
    }

    public function message(string $message, int $status): Response
    {
        return new Response($this->translator->trans($message, [], self::DOMAIN), $status, self::HEADERS);
    }

    public function denied(AutomationTemplateAccessDenied $error): Response
    {
        return $this->message('Access denied.', $error->unauthenticated ? 401 : 403);
    }

    /** The route name stem of the rule pages that serve a kind of criteria, for example automation_graph_rule. */
    public static function routePrefix(RuleCriteriaKind $kind): string
    {
        return $kind->isGraphRule() ? 'automation_graph_rule' : 'automation_tree_rule';
    }

    /** The status a refused write answers: a stale form conflicts, a missing record is gone, anything else is unprocessable. */
    public static function status(\InvalidArgumentException $error): int
    {
        return str_contains($error->getMessage(), 'changed since') ? 409 : (str_contains($error->getMessage(), 'not found') ? 404 : 422);
    }

    /**
     * @template T
     * @param FormInterface<T> $form
     * @return array<string, mixed>
     */
    public static function data(FormInterface $form): array
    {
        $data = $form->getData();
        if (!is_array($data)) {
            throw new \UnexpectedValueException('The submitted form has no data.');
        }
        $fields = [];
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $fields[$key] = $value;
            }
        }
        return $fields;
    }

    /** @param array<string, mixed> $data */
    public static function field(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? $data[$key] : '';
    }
}
