<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Symfony\Controller;

use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Port\AutomationTemplateStore;
use Kadupul\Automation\Application\Port\DiscoveredDeviceAdder;
use Kadupul\Automation\Application\Port\DiscoveredDeviceStore;
use Kadupul\Automation\Application\Port\DiscoveryNetworkStore;
use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Domain\AvailabilityMethods;
use Kadupul\Automation\Domain\DiscoveredDevice;
use Kadupul\Automation\Infrastructure\Symfony\AutomationBulkAction;
use Kadupul\Automation\Infrastructure\Symfony\AutomationBulkActionSpec;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/** Confirms, then applies, the Discovered Device list's Add Device and Delete Device actions. */
final readonly class DiscoveredDeviceActionController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string UNAVAILABLE = 'Unable to load Discovered Devices. Reload before retrying.';

    #[Route('/automation/discovered-devices/actions/{operation}', name: 'automation_discovered_device_action', requirements: ['operation' => 'add|delete'], methods: ['GET', 'HEAD', 'POST'])]
    public function __invoke(
        string $operation,
        Request $request,
        ConsoleAccess $console,
        AutomationTemplateAccess $access,
        TranslatorInterface $translator,
        AutomationBulkAction $action,
        DiscoveredDeviceStore $store,
        DiscoveredDeviceAdder $adder,
        DiscoveryNetworkStore $networks,
        AutomationTemplateStore $templates,
        Environment $twig,
    ): Response {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], 'automation'), 401, self::HEADERS);
        }
        try {
            $actor = $access->authorize();
            $add = $operation === 'add';
            // The drop-downs legacy offered: every collector, every Device Template and the availability methods.
            $choices = $add ? [
                'poller_id' => ['label' => 'Data Collector', 'choices' => $networks->choices()['pollers']],
                'host_template' => ['label' => 'Device Template', 'choices' => $templates->deviceTemplates()],
                'availability_method' => ['label' => 'Availability Method', 'choices' => AvailabilityMethods::LABELS, 'translate' => true],
            ] : [];
        } catch (AutomationTemplateAccessDenied $error) {
            return new Response($translator->trans('Access denied.', [], 'automation'), $error->unauthenticated ? 401 : 403, self::HEADERS);
        } catch (\Throwable) {
            return new Response($translator->trans(self::UNAVAILABLE, [], 'automation'), 502, self::HEADERS);
        }
        return $action->handle($request, $actor->id, new AutomationBulkActionSpec(
            route: 'automation_discovered_device_action',
            routeParameters: ['operation' => $operation],
            returnRoute: 'admin_discovered_devices',
            formOptions: ['csrf_token_id' => 'automation_discovered_device_action', 'choices' => $choices],
            // The form opens on the template every selected device's Device Rule matches, as legacy did.
            formData: static fn(array $ids): array => $add && !$request->isMethod('POST') ? self::suggestion($adder, $ids) + ['poller_id' => array_key_first($choices['poller_id']['choices'])] : [],
            template: 'automation/automation_bulk_action.html.twig',
            templateParameters: ['operation' => $operation, 'noun' => 'devices', 'cancel_route' => 'admin_discovered_devices'],
            maxSelection: DiscoveredDeviceStore::MAX_SELECTION,
            maxId: PHP_INT_MAX,
            find: static fn(array $ids): array => array_map(
                static fn(DiscoveredDevice $device): array => ['name' => $device->label(), 'revision' => $device->revision],
                $store->findDevices($ids),
            ),
            apply: static function (int $actor, array $ids, array $revisions, array $data) use ($add, $store, $adder, $twig, $request): ?Response {
                if (!$add) {
                    $store->deleteDevices($actor, $ids, $revisions);
                    return null;
                }
                $current = $store->findDevices($ids);
                foreach ($ids as $id) {
                    if (!isset($current[$id]) || $current[$id]->revision !== $revisions[$id]) {
                        throw new \InvalidArgumentException('A selected Discovered Device changed since you opened this form. Reload before retrying.');
                    }
                }
                $outcomes = $adder->add($actor, $ids, self::choice($data, 'poller_id'), self::choice($data, 'host_template'), self::choice($data, 'availability_method'));
                return new Response($request->isMethod('HEAD') ? '' : $twig->render('automation/discovered_device_add.html.twig', [
                    'outcomes' => array_values($outcomes),
                ]), 200, self::HEADERS);
            },
            empty: 'Select at least one Discovered Device.',
            tooMany: 'Select at most 100 Discovered Devices at a time.',
            invalid: 'Invalid Discovered Device selection.',
            missing: 'One or more selected Discovered Devices no longer exist.',
            unavailable: self::UNAVAILABLE,
            uncertain: $add ? 'Add outcome is uncertain. Check the Device list before retrying.' : 'Delete outcome is uncertain. Check the Discovered Device list before retrying.',
        ));
    }

    /**
     * Legacy lost only the suggestion when automation_find_os() failed, for example on a stored rule
     * the database cannot compile, and still offered the form.
     *
     * @param non-empty-list<int> $ids
     * @return array<string, mixed>
     */
    private static function suggestion(DiscoveredDeviceAdder $adder, array $ids): array
    {
        try {
            return $adder->suggest($ids);
        } catch (AutomationTemplateAccessDenied $error) {
            throw $error;
        } catch (\Throwable) {
            return [];
        }
    }

    /** @param array<string, mixed> $data */
    private static function choice(array $data, string $field): int
    {
        return is_int($data[$field] ?? null) ? $data[$field] : throw new \InvalidArgumentException('Invalid Discovered Device selection.');
    }
}
