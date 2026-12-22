<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Symfony\Controller;

use Kadupul\Inventory\Application\Command\SetDevicesEnabled;
use Kadupul\Inventory\Application\Command\DevicesNotFound;
use Kadupul\Inventory\Application\Query\PrepareDeviceStateChange;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Domain\DeviceSelection;
use Kadupul\Inventory\Infrastructure\Symfony\DeviceFormFailure;
use Kadupul\Inventory\Infrastructure\Symfony\DeviceListParameters;
use Kadupul\Inventory\Infrastructure\Symfony\Form\DeviceStateType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Confirmation page for applying the automation rules to selected devices.
 */
final class DeviceAutomationController
{
    /**
     * Shows the selected devices on GET and applies the rules on POST, then redirects to the device list.
     * Responds 401 or 403 when access is denied, 404 when a selected device is missing, 400 for an invalid selection, 409 on an edit conflict and 422 for invalid input. Responses are private and not cacheable.
     */
    #[Route('/inventory/devices/automation', name: 'inventory_device_automation', methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(Request $request, PrepareDeviceStateChange $prepare, \Kadupul\Inventory\Application\Command\ApplyDeviceRules $applyRules, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator, DeviceFormFailure $failures): Response
    {
        $operation = 'automation';
        $headers = ['Cache-Control' => 'private, no-store'];
        try {
            $query = $request->query->all();
            $rawIds = $query['ids'] ?? [];
            if (!is_array($rawIds)) {
                throw new \InvalidArgumentException('Invalid device selection.');
            }
            // The query authorizes before any repository access or selection read.
            $devices = $prepare($rawIds);
            $ids = DeviceSelection::validateIds($rawIds);
            $filters = DeviceListParameters::context($query);
        } catch (InventoryAccessDenied $error) {
            return new Response($translator->trans('Access denied.', [], 'inventory'), $error->unauthenticated ? 401 : 403, $headers);
        } catch (DevicesNotFound) {
            return new Response($translator->trans('Selected devices were not found.', [], 'inventory'), 404, $headers);
        } catch (\InvalidArgumentException $error) {
            return new Response($translator->trans($error->getMessage(), [], 'inventory'), 400, $headers);
        }
        $revisions = [];
        foreach ($devices as $device) {
            $revisions[$device->id] = $device->revision();
        }
        $parameters = ['operation' => $operation, 'ids' => $ids, 'list' => $filters];
        $form = $forms->create(DeviceStateType::class, ['selection' => json_encode($revisions, JSON_THROW_ON_ERROR)], ['action' => $urls->generate('inventory_device_automation', ['ids' => $ids, 'list' => $filters])]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if ($form->isSubmitted()) {
            if (($form->has('snmp') && $form->get('snmp')->getExtraData() !== []) || $form->getExtraData() !== [] || ($form->has('options') && $form->get('options')->getExtraData() !== [])) {
                $form->addError(new FormError($translator->trans('Unexpected fields were submitted.', [], 'inventory')));
            }
            if ($form->isValid()) {
                try {
                    $data = $form->getData();
                    $encoded = is_scalar($data['selection'] ?? null) ? (string) $data['selection'] : '';
                    $raw = json_decode($encoded, true, 8, JSON_THROW_ON_ERROR);
                    if (!is_array($raw)) {
                        throw new \InvalidArgumentException('Invalid device selection.');
                    }
                    $selection = new DeviceSelection($raw);
                    if (array_keys($selection->revisions) !== $ids) {
                        throw new \InvalidArgumentException('Invalid device selection.');
                    }
                    $applyRules($selection);
                    return new RedirectResponse($urls->generate('inventory_devices', $filters + ['completed' => $operation]), 303, $headers);
                } catch (DevicesNotFound) {
                    return new Response($translator->trans('Selected devices were not found.', [], 'inventory'), 404, $headers);
                } catch (\JsonException) {
                    $form->addError(new FormError($translator->trans('Invalid device selection.', [], 'inventory')));
                } catch (\RuntimeException|\InvalidArgumentException $error) {
                    $status = $failures->apply($form, $error, $status, 'Device operation outcome is uncertain. Check every selected device before retrying.');
                    if ($status instanceof Response) {
                        return $status;
                    }
                }
            }
        }
        return new Response($twig->render('inventory/device_state.html.twig', ['form' => $form->createView(), 'devices' => $devices, 'operation' => $operation, 'filters' => $filters]), $status, $headers);
    }
}
