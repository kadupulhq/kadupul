<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Controller;

use ApiPlatform\Symfony\Controller\MainController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Serves every resource operation of the REST API. The api firewall already
 * requires a token; this repeats it on the route. Each use case then checks
 * what the account may see.
 */
#[AsController]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final readonly class ApiResourceController
{
    public function __construct(
        #[Autowire(service: 'api_platform.symfony.main_controller')]
        private MainController $operations,
    ) {}

    public function __invoke(Request $request): Response
    {
        // API Platform cannot read an empty header. It means the same as none.
        if (trim((string) $request->headers->get('Accept')) === '') {
            $request->headers->remove('Accept');
        }

        return ($this->operations)($request);
    }
}
