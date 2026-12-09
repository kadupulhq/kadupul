<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Controller;

use Kadupul\Platform\Application\Port\RrdCleanerStore;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanupAction;
use Kadupul\Platform\Domain\RrdCleaner\RrdCleanupUnsupported;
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
 * Queues unused RRD files for poller_maintenance.php to delete or archive:
 * the selected ones, or with all=1 every one the last scan recorded. GET
 * only confirms; the queue changes on a POST with a valid CSRF token.
 */
final readonly class RrdCleanerActionController
{
    #[Route('/utilities/rrd-cleaner/actions/{operation}', name: 'platform_rrd_cleaner_action', requirements: ['operation' => 'delete|archive'], methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(string $operation, Request $request, RrdCleanerGate $gate, RrdCleanerStore $store, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $actor = $gate->admit();
        if ($actor instanceof Response) {
            return $actor;
        }
        $action = RrdCleanupAction::fromOperation($operation);
        try {
            [$all, $ids] = self::selection($request->query->all());
            $files = $all ? [] : $store->findUnused($ids);
            $count = $all ? $store->countUnused() : count($files);
            $supported = $store->cleanupSupported();
        } catch (\InvalidArgumentException) {
            return $gate->refuse('Invalid RRD Cleaner selection. Select between 1 and %max% listed files.', 400, ['%max%' => RrdCleanerStore::MAX_SELECTION]);
        } catch (\Throwable) {
            return $gate->refuse('Unable to load the RRD Cleaner. Reload before retrying.', 502);
        }
        if (!$all && $files === []) {
            return $gate->refuse('The selected RRD files are no longer listed. Rescan or reload the list.', 404);
        }
        $selection = $all ? 'all' : json_encode(array_keys($files), JSON_THROW_ON_ERROR);
        $form = $forms->create(RrdCleanerConfirmType::class, ['selection' => $selection], [
            'action' => $urls->generate('platform_rrd_cleaner_action', $all ? ['operation' => $operation, 'all' => '1'] : ['operation' => $operation, 'ids' => array_keys($files)]),
        ]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if (!$supported) {
            $status = 409;
            $form->addError(new FormError($translator->trans(RrdCleanupUnsupported::MESSAGE, [], 'rrd_cleaner')));
        }
        if ($form->isSubmitted() && $supported) {
            if ($form->getExtraData() !== []) {
                $form->addError(new FormError($translator->trans('Unexpected fields were submitted.', [], 'rrd_cleaner')));
            } elseif ($form->get('selection')->getData() !== $selection) {
                $status = 409;
                $form->addError(new FormError($translator->trans('The listed RRD files changed since this form was opened. Review the list and confirm again.', [], 'rrd_cleaner')));
            } elseif ($form->isValid()) {
                try {
                    $queued = $all ? $store->queueAll($actor, $action) : $store->queue($actor, $action, array_keys($files));
                    return new RedirectResponse($urls->generate('platform_rrd_cleaner', ['queued' => $queued]), 303, RrdCleanerGate::HEADERS);
                } catch (RrdCleanupUnsupported) {
                    $status = 409;
                    $form->addError(new FormError($translator->trans(RrdCleanupUnsupported::MESSAGE, [], 'rrd_cleaner')));
                } catch (\Throwable) {
                    // A revoked realm surfaces here too: nothing was queued.
                    $status = 502;
                    $form->addError(new FormError($translator->trans('The queue outcome is uncertain. Check the RRD Cleaner list before retrying.', [], 'rrd_cleaner')));
                }
            }
        }
        return new Response($request->isMethod('HEAD') ? '' : $twig->render('platform/rrd_cleaner_confirm.html.twig', [
            'operation' => $operation,
            'all' => $all,
            'count' => $count,
            'files' => array_values($files),
            'form' => $form->createView(),
            'supported' => $supported,
        ]), $status, RrdCleanerGate::HEADERS);
    }

    /**
     * all=1, or ids[] of at most MAX_SELECTION positive integers.
     *
     * @param array<array-key, mixed> $query
     * @return array{bool, list<int>}
     */
    private static function selection(array $query): array
    {
        if (array_diff(array_keys($query), ['ids', 'all']) !== [] || (isset($query['ids']) === isset($query['all']))) {
            throw new \InvalidArgumentException('Invalid RRD Cleaner selection.');
        }
        if (isset($query['all'])) {
            if ($query['all'] !== '1') {
                throw new \InvalidArgumentException('Invalid RRD Cleaner selection.');
            }
            return [true, []];
        }
        $raw = $query['ids'];
        if (!is_array($raw) || $raw === [] || !array_is_list($raw) || count($raw) > RrdCleanerStore::MAX_SELECTION) {
            throw new \InvalidArgumentException('Invalid RRD Cleaner selection.');
        }
        $ids = [];
        foreach ($raw as $id) {
            if (!is_string($id) || preg_match('/\A[1-9][0-9]{0,9}\z/D', $id) !== 1 || (int) $id > 4294967295) {
                throw new \InvalidArgumentException('Invalid RRD Cleaner selection.');
            }
            $ids[] = (int) $id;
        }
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_NUMERIC);
        return [false, $ids];
    }
}
