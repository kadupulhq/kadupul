<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Application\Port\NotificationReceiverAccess;
use Kadupul\Platform\Application\Port\NotificationReceiverActivity;
use Kadupul\Platform\Application\Port\NotificationReceiverStore;
use Kadupul\Platform\Application\Query\NotificationReceiverAccessDenied;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Kadupul\Platform\Domain\NotificationReceiver;
use Kadupul\Platform\Infrastructure\Symfony\Form\NotificationReceiverSelectionType;
use Kadupul\Platform\Infrastructure\Symfony\NotificationReceiverRequest;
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
 * The Notifications and Logs tabs of managers.php. Choosing which
 * notifications a receiver gets and purging its log are CSRF-protected
 * POSTs; every GET only reads.
 */
final readonly class NotificationReceiverTabController
{
    private const string NOT_FOUND = 'Notification receiver not found.';

    #[Route('/utilities/notification-receivers/{id}/notifications', name: 'notification_receiver_notifications', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    public function notifications(int $id, Request $request, ConsoleAccess $console, NotificationReceiverAccess $access, NotificationReceiverStore $store, NotificationReceiverActivity $activity, Environment $twig, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return $this->refused(null, $translator);
        }
        try {
            $access->authorize();
        } catch (\Throwable $error) {
            return $this->refused($error, $translator);
        }
        $listing = $this->listing($id, $request, $store, 'mib', $translator);
        if ($listing instanceof Response) {
            return $listing;
        }
        [$receiver, $filters, $mib] = $listing;
        try {
            $mibs = $activity->mibs();
            // managers.php accepted only a registered MIB, or -1 and empty for all.
            if (!is_string($mib) || ($mib !== '-1' && $mib !== '' && !in_array($mib, $mibs, true))) {
                throw new \InvalidArgumentException('Invalid list filters.');
            }
            $filters['mib'] = $mib === '-1' ? '' : $mib;
        } catch (\InvalidArgumentException $error) {
            return NotificationReceiverRequest::message($error->getMessage(), 400, $translator);
        } catch (\Throwable) {
            return NotificationReceiverRequest::unavailable($translator);
        }
        try {
            $page = $activity->notifications($id, $filters);
            $rows = $filters['rows'] > 0 ? $filters['rows'] : $activity->defaultRows();
        } catch (\Throwable) {
            return NotificationReceiverRequest::unavailable($translator);
        }
        return self::page($request, $twig->render('platform/notification_receiver_notifications.html.twig', [
            'receiver' => $receiver, 'mibs' => $mibs, 'records' => $page['records'], 'total' => $page['total'],
            'filters' => ['filter' => $filters['filter'], 'mib' => $mib === '' ? '-1' : $mib, 'rows' => (string) $filters['rows'], 'page' => $filters['page']],
            'hasNext' => $filters['page'] * $rows < $page['total'], 'limit' => NotificationReceiverActivity::MAX_SELECTION, 'rowChoices' => NotificationReceiverRequest::ROWS,
        ]));
    }

    #[Route('/utilities/notification-receivers/{id}/notifications/{operation}', name: 'notification_receiver_forwarding', requirements: ['id' => '[1-9][0-9]{0,9}', 'operation' => 'forward|stop'], methods: ['GET', 'HEAD', 'POST'])]
    public function forwarding(int $id, string $operation, Request $request, ConsoleAccess $console, NotificationReceiverAccess $access, NotificationReceiverStore $store, NotificationReceiverActivity $activity, LegacyConfiguration $configuration, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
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
        $receiver = $this->target($id, $request, $store, $configuration, $translator);
        if ($receiver instanceof Response) {
            return $receiver;
        }
        try {
            $oids = NotificationReceiverRequest::oids($request->query->all()['oids'] ?? null);
            $selected = $activity->findNotifications($oids);
        } catch (\InvalidArgumentException $error) {
            return NotificationReceiverRequest::message($error->getMessage(), 400, $translator);
        } catch (\Throwable) {
            return NotificationReceiverRequest::unavailable($translator);
        }
        if (count($selected) !== count($oids)) {
            return NotificationReceiverRequest::message('One or more selected notifications no longer exist.', 404, $translator);
        }
        $form = $forms->create(NotificationReceiverSelectionType::class, ['selection' => json_encode($oids, JSON_THROW_ON_ERROR)], [
            'fields' => ['selection'],
            'csrf_token_id' => 'notification_receiver_forwarding',
            'action' => $urls->generate('notification_receiver_forwarding', ['id' => $id, 'operation' => $operation, 'oids' => $oids]),
        ]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if ($form->isSubmitted()) {
            $data = $form->getData();
            if ($form->getExtraData() !== [] || ($data['selection'] ?? null) !== json_encode($oids, JSON_THROW_ON_ERROR)) {
                $form->addError(new FormError($translator->trans('Invalid notification selection.', [], NotificationReceiverRequest::DOMAIN)));
            }
            if ($form->isValid()) {
                try {
                    $activity->setForwarding($actor->id, $id, $oids, $operation === 'forward');
                    return new RedirectResponse($urls->generate('notification_receiver_notifications', ['id' => $id]), 303, NotificationReceiverRequest::HEADERS);
                } catch (NotificationReceiverAccessDenied $error) {
                    return $this->refused($error, $translator);
                } catch (\InvalidArgumentException $error) {
                    $status = str_contains($error->getMessage(), 'not found') || str_contains($error->getMessage(), 'no longer exist') ? 404 : 422;
                    $form->addError(new FormError($translator->trans($error->getMessage(), [], NotificationReceiverRequest::DOMAIN)));
                } catch (\Throwable) {
                    $status = 502;
                    $form->addError(new FormError($translator->trans('The outcome is uncertain. Check the notification receiver before retrying.', [], NotificationReceiverRequest::DOMAIN)));
                }
            }
        }
        return self::page($request, $twig->render('platform/notification_receiver_forwarding.html.twig', [
            'receiver' => $receiver, 'operation' => $operation, 'notifications' => array_values($selected), 'form' => $form->createView(),
        ]), $status);
    }

    #[Route('/utilities/notification-receivers/{id}/logs', name: 'notification_receiver_logs', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['GET', 'HEAD'])]
    public function logs(int $id, Request $request, ConsoleAccess $console, NotificationReceiverAccess $access, NotificationReceiverStore $store, NotificationReceiverActivity $activity, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return $this->refused(null, $translator);
        }
        try {
            $access->authorize();
        } catch (\Throwable $error) {
            return $this->refused($error, $translator);
        }
        $listing = $this->listing($id, $request, $store, 'severity', $translator);
        if ($listing instanceof Response) {
            return $listing;
        }
        [$receiver, $filters, $severity] = $listing;
        if (!is_string($severity) || !in_array($severity, ['-1', '', '1', '2', '3', '4'], true)) {
            return NotificationReceiverRequest::message('Invalid list filters.', 400, $translator);
        }
        $filters['severity'] = in_array($severity, ['-1', ''], true) ? 0 : (int) $severity;
        try {
            $page = $activity->log($id, $filters);
            $rows = $filters['rows'] > 0 ? $filters['rows'] : $activity->defaultRows();
        } catch (\Throwable) {
            return NotificationReceiverRequest::unavailable($translator);
        }
        $purge = $forms->create(NotificationReceiverSelectionType::class, [], [
            'csrf_token_id' => 'notification_receiver_log_purge',
            'action' => $urls->generate('notification_receiver_log_purge', ['id' => $id]),
        ]);
        return self::page($request, $twig->render('platform/notification_receiver_logs.html.twig', [
            'receiver' => $receiver, 'records' => $page['records'], 'total' => $page['total'], 'severities' => NotificationReceiverActivity::SEVERITIES,
            'filters' => ['filter' => $filters['filter'], 'severity' => $filters['severity'] === 0 ? '-1' : (string) $filters['severity'], 'rows' => (string) $filters['rows'], 'page' => $filters['page']],
            'hasNext' => $filters['page'] * $rows < $page['total'], 'rowChoices' => NotificationReceiverRequest::ROWS, 'purge' => $purge->createView(),
        ]));
    }

    #[Route('/utilities/notification-receivers/{id}/logs/purge', name: 'notification_receiver_log_purge', requirements: ['id' => '[1-9][0-9]{0,9}'], methods: ['POST'])]
    public function purge(int $id, Request $request, ConsoleAccess $console, NotificationReceiverAccess $access, NotificationReceiverActivity $activity, LegacyConfiguration $configuration, FormFactoryInterface $forms, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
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
        if (($refused = NotificationReceiverRequest::refuseChange($request, $configuration, $translator)) !== null) {
            return $refused;
        }
        $form = $forms->create(NotificationReceiverSelectionType::class, [], ['csrf_token_id' => 'notification_receiver_log_purge']);
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid() || $form->getExtraData() !== []) {
            return NotificationReceiverRequest::message('This SNMP Notification Receiver form has expired. Open the receiver again and use its current form.', 422, $translator);
        }
        try {
            $activity->purgeLog($actor->id, $id);
        } catch (NotificationReceiverAccessDenied $error) {
            return $this->refused($error, $translator);
        } catch (\InvalidArgumentException $error) {
            return NotificationReceiverRequest::message($error->getMessage(), 404, $translator);
        } catch (\Throwable) {
            return NotificationReceiverRequest::message('The outcome is uncertain. Check the notification receiver before retrying.', 502, $translator);
        }
        return new RedirectResponse($urls->generate('notification_receiver_logs', ['id' => $id]), 303, NotificationReceiverRequest::HEADERS);
    }

    /**
     * A missing sign-in or a refused realm check, or 502 when the check could
     * not finish. Private and plain, so the entry-point classifier reads it as
     * a response.
     */
    private function refused(?\Throwable $error, TranslatorInterface $translator): Response
    {
        if ($error === null || $error instanceof NotificationReceiverAccessDenied) {
            return new Response($translator->trans('Access denied.', [], NotificationReceiverRequest::DOMAIN), $error?->unauthenticated === false ? 403 : 401, NotificationReceiverRequest::HEADERS);
        }
        return new Response($translator->trans('Unable to load the notification receiver. Reload before retrying.', [], NotificationReceiverRequest::DOMAIN), 502, NotificationReceiverRequest::HEADERS);
    }

    private function receiver(int $id, NotificationReceiverStore $store, TranslatorInterface $translator): NotificationReceiver|Response
    {
        try {
            $receiver = $store->find($id);
        } catch (\Throwable) {
            return NotificationReceiverRequest::unavailable($translator);
        }
        return $receiver ?? NotificationReceiverRequest::message(self::NOT_FOUND, 404, $translator);
    }

    /** The receiver a forwarding change names, once a change posted on a Remote Data Collector is refused. */
    private function target(int $id, Request $request, NotificationReceiverStore $store, LegacyConfiguration $configuration, TranslatorInterface $translator): NotificationReceiver|Response
    {
        return NotificationReceiverRequest::refuseChange($request, $configuration, $translator) ?? $this->receiver($id, $store, $translator);
    }

    /**
     * The receiver a list tab shows, then the search, page and page size it
     * was given and the raw value of the tab's own filter, -1 when absent.
     *
     * @return array{NotificationReceiver, array{filter: string, rows: int, page: int}, mixed}|Response
     */
    private function listing(int $id, Request $request, NotificationReceiverStore $store, string $filter, TranslatorInterface $translator): array|Response
    {
        $receiver = $this->receiver($id, $store, $translator);
        if ($receiver instanceof Response) {
            return $receiver;
        }
        $query = $request->query->all();
        try {
            return [$receiver, NotificationReceiverRequest::listFilters($query), $query[$filter] ?? '-1'];
        } catch (\InvalidArgumentException $error) {
            return NotificationReceiverRequest::message($error->getMessage(), 400, $translator);
        }
    }

    private static function page(Request $request, string $body, int $status = 200): Response
    {
        return new Response($request->isMethod('HEAD') ? '' : $body, $status, NotificationReceiverRequest::HEADERS);
    }
}
