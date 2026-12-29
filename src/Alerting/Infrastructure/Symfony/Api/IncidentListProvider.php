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
use Kadupul\Alerting\Application\Query\ListIncidents;
use Kadupul\Platform\Contract\Api\ListRequest;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** @implements ProviderInterface<IncidentList> */
final readonly class IncidentListProvider implements ProviderInterface
{
    public function __construct(private ListIncidents $incidents) {}

    #[\Override]
    public function provide(Operation $operation, array $uriVariables = [], array $context = []): IncidentList
    {
        $request = $context['request'] ?? null;
        $list = ListRequest::fromRequest('incidents', $request instanceof Request ? $request->query->all() : [], $context['mcp_data'] ?? null, ['active']);
        try {
            $page = ($this->incidents)($list->choice('active', ['true' => true, 'false' => false]), $list->window->offset, $list->window->limit);
        } catch (AlertingAccessDenied $error) {
            // The firewall has already accepted the token.
            throw new AccessDeniedHttpException(previous: $error);
        }

        return new IncidentList(array_map(Incident::from(...), $page->rows), $list->window->next($page->hasNext));
    }
}
