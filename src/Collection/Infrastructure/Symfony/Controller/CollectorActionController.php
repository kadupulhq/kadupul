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
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'collector';

    #[Route('/data-collection/collectors/actions/{operation}', name: 'collection_collector_action', requirements: ['operation' => 'delete|disable|enable|clear-statistics|sync'], methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(string $operation, Request $request, ConsoleAccess $console, CollectorAccess $access, CollectorEditor $editor, CollectorSynchronizer $synchronizer, LegacyConfiguration $configuration, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], 'collector'), 401, self::HEADERS);
        }
        try {
            $actor = $access->authorize();
        } catch (CollectorAccessDenied $error) {
            return new Response($translator->trans('Access denied.', [], 'collector'), $error->unauthenticated ? 401 : 403, self::HEADERS);
        } catch (\Throwable) {
            return new Response($translator->trans('Unable to load the Data Collector. Reload before retrying.', [], 'collector'), 502, self::HEADERS);
        }
        // pollers.php offered Full Sync only on the Main Data Collector.
        if ($operation === 'sync' && ($configuration->values()['collector_id'] ?? null) !== 1) {
            return self::message('Data Collector synchronization must be initiated from the main Kadupul server.', 409, $translator);
        }
        // The poller table is replicated from the primary, and the audited write runs only there.
        if ($request->isMethod('POST') && ($configuration->values()['collector_id'] ?? null) !== 1) {
            return self::message('Data Collectors can only be changed on the Main Data Collector.', 409, $translator);
        }
        try {
            $ids = CollectorSelection::ids($request->query->all()['ids'] ?? null);
        } catch (\InvalidArgumentException $error) {
            return self::message($error->getMessage(), 400, $translator);
        }
        try {
            $selected = $editor->findSelection($ids);
        } catch (\Throwable) {
            return new Response($translator->trans('Unable to load the Data Collector. Reload before retrying.', [], 'collector'), 502, self::HEADERS);
        }
        if (count($selected) !== count($ids)) {
            return self::message('One or more selected Data Collectors no longer exist.', 404, $translator);
        }
        $form = $forms->create(CollectorActionType::class, [
            'selection' => json_encode($ids, JSON_THROW_ON_ERROR),
            'revisions' => json_encode(array_map(static fn(CollectorRecord $collector): string => $collector->revision, $selected), JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT),
        ], ['action' => $urls->generate('collection_collector_action', ['operation' => $operation, 'ids' => $ids])]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if ($form->isSubmitted()) {
            if ($form->getExtraData() !== []) {
                $form->addError(new FormError($translator->trans('Unexpected fields were submitted.', [], self::DOMAIN)));
            }
            if ($form->isValid()) {
                try {
                    $data = $form->getData();
                    $revisions = CollectorSelection::revisions($ids, $data['selection'] ?? null, $data['revisions'] ?? null);
                    if ($operation === 'sync') {
                        // Recheck right before the remote writes start; replication has no transaction to recheck in.
                        if ($access->authorize()->id !== $actor->id) {
                            return self::message('Access denied.', 403, $translator);
                        }
                        return $this->synchronized($request, $synchronizer->synchronize($actor->id, $ids), $selected, $twig);
                    }
                    if (!$editor->apply($actor->id, $operation, $ids, $revisions)) {
                        return new Response($request->isMethod('HEAD') ? '' : $twig->render('collection/collector_action_warning.html.twig', ['operation' => $operation]), 200, self::HEADERS);
                    }
                    return new RedirectResponse($urls->generate('admin_collectors'), 303, self::HEADERS);
                } catch (CollectorAccessDenied $error) {
                    return new Response($translator->trans('Access denied.', [], 'collector'), $error->unauthenticated ? 401 : 403, self::HEADERS);
                } catch (\InvalidArgumentException $error) {
                    $status = str_contains($error->getMessage(), 'changed since') ? 409 : (str_contains($error->getMessage(), 'no longer exist') ? 404 : 422);
                    $form->addError(new FormError($translator->trans($error->getMessage(), [], self::DOMAIN)));
                } catch (\Throwable) {
                    $status = 502;
                    $form->addError(new FormError($translator->trans('The outcome is uncertain. Check the Data Collector list before retrying.', [], self::DOMAIN)));
                }
            }
        }
        return new Response($request->isMethod('HEAD') ? '' : $twig->render('collection/collector_action.html.twig', [
            'operation' => $operation,
            'collectors' => array_values($selected),
            'primary_refused' => isset($selected[1]) && in_array($operation, ['delete', 'disable'], true),
            'form' => $form->createView(),
        ]), $status, self::HEADERS);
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
        ]), $result['failed'] === [] ? 200 : 502, self::HEADERS);
    }

    private static function message(string $message, int $status, TranslatorInterface $translator): Response
    {
        return new Response($translator->trans($message, [], self::DOMAIN), $status, self::HEADERS);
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
