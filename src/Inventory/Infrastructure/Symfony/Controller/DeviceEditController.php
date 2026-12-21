<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Symfony\Controller;

use Kadupul\Inventory\Application\Command\EditDevice;
use Kadupul\Inventory\Application\Query\FindEditableDevice;
use Kadupul\Inventory\Application\Query\ListAssignableSites;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Infrastructure\Symfony\DeviceFormFailure;
use Kadupul\Inventory\Infrastructure\Symfony\Form\DeviceEditType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Kadupul\Inventory\Infrastructure\Symfony\DeviceFormPage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Page for editing one device.
 */
final class DeviceEditController
{
    /**
     * Shows the edit form on GET and saves the device on POST, then redirects back with a saved flag.
     * Responds 404 for an unknown device, 409 on an edit conflict and 422 for invalid input. Responses are private and not cacheable.
     */
    #[Route('/inventory/devices/{id}/edit', name: 'inventory_device_edit', requirements: ['id' => '[1-9][0-9]{0,7}'], methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(int $id, Request $request, FindEditableDevice $find, ListAssignableSites $sites, EditDevice $edit, FormFactoryInterface $forms, DeviceFormPage $page, UrlGeneratorInterface $urls, TranslatorInterface $translator, DeviceFormFailure $failures): Response
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        try {
            $device = $find($id);
        } catch (InventoryAccessDenied $error) {
            return new Response($translator->trans('Access denied.', [], 'inventory'), $error->unauthenticated ? 401 : 403, $headers);
        }
        if ($device === null) {
            return new Response($translator->trans('Device not found.', [], 'inventory'), 404, $headers);
        }
        $editParameters = $page->parameters($request, $id);
        if ($editParameters instanceof Response) {
            return $editParameters;
        }
        $form = $forms->create(DeviceEditType::class, ['description' => $device->description(), 'hostname' => $device->hostname(), 'notes' => $device->notes(), 'enabled' => $device->enabled(), 'location' => $device->location(), 'external_id' => $device->externalId(), 'site_id' => $device->siteId(), 'polling' => $device->polling(), 'snmp' => ['keep_credentials' => true] + $device->snmp() + \Kadupul\Inventory\Domain\DeviceSnmpConfiguration::CREDENTIAL_DEFAULTS, 'revision' => $device->revision()], ['action' => $urls->generate('inventory_device_edit', $editParameters), 'sites' => $sites()]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if ($form->isSubmitted()) {
            if ($form->getExtraData() !== [] || $form->get('polling')->getExtraData() !== [] || $form->get('snmp')->getExtraData() !== []) {
                $form->addError(new FormError($translator->trans('Unexpected fields were submitted.', [], 'inventory')));
            }
            if ($form->get('enabled')->isSynchronized() && !is_bool($form->get('enabled')->getData())) {
                $form->get('enabled')->addError(new FormError($translator->trans('Choose whether polling is enabled or disabled.', [], 'inventory')));
            }
            if ($form->get('site_id')->isSynchronized() && !is_int($form->get('site_id')->getData())) {
                $form->get('site_id')->addError(new FormError($translator->trans('Select a valid site.', [], 'inventory')));
            }
            if ($form->isValid()) {
                $data = $form->getData();
                try {
                    if (!is_bool($data['enabled'] ?? null)) {
                        throw new \InvalidArgumentException('Choose whether polling is enabled or disabled.');
                    }
                    if (!is_int($data['site_id'] ?? null)) {
                        throw new \InvalidArgumentException('Select a valid site.');
                    }
                    $polling = null;
                    if (is_array($data['polling'] ?? null)) {
                        $polling = [];
                        foreach ($data['polling'] as $key => $value) {
                            if (is_string($key)) {
                                $polling[$key] = $value;
                            }
                        }
                    }
                    $snmp = null;
                    if (is_array($data['snmp'] ?? null)) {
                        $snmp = [];
                        foreach ($data['snmp'] as $key => $value) {
                            if (is_string($key)) {
                                $snmp[$key] = $value;
                            }
                        }
                    }
                    $edit(
                        $id,
                        is_scalar($data['description'] ?? null) ? (string) $data['description'] : '',
                        is_scalar($data['hostname'] ?? null) ? (string) $data['hostname'] : '',
                        is_scalar($data['notes'] ?? null) ? (string) $data['notes'] : '',
                        $data['enabled'],
                        is_scalar($data['location'] ?? null) ? (string) $data['location'] : '',
                        is_scalar($data['external_id'] ?? null) ? (string) $data['external_id'] : '',
                        is_scalar($data['revision'] ?? null) ? (string) $data['revision'] : '',
                        $data['site_id'],
                        $polling,
                        $snmp,
                    );
                    return new RedirectResponse($urls->generate('inventory_device_edit', $editParameters + ['saved' => 1]), 303, $headers);
                } catch (\RuntimeException|\InvalidArgumentException $error) {
                    $status = $failures->apply($form, $error);
                }
            }
        }
        return $page->render('inventory/edit.html.twig', $device, $form, $request, $editParameters['list'], $status);
    }
}
