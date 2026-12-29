<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Alerting\Infrastructure\Symfony\Api;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Kadupul\Alerting\Application\Query\AlertingAccessDenied;
use Kadupul\Alerting\Application\Query\ListRules;
use Kadupul\Platform\Contract\Api\ListRequest;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** @implements ProviderInterface<AlertRuleList> */
final readonly class AlertRuleListProvider implements ProviderInterface
{
    public function __construct(private ListRules $rules) {}

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): AlertRuleList
    {
        $request = $context['request'] ?? null;
        $list = ListRequest::fromRequest('alertRules', $request instanceof Request ? $request->query->all() : [], $context['mcp_data'] ?? null, []);
        try {
            $page = ($this->rules)($list->window->offset, $list->window->limit);
        } catch (AlertingAccessDenied $error) {
            // The firewall has already accepted the token.
            throw new AccessDeniedHttpException(previous: $error);
        }

        return new AlertRuleList(array_map(AlertRule::from(...), $page->rows), $list->window->next($page->hasNext));
    }
}
