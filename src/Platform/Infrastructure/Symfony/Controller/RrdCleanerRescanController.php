<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Controller;

use Kadupul\Platform\Application\Port\RrdCleanerStore;
use Kadupul\Platform\Application\Port\RrdFileInventory;
use Kadupul\Platform\Infrastructure\Symfony\Form\RrdCleanerConfirmType;
use Kadupul\Platform\Infrastructure\Symfony\RrdCleanerGate;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Rebuilds the list of unused RRD files. The rebuild also empties the
 * pending queue, as rrdcleaner.php's rescan did, so it needs a confirmed
 * POST; a GET only shows the confirmation.
 */
final readonly class RrdCleanerRescanController
{
    #[Route('/utilities/rrd-cleaner/rescan', name: 'platform_rrd_cleaner_rescan', methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(Request $request, RrdCleanerGate $gate, RrdCleanerStore $store, RrdFileInventory $inventory, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $actor = $gate->admit();
        if ($actor instanceof Response) {
            return $actor;
        }
        if ($request->query->all() !== []) {
            return $gate->refuse('Invalid RRD Cleaner filters.', 400);
        }
        $form = $forms->create(RrdCleanerConfirmType::class, ['selection' => 'rescan'], ['action' => $urls->generate('platform_rrd_cleaner_rescan')]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if ($form->isSubmitted()) {
            if ($form->getExtraData() !== [] || $form->get('selection')->getData() !== 'rescan') {
                $form->addError(new FormError($translator->trans('Unexpected fields were submitted.', [], 'rrd_cleaner')));
            } elseif ($form->isValid()) {
                try {
                    // The listing streams into the store's 400-row inserts, as rrdcleaner.php's
                    // did, so memory does not grow with the RRA directory. The scan runs inside
                    // the store's transaction: a listing that fails part way rolls back and
                    // leaves the previous list and queue in place.
                    $scanned = $store->replaceScan($actor, $inventory->files());
                    return new RedirectResponse($urls->generate('platform_rrd_cleaner', ['clear' => '1', 'scanned' => $scanned]), 303, RrdCleanerGate::HEADERS);
                } catch (\Throwable) {
                    $status = 502;
                    $form->addError(new FormError($translator->trans('The rescan did not complete; the previous list and queue are unchanged.', [], 'rrd_cleaner')));
                }
            }
        }
        return new Response($request->isMethod('HEAD') ? '' : $twig->render('platform/rrd_cleaner_confirm.html.twig', [
            'operation' => 'rescan',
            'all' => true,
            'count' => 0,
            'files' => [],
            'form' => $form->createView(),
            'supported' => true,
        ]), $status, RrdCleanerGate::HEADERS);
    }
}
