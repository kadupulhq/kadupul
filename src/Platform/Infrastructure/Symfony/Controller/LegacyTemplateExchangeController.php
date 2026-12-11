<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Controller;

use Kadupul\Platform\Domain\TemplateExchange\ExportType;
use Kadupul\Platform\Infrastructure\Symfony\TemplateExchangeGate;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * templates_export.php, templates_import.php and package_import.php land
 * here. Old links open the new pages; old form posts carried no Symfony CSRF
 * token and are refused, so nothing here exports or changes data.
 */
final readonly class LegacyTemplateExchangeController
{
    #[Route('/templates/export/legacy', name: 'platform_template_export_legacy', defaults: ['page' => 'export'], methods: ['GET', 'HEAD', 'POST'])]
    #[Route('/templates/import/legacy', name: 'platform_template_import_legacy', defaults: ['page' => 'template'], methods: ['GET', 'HEAD', 'POST'])]
    #[Route('/templates/packages/legacy', name: 'platform_package_import_legacy', defaults: ['page' => 'package'], methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(Request $request, string $page, TemplateExchangeGate $gate, UrlGeneratorInterface $urls): Response
    {
        $actor = $gate->admit($page === 'export' ? TemplateExchangeGate::EXPORT : TemplateExchangeGate::IMPORT);
        if ($actor instanceof Response) {
            return $actor;
        }
        if ($request->isMethod('POST')) {
            return $gate->refuse('This legacy form has expired. Open the page again and submit a new form.', 409);
        }
        $parameters = [];
        if ($page === 'export') {
            // The type selector reloaded the page with export_type; keep a valid one.
            $type = $request->query->get('export_type');
            if (is_string($type) && ExportType::tryFrom($type) !== null) {
                $parameters['export_type'] = $type;
            }
        }
        $route = match ($page) {
            'export' => 'platform_template_export',
            'template' => 'platform_template_import',
            default => 'platform_package_import',
        };

        return new RedirectResponse($urls->generate($route, $parameters), 302, TemplateExchangeGate::HEADERS);
    }
}
