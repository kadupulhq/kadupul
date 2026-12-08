<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Application\Port\NotificationReceiverAccess;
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

/** Confirms, then applies, deleting, enabling or disabling the receivers selected on the list. */
final readonly class NotificationReceiverActionController
{
    #[Route('/utilities/notification-receivers/actions/{operation}', name: 'notification_receiver_action', requirements: ['operation' => 'delete|enable|disable'], methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(string $operation, Request $request, ConsoleAccess $console, NotificationReceiverAccess $access, NotificationReceiverStore $store, LegacyConfiguration $configuration, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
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
        try {
            $ids = NotificationReceiverRequest::ids($request->query->all()['ids'] ?? null);
        } catch (\InvalidArgumentException $error) {
            return NotificationReceiverRequest::message($error->getMessage(), 400, $translator);
        }
        try {
            $selected = $store->findSelection($ids);
        } catch (\Throwable) {
            return NotificationReceiverRequest::unavailable($translator);
        }
        if (count($selected) !== count($ids)) {
            return NotificationReceiverRequest::message('One or more selected notification receivers no longer exist.', 404, $translator);
        }
        $form = $forms->create(NotificationReceiverSelectionType::class, [
            'selection' => json_encode($ids, JSON_THROW_ON_ERROR),
            'revisions' => json_encode(array_map(static fn(NotificationReceiver $receiver): string => $receiver->revision, $selected), JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT),
        ], [
            'fields' => ['selection', 'revisions'],
            'csrf_token_id' => 'notification_receiver_action',
            'action' => $urls->generate('notification_receiver_action', ['operation' => $operation, 'ids' => $ids]),
        ]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if ($form->isSubmitted()) {
            if ($form->getExtraData() !== []) {
                $form->addError(new FormError($translator->trans('Unexpected fields were submitted.', [], NotificationReceiverRequest::DOMAIN)));
            }
            if ($form->isValid()) {
                try {
                    $store->apply($actor->id, $operation, $ids, self::revisions($ids, $form->getData()));
                    return new RedirectResponse($urls->generate('admin_notification_receivers'), 303, NotificationReceiverRequest::HEADERS);
                } catch (NotificationReceiverAccessDenied $error) {
                    return $this->refused($error, $translator);
                } catch (\InvalidArgumentException $error) {
                    $status = str_contains($error->getMessage(), 'changed since') ? 409 : (str_contains($error->getMessage(), 'no longer exist') ? 404 : 422);
                    $form->addError(new FormError($translator->trans($error->getMessage(), [], NotificationReceiverRequest::DOMAIN)));
                } catch (\Throwable) {
                    $status = 502;
                    $form->addError(new FormError($translator->trans('The outcome is uncertain. Check the notification receiver before retrying.', [], NotificationReceiverRequest::DOMAIN)));
                }
            }
        }
        return new Response($request->isMethod('HEAD') ? '' : $twig->render('platform/notification_receiver_action.html.twig', [
            'operation' => $operation,
            'receivers' => array_values($selected),
            'form' => $form->createView(),
        ]), $status, NotificationReceiverRequest::HEADERS);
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

    /**
     * The posted selection must be the one in the URL, with one revision per receiver.
     *
     * @param non-empty-list<int> $ids
     * @return array<int, string>
     */
    private static function revisions(array $ids, mixed $data): array
    {
        $selection = is_array($data) && is_string($data['selection'] ?? null) ? $data['selection'] : '';
        $revisions = is_array($data) && is_string($data['revisions'] ?? null) ? $data['revisions'] : '';
        try {
            $submitted = json_decode($selection, false, 2, JSON_THROW_ON_ERROR);
            $decoded = json_decode($revisions, true, 2, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \InvalidArgumentException('Invalid notification receiver selection.');
        }
        if ($submitted !== $ids || !is_array($decoded) || array_keys($decoded) !== $ids) {
            throw new \InvalidArgumentException('Invalid notification receiver selection.');
        }
        $expected = [];
        foreach ($decoded as $id => $revision) {
            if (!is_string($revision)) {
                throw new \InvalidArgumentException('Invalid notification receiver selection.');
            }
            $expected[(int) $id] = $revision;
        }
        return $expected;
    }
}
