<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Symfony\Controller;

use Kadupul\Inventory\Application\Command\AssignDeviceCollector;
use Kadupul\Inventory\Application\Query\PrepareDeviceCollectorAssignment;
use Kadupul\Inventory\Application\Query\InventoryAccessDenied;
use Kadupul\Inventory\Infrastructure\Symfony\DeviceFormFailure;
use Kadupul\Inventory\Infrastructure\Symfony\DeviceListParameters;
use Kadupul\Inventory\Infrastructure\Symfony\Form\DeviceCollectorType;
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
 * Page for moving one device to another collector.
 */
final class DeviceCollectorController
{
    /**
     * Shows the collector form on GET and saves the choice on POST, then redirects back with a saved flag.
     * Responds 401 or 403 when access is denied, 404 for an unknown device, 400 for invalid list filters, 409 on an edit conflict and 422 for invalid input. Responses are private and not cacheable.
     */
    #[Route('/inventory/devices/{id}/collector', name: 'inventory_device_collector', requirements: ['id' => '[1-9][0-9]{0,7}'], methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(int $id, Request $request, PrepareDeviceCollectorAssignment $prepare, AssignDeviceCollector $assign, FormFactoryInterface $forms, Environment $twig, UrlGeneratorInterface $urls, TranslatorInterface $translator, DeviceAssignmentForm $validation, DeviceFormFailure $failures): Response
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        try {
            $view = $prepare($id);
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
        $editParameters = ['id' => $id, 'list' => $filters];
        $form = $forms->create(DeviceCollectorType::class, ['collector_id' => array_key_exists($device->collectorId(), $view['collectors']) ? $device->collectorId() : null, 'revision' => $device->revision()], ['action' => $urls->generate('inventory_device_collector', $editParameters), 'collectors' => $view['collectors']]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if ($form->isSubmitted()) {
            $validation->validate($form, 'collector_id', 'Select a valid device collector.');
            if ($form->isValid()) {
                $data = $form->getData();
                try {
                    if (!is_int($data['collector_id'] ?? null)) {
                        throw new \InvalidArgumentException('Select a valid device collector.');
                    }
                    $assign($id, $data['collector_id'], is_scalar($data['revision'] ?? null) ? (string) $data['revision'] : '');
                    return new RedirectResponse($urls->generate('inventory_device_collector', $editParameters + ['saved' => 1]), 303, $headers);
                } catch (\RuntimeException|\InvalidArgumentException $error) {
                    $status = $failures->apply($form, $error, $status);
                    if ($status instanceof Response) {
                        return $status;
                    }
                }
            }
        }
        return new Response($twig->render('inventory/collector.html.twig', ['device' => $device, 'form' => $form->createView(), 'saved' => ($query['saved'] ?? null) === '1', 'filters' => $filters]), $status, $headers);
    }
}
