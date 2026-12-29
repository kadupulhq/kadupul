<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Controller;

use Symfony\AI\McpBundle\Controller\McpController as ServerController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Runs the MCP server for a signed-in token (ADR 0016). The api firewall already
 * requires one; this repeats it, as ApiResourceController does. Each tool then
 * decides what the account may read.
 */
#[AsController]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final readonly class McpController
{
    public function __construct(
        #[Autowire(service: 'mcp.server.kadupul.controller')]
        private ServerController $server,
    ) {}

    public function __invoke(Request $request): Response
    {
        return $this->server->handle($request);
    }
}
