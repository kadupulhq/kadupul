<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Symfony\Controller;

use Kadupul\Navigation\Application\Query\ViewReferenceDetails;
use Kadupul\Navigation\Application\Port\ReferenceDetailsAccess;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Navigation\Contract\ReferenceView;
use Kadupul\Navigation\Application\Query\AdministrationListDenied;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final readonly class ReferenceDetailsController
{
    #[Route('/references/domain-directory-settings/{id}', name: 'reference_domain_directory_settings', defaults: ['screen' => 'domain-directory-settings'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/references/domain-accounts/{id}', name: 'reference_domain_accounts', defaults: ['screen' => 'domain-accounts'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/references/user-login-history/{id}', name: 'reference_user_login_history', defaults: ['screen' => 'user-login-history'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/references/user-owned-reports/{id}', name: 'reference_user_owned_reports', defaults: ['screen' => 'user-owned-reports'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/references/data-template-output-fields/{id}', name: 'reference_data_template_output_fields', defaults: ['screen' => 'data-template-output-fields'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/references/graph-template-colors/{id}', name: 'reference_graph_template_colors', defaults: ['screen' => 'graph-template-colors'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/references/graph-template-source-definitions/{id}', name: 'reference_graph_template_source_definitions', defaults: ['screen' => 'graph-template-source-definitions'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/references/graph-template-input-bindings/{id}', name: 'reference_graph_template_input_bindings', defaults: ['screen' => 'graph-template-input-bindings'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/references/graph-template-print-formats/{id}', name: 'reference_graph_template_print_formats', defaults: ['screen' => 'graph-template-print-formats'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/references/aggregate-template-color-items/{id}', name: 'reference_aggregate_template_color_items', defaults: ['screen' => 'aggregate-template-color-items'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    public function __invoke(ReferenceView $screen, string $id, Request $request, ConsoleAccess $console, ReferenceDetailsAccess $access, ViewReferenceDetails $view, Environment $twig, TranslatorInterface $translator): Response
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], 'management'), 401, $headers);
        }
        try {
            $access->authorize($screen);
            $result = $view($screen, $request->query->all(), $id);
        } catch (AdministrationListDenied $error) {
            return new Response($translator->trans('Access denied.', [], 'management'), $error->unauthenticated ? 401 : 403, $headers);
        } catch (CatalogParentNotFound) {
            return new Response($translator->trans('Parent record not found.', [], 'management'), 404, $headers);
        } catch (\InvalidArgumentException) {
            return new Response($translator->trans('Invalid list filters.', [], 'management'), 400, $headers);
        } catch (\Throwable) {
            return new Response($translator->trans('Unable to load this list. Reload before retrying.', [], 'management'), 502, $headers);
        }
        return new Response($request->isMethod('HEAD') ? '' : $twig->render('administration/reference_details.html.twig', $result), 200, $headers);
    }
}
