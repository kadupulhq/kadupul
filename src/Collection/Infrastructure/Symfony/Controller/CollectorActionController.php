<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Collection\Infrastructure\Symfony\Controller;

use Kadupul\Collection\Application\Port\CollectorAccess;
use Kadupul\Collection\Application\Port\CollectorEditor;
use Kadupul\Collection\Application\Port\CollectorSynchronizer;
use Kadupul\Collection\Application\Query\CollectorAccessDenied;
use Kadupul\Collection\Domain\CollectorRecord;
use Kadupul\Collection\Infrastructure\Symfony\CollectorRequest;
use Kadupul\Collection\Infrastructure\Symfony\CollectorSelection;
use Kadupul\Collection\Infrastructure\Symfony\Form\CollectorActionType;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Contract\LegacyConfiguration;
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
 * Confirms, then applies, the pollers.php bulk actions: delete, disable,
 * enable, clear statistics, and Full Sync on the Main Data Collector.
 * A GET only shows the confirmation; the write is a POST with a CSRF token.
 */
final readonly class CollectorActionController
{
    #[Route('/data-collection/collectors/actions/{operation}', name: 'collection_collector_action', requirements: ['operation' => 'delete|disable|enable|clear-statistics|sync'], methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(string $operation, Request $request, ConsoleAccess $console, CollectorAccess $access, CollectorEditor $editor, CollectorSynchronizer $synchronizer, LegacyConfiguration $configuration, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return $this->refused(null, $translator);
        }
        try {
            $actor = $access->authorize();
        } catch (\Throwable $error) {
            return $this->refused($error, $translator);
        }
        // pollers.php offered Full Sync only on the Main Data Collector.
        if ($operation === 'sync' && ($configuration->values()['collector_id'] ?? null) !== 1) {
            return CollectorRequest::message('Data Collector synchronization must be initiated from the main Kadupul server.', 409, $translator);
        }
        if (($refused = CollectorRequest::refuseChange($request, $configuration, $translator)) !== null) {
            return $refused;
        }
        try {
            $ids = CollectorSelection::ids($request->query->all()['ids'] ?? null);
        } catch (\InvalidArgumentException $error) {
            return CollectorRequest::message($error->getMessage(), 400, $translator);
        }
        try {
            $selected = $editor->findSelection($ids);
        } catch (\Throwable) {
            return CollectorRequest::unavailable($translator);
        }
        if (count($selected) !== count($ids)) {
            return CollectorRequest::message('One or more selected Data Collectors no longer exist.', 404, $translator);
        }
        $form = $forms->create(CollectorActionType::class, [
            'selection' => json_encode($ids, JSON_THROW_ON_ERROR),
            'revisions' => json_encode(array_map(static fn(CollectorRecord $collector): string => $collector->revision, $selected), JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT),
        ], ['action' => $urls->generate('collection_collector_action', ['operation' => $operation, 'ids' => $ids])]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if ($form->isSubmitted()) {
            if ($form->getExtraData() !== []) {
                $form->addError(new FormError($translator->trans('Unexpected fields were submitted.', [], CollectorRequest::DOMAIN)));
            }
            if ($form->isValid()) {
                try {
                    $data = $form->getData();
                    $revisions = CollectorSelection::revisions($ids, $data['selection'] ?? null, $data['revisions'] ?? null);
                    if ($operation === 'sync') {
                        // Recheck right before the remote writes start; replication has no transaction to recheck in.
                        if ($access->authorize()->id !== $actor->id) {
                            return CollectorRequest::message('Access denied.', 403, $translator);
                        }
                        return $this->synchronized($request, $synchronizer->synchronize($actor->id, $ids), $selected, $twig);
                    }
                    if (!$editor->apply($actor->id, $operation, $ids, $revisions)) {
                        return new Response($request->isMethod('HEAD') ? '' : $twig->render('collection/collector_action_warning.html.twig', ['operation' => $operation]), 200, CollectorRequest::HEADERS);
                    }
                    return new RedirectResponse($urls->generate('admin_collectors'), 303, CollectorRequest::HEADERS);
                } catch (CollectorAccessDenied $error) {
                    return $this->refused($error, $translator);
                } catch (\InvalidArgumentException $error) {
                    $status = str_contains($error->getMessage(), 'changed since') ? 409 : (str_contains($error->getMessage(), 'no longer exist') ? 404 : 422);
                    $form->addError(new FormError($translator->trans($error->getMessage(), [], CollectorRequest::DOMAIN)));
                } catch (\Throwable) {
                    $status = 502;
                    $form->addError(new FormError($translator->trans('The outcome is uncertain. Check the Data Collector list before retrying.', [], CollectorRequest::DOMAIN)));
                }
            }
        }
        return new Response($request->isMethod('HEAD') ? '' : $twig->render('collection/collector_action.html.twig', [
            'operation' => $operation,
            'collectors' => array_values($selected),
            'primary_refused' => isset($selected[1]) && in_array($operation, ['delete', 'disable'], true),
            'form' => $form->createView(),
        ]), $status, CollectorRequest::HEADERS);
    }

    /**
     * A missing sign-in or a refused realm check, or 502 when the check could
     * not finish. Private and plain, so the entry-point classifier reads it as
     * a response.
     */
    private function refused(?\Throwable $error, TranslatorInterface $translator): Response
    {
        if ($error === null || $error instanceof CollectorAccessDenied) {
            return new Response($translator->trans('Access denied.', [], CollectorRequest::DOMAIN), $error?->unauthenticated === false ? 403 : 401, CollectorRequest::HEADERS);
        }
        return new Response($translator->trans('Unable to load the Data Collector. Reload before retrying.', [], CollectorRequest::DOMAIN), 502, CollectorRequest::HEADERS);
    }

    /**
     * Each collector's replication either happened or not; the page says which.
     *
     * @param array{synchronized: list<int>, failed: list<int>, skipped: list<int>} $result
     * @param array<int, CollectorRecord> $selected
     */
    private function synchronized(Request $request, array $result, array $selected, Environment $twig): Response
    {
        return new Response($request->isMethod('HEAD') ? '' : $twig->render('collection/collector_sync_result.html.twig', [
            'synchronized' => self::names($result['synchronized'], $selected),
            'failed' => self::names($result['failed'], $selected),
            'skipped' => self::names($result['skipped'], $selected),
        ]), $result['failed'] === [] ? 200 : 502, CollectorRequest::HEADERS);
    }

    /**
     * @param list<int> $ids
     * @param array<int, CollectorRecord> $selected
     * @return list<string>
     */
    private static function names(array $ids, array $selected): array
    {
        $names = [];
        foreach ($ids as $id) {
            $names[] = $selected[$id]->name();
        }
        return $names;
    }
}
