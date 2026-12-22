<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Symfony\Controller;

use Kadupul\Inventory\Application\Command\ChangeDeviceAssociation;
use Kadupul\Inventory\Application\Query\PrepareDeviceAssociations;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Infrastructure\Symfony\DeviceFormFailure;
use Kadupul\Inventory\Infrastructure\Symfony\DeviceListParameters;
use Kadupul\Inventory\Infrastructure\Symfony\Form\DeviceAssociationType;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;
use Symfony\Contracts\Translation\TranslatorInterface;
use Kadupul\Inventory\Infrastructure\Symfony\DeviceAssignmentForm;

/**
 * Page for adding, removing or changing a device's graph or data query associations.
 */
final class DeviceAssociationController
{
    /**
     * Shows the association form on GET and applies the change on POST, then redirects back with a saved flag.
     * Responds 401 or 403 when access is denied, 404 for an unknown device, 400 for invalid list filters, 409 on an edit conflict and 422 for invalid input. Responses are private and not cacheable.
     */
    #[Route('/inventory/devices/{id}/associations/{kind}', name: 'inventory_device_associations', requirements: ['id' => '[1-9][0-9]{0,7}', 'kind' => 'graph|query'], methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(int $id, string $kind, Request $request, PrepareDeviceAssociations $prepare, ChangeDeviceAssociation $assign, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator, DeviceAssignmentForm $validation, DeviceFormFailure $failures): Response
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        try {
            $view = $prepare($id, $kind);
            $device = $view['device'];
        } catch (InventoryAccessDenied $error) {
            return new Response($translator->trans('Access denied.', [], 'inventory'), $error->unauthenticated ? 401 : 403, $headers);
        }
        if ($device === null) {
            return new Response($translator->trans('Device not found.', [], 'inventory'), 404, $headers);
        }
        $query = $request->query->all();
        try {
            $filters = DeviceListParameters::context($query);
        } catch (\InvalidArgumentException) {
            return new Response($translator->trans('Invalid device list filters.', [], 'inventory'), 400, $headers);
        }
        $editParameters = ['id' => $id, 'kind' => $kind, 'list' => $filters];
        $form = $forms->create(DeviceAssociationType::class, ['revision' => $device->revision()] + ($kind === 'query' ? ['reindex' => $view['default_reindex']] : []), ['kind' => $kind, 'snmp_enabled' => $device->snmpVersion !== 0, 'action' => $urls->generate('inventory_device_associations', $editParameters), 'targets' => $device->items + $view['available']]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if ($form->isSubmitted()) {
            $validation->validate($form, 'target', 'Select a valid association change.');
            if ($form->isValid()) {
                $data = $form->getData();
                try {
                    $reindex = 0;
                    if ($kind === 'query') {
                        if (!is_int($data['reindex'] ?? null)) {
                            throw new \InvalidArgumentException('Select a valid association change.');
                        }
                        $reindex = $data['reindex'];
                    }
                    if (!is_int($data['target'] ?? null)) {
                        throw new \InvalidArgumentException('Select a valid association change.');
                    }
                    $assign(
                        $id,
                        new \Kadupul\Inventory\Domain\DeviceAssociationChange(
                            $kind,
                            is_scalar($data['operation'] ?? null) ? (string) $data['operation'] : '',
                            $data['target'],
                            $reindex,
                        ),
                        is_scalar($data['revision'] ?? null) ? (string) $data['revision'] : '',
                    );
                    return new RedirectResponse($urls->generate('inventory_device_associations', $editParameters + ['saved' => 1]), 303, $headers);
                } catch (\RuntimeException|\InvalidArgumentException $error) {
                    $status = $failures->apply($form, $error, $status);
                    if ($status instanceof Response) {
                        return $status;
                    }
                }
            }
        }
        return new Response($twig->render('inventory/associations.html.twig', ['kind' => $kind, 'device' => $device, 'form' => $form->createView(), 'saved' => ($query['saved'] ?? null) === '1', 'filters' => $filters]), $status, $headers);
    }
}
