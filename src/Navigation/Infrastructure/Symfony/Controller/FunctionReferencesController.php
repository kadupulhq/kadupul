<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Symfony\Controller;

use Kadupul\Navigation\Application\Query\ViewFunctionReferences;
use Kadupul\Navigation\Application\Port\FunctionReferenceAccess;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Navigation\Contract\FunctionReferenceView;
use Kadupul\Navigation\Application\Query\AdministrationListDenied;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

final readonly class FunctionReferencesController
{
    #[Route('/function-references/graph-template-cdefs/{id}', name: 'function_reference_graph_template_cdefs', defaults: ['screen' => 'graph-template-cdefs'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/function-references/graph-template-vdefs/{id}', name: 'function_reference_graph_template_vdefs', defaults: ['screen' => 'graph-template-vdefs'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/function-references/device-template-cdefs/{id}', name: 'function_reference_device_template_cdefs', defaults: ['screen' => 'device-template-cdefs'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/function-references/device-template-vdefs/{id}', name: 'function_reference_device_template_vdefs', defaults: ['screen' => 'device-template-vdefs'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/function-references/data-template-cdefs/{id}', name: 'function_reference_data_template_cdefs', defaults: ['screen' => 'data-template-cdefs'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/function-references/data-template-vdefs/{id}', name: 'function_reference_data_template_vdefs', defaults: ['screen' => 'data-template-vdefs'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/function-references/query-cdefs/{id}', name: 'function_reference_query_cdefs', defaults: ['screen' => 'query-cdefs'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/function-references/query-vdefs/{id}', name: 'function_reference_query_vdefs', defaults: ['screen' => 'query-vdefs'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/function-references/aggregate-base-cdefs/{id}', name: 'function_reference_aggregate_base_cdefs', defaults: ['screen' => 'aggregate-base-cdefs'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    #[Route('/function-references/aggregate-override-cdefs/{id}', name: 'function_reference_aggregate_override_cdefs', defaults: ['screen' => 'aggregate-override-cdefs'], requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    public function __invoke(FunctionReferenceView $screen, string $id, Request $request, ConsoleAccess $console, FunctionReferenceAccess $access, ViewFunctionReferences $view, Environment $twig, TranslatorInterface $translator): Response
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
        return new Response($request->isMethod('HEAD') ? '' : $twig->render('administration/function_references.html.twig', $result), 200, $headers);
    }
}
