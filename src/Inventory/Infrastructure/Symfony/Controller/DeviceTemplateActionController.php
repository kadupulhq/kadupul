<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Symfony\Controller;

use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Inventory\Application\DeviceTemplateEditing;
use Kadupul\Inventory\Application\Port\DeviceTemplateEditorAccess;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Domain\DeviceTemplateConflict;
use Kadupul\Inventory\Domain\DeviceTemplateNotFound;
use Kadupul\Inventory\Domain\DeviceTemplateRejected;
use Kadupul\Inventory\Domain\DeviceTemplateSelection;
use Kadupul\Inventory\Infrastructure\Symfony\Form\DeviceTemplateActionType;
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
 * Confirms, then applies, Delete, Duplicate or Sync Devices on the device
 * templates selected on the list. One confirmation and one worker call cover
 * the whole selection. The selection and the CSRF token are checked before any
 * write; the only worker call before that is the read that builds the page.
 */
final readonly class DeviceTemplateActionController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string DOMAIN = 'device_template';
    private const string INVALID = 'Invalid Device Template selection.';

    #[Route('/templates/devices/actions/{operation}', name: 'device_template_action', requirements: ['operation' => 'delete|duplicate|sync'], methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(string $operation, Request $request, ConsoleAccess $console, DeviceTemplateEditorAccess $access, DeviceTemplateEditing $editing, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], self::DOMAIN), 401, self::HEADERS);
        }
        try {
            $access->authorize();
        } catch (InventoryAccessDenied $error) {
            return $this->message('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }
        try {
            $ids = self::ids($request->query->all()['ids'] ?? null);
            $selected = $editing->select($ids);
        } catch (InventoryAccessDenied $error) {
            return $this->message('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
        } catch (\InvalidArgumentException $error) {
            // An empty or oversized selection is told apart from a malformed one, all before any read.
            return $this->message($error->getMessage(), 400, $translator);
        } catch (DeviceTemplateNotFound) {
            return $this->message('One or more selected Device Templates no longer exist.', 404, $translator);
        } catch (\Throwable) {
            return $this->unavailable($translator);
        }
        $duplicate = $operation === 'duplicate';
        $form = $forms->create(DeviceTemplateActionType::class, [
            'selection' => json_encode($ids, JSON_THROW_ON_ERROR),
            'revisions' => json_encode(array_column($selected, 'revision', 'id'), JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT),
        ] + ($duplicate ? ['title_format' => DeviceTemplateSelection::TITLE_FORMAT] : []), [
            'duplicate' => $duplicate,
            'action' => $urls->generate('device_template_action', ['operation' => $operation, 'ids' => $ids]),
        ]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if ($form->isSubmitted()) {
            if ($form->getExtraData() !== []) {
                $form->addError(new FormError($translator->trans('Unexpected fields were submitted.', [], self::DOMAIN)));
            }
            if ($form->isValid()) {
                try {
                    $data = $form->getData();
                    $selection = new DeviceTemplateSelection(self::revisions($ids, self::field($data, 'selection'), self::field($data, 'revisions')));
                    if ($operation === 'sync') {
                        $warnings = $editing->synchronize($selection);
                        if ($warnings > 0) {
                            return new Response($twig->render('inventory/device_template_sync_result.html.twig', ['warnings' => $warnings]), 200, self::HEADERS);
                        }
                    } elseif ($duplicate) {
                        $editing->duplicate($selection, self::field($data, 'title_format'));
                    } else {
                        $editing->delete($selection);
                    }

                    return new RedirectResponse($urls->generate('admin_device_templates'), 303, self::HEADERS);
                } catch (InventoryAccessDenied $error) {
                    return $this->message('Access denied.', $error->unauthenticated ? 401 : 403, $translator);
                } catch (DeviceTemplateNotFound) {
                    return $this->message('One or more selected Device Templates no longer exist.', 404, $translator);
                } catch (DeviceTemplateConflict) {
                    $status = 409;
                    $form->addError(new FormError($translator->trans('The selected Device Templates changed since you opened this page. Reload before retrying.', [], self::DOMAIN)));
                } catch (DeviceTemplateRejected $error) {
                    $target = $error->field !== null && $form->has($error->field) ? $form->get($error->field) : $form;
                    $target->addError(new FormError($translator->trans($error->getMessage(), $error->parameters, self::DOMAIN)));
                } catch (\InvalidArgumentException) {
                    $form->addError(new FormError($translator->trans(self::INVALID, [], self::DOMAIN)));
                } catch (\Throwable) {
                    $status = 502;
                    $form->addError(new FormError(match ($operation) {
                        'duplicate' => $translator->trans('Duplicate outcome is uncertain. Check the Device Template list before retrying.', [], self::DOMAIN),
                        'sync' => $translator->trans('Sync outcome is uncertain. Check the devices before retrying.', [], self::DOMAIN),
                        default => $translator->trans('Delete outcome is uncertain. Check the Device Template list before retrying.', [], self::DOMAIN),
                    }));
                }
            }
        }

        return new Response($request->isMethod('HEAD') ? '' : $twig->render('inventory/device_template_action.html.twig', [
            'operation' => $operation, 'templates' => $selected, 'form' => $form->createView(),
            // Delete is refused for the whole selection when any template in it is referenced by a device.
            'used' => $operation === 'delete' && array_sum(array_column($selected, 'devices')) > 0,
        ]), $status, self::HEADERS);
    }

    private function message(string $message, int $status, TranslatorInterface $translator): Response
    {
        return new Response($translator->trans($message, [], self::DOMAIN), $status, self::HEADERS);
    }

    /** A worker that did not answer, on a read: the caller may retry. */
    private function unavailable(TranslatorInterface $translator): Response
    {
        return new Response($translator->trans('Unable to load the selected Device Templates. Reload before retrying.', [], self::DOMAIN), 503, self::HEADERS + ['Retry-After' => '30']);
    }

    /** @param array<mixed> $data */
    private static function field(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? $data[$key] : '';
    }

    /**
     * The list submits ids[] in the query string; anything but a short list of decimal IDs is refused.
     *
     * @return list<int> ascending and distinct
     */
    private static function ids(mixed $raw): array
    {
        if ($raw === null || $raw === []) {
            throw new \InvalidArgumentException('Select at least one Device Template.');
        }
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new \InvalidArgumentException(self::INVALID);
        }
        if (count($raw) > DeviceTemplateSelection::MAX) {
            throw new \InvalidArgumentException('Select at most 100 Device Templates at a time.');
        }
        foreach ($raw as $id) {
            if (!is_string($id)) {
                throw new \InvalidArgumentException(self::INVALID);
            }
        }
        try {
            // A repeated checkbox is one template.
            return DeviceTemplateSelection::validateIds(array_values(array_unique($raw)));
        } catch (\InvalidArgumentException) {
            throw new \InvalidArgumentException(self::INVALID);
        }
    }

    /**
     * The posted selection must be the one in the URL, with one revision per selected template.
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    private static function revisions(array $ids, string $selection, string $revisions): array
    {
        try {
            $submitted = json_decode($selection, false, 2, JSON_THROW_ON_ERROR);
            $decoded = json_decode($revisions, true, 2, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new \InvalidArgumentException(self::INVALID);
        }
        if ($submitted !== $ids || !is_array($decoded) || array_keys($decoded) !== $ids) {
            throw new \InvalidArgumentException(self::INVALID);
        }

        $expected = [];
        foreach ($decoded as $id => $revision) {
            if (!is_string($revision)) {
                throw new \InvalidArgumentException(self::INVALID);
            }
            $expected[(int) $id] = $revision;
        }

        return $expected;
    }
}
