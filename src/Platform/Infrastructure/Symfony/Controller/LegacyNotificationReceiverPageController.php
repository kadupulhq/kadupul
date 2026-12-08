<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Application\Port\NotificationReceiverAccess;
use Kadupul\Platform\Application\Query\NotificationReceiverAccessDenied;
use Kadupul\Platform\Infrastructure\Symfony\NotificationReceiverRequest;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * managers.php URLs. A GET opens the matching Symfony page. The old bulk
 * action POSTs open their confirmation pages, which write only after their
 * own CSRF-protected POST; an old save or purge POST has expired.
 */
final readonly class LegacyNotificationReceiverPageController
{
    /** managers.php drp_action values for receivers and for notifications. */
    private const array RECEIVER_OPERATIONS = ['1' => 'delete', '2' => 'enable', '3' => 'disable'];
    private const array NOTIFICATION_OPERATIONS = ['1' => 'stop', '2' => 'forward'];

    #[Route('/utilities/notification-receivers/legacy', name: 'notification_receivers_legacy', methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(Request $request, ConsoleAccess $console, NotificationReceiverAccess $access, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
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
        $post = $request->isMethod('POST');
        $input = $post ? $request->request->all() + $request->query->all() : $request->query->all();
        $action = $input['action'] ?? '';
        $tab = $input['tab'] ?? '';
        if (!is_string($action) || !is_string($tab)) {
            return NotificationReceiverRequest::message('Invalid notification receiver selection.', 400, $translator);
        }
        try {
            if ($post && $action === 'actions') {
                return isset($input['action_receivers']) || !isset($input['id']) ? $this->receiverActions($input, $urls) : $this->notificationActions($input, $urls);
            }
            if ($post) {
                return NotificationReceiverRequest::message('This SNMP Notification Receiver form has expired. Open the receiver again and use its current form.', 409, $translator);
            }
            if ($action === 'edit') {
                $id = $input['id'] ?? '';
                if ($id === '' || $id === '0') {
                    return $this->redirect($urls->generate('notification_receiver_create'));
                }
                $id = NotificationReceiverRequest::ids([$id])[0];
                $filters = array_intersect_key(array_filter($input, 'is_string'), array_flip(['filter', 'rows', 'page', $tab === 'logs' ? 'severity' : 'mib']));
                return $this->redirect(match ($tab) {
                    'notifications' => $urls->generate('notification_receiver_notifications', ['id' => $id] + $filters),
                    'logs' => $urls->generate('notification_receiver_logs', ['id' => $id] + $filters),
                    default => $urls->generate('notification_receiver_edit', ['id' => $id]),
                });
            }
            if ($action !== '') {
                return NotificationReceiverRequest::message('This SNMP Notification Receiver form has expired. Open the receiver again and use its current form.', 400, $translator);
            }
            return $this->redirect($urls->generate('admin_notification_receivers', array_intersect_key(array_filter($input, 'is_string'), array_flip(['filter', 'rows', 'page']))));
        } catch (\InvalidArgumentException $error) {
            return NotificationReceiverRequest::message($error->getMessage(), 400, $translator);
        }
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

    /** @param array<string, mixed> $input chk_<id> boxes and drp_action */
    private function receiverActions(array $input, UrlGeneratorInterface $urls): Response
    {
        $operation = self::RECEIVER_OPERATIONS[is_string($input['drp_action'] ?? null) ? $input['drp_action'] : ''] ?? null;
        if ($operation === null) {
            throw new \InvalidArgumentException('Invalid notification receiver selection.');
        }
        $ids = NotificationReceiverRequest::ids(self::checked($input, '/\Achk_([0-9]+)\z/D'));
        return $this->redirect($urls->generate('notification_receiver_action', ['operation' => $operation, 'ids' => $ids]), 303);
    }

    /** @param array<string, mixed> $input chk_<mib>__<name> boxes, the receiver id and drp_action */
    private function notificationActions(array $input, UrlGeneratorInterface $urls): Response
    {
        $operation = self::NOTIFICATION_OPERATIONS[is_string($input['drp_action'] ?? null) ? $input['drp_action'] : ''] ?? null;
        if ($operation === null) {
            throw new \InvalidArgumentException('Invalid notification selection.');
        }
        $id = NotificationReceiverRequest::ids([$input['id'] ?? ''])[0];
        // The old tab named rows by MIB and name; their notification is found by OID on the current tab instead.
        return $this->redirect($urls->generate('notification_receiver_notifications', ['id' => $id]), 303);
    }

    /**
     * @param array<string, mixed> $input
     * @return list<string>
     */
    private static function checked(array $input, string $pattern): array
    {
        $values = [];
        // PHP turns numeric keys into integers, so every key is read as text.
        foreach (array_map('strval', array_keys($input)) as $key) {
            if (preg_match($pattern, $key, $match) === 1) {
                $values[] = $match[1];
            }
        }
        return $values;
    }

    private function redirect(string $url, int $status = 302): Response
    {
        return new RedirectResponse($url, $status, NotificationReceiverRequest::HEADERS);
    }
}
