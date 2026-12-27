<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Symfony\Controller;

use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Administration\ListScreen;
use Kadupul\Platform\Contract\LegacyRequestId;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The automation pages' root scripts forward here. Old links navigate to the
 * Symfony page that replaced them; nothing here reads or changes data. The
 * console and realm checks stay in each action, where the entry-point
 * classifier reads them. Every legacy post was a save, a reorder, a removal or a bulk action, and none
 * carried a revision, so a replayed one is refused rather than applied.
 */
final readonly class LegacyAutomationPageController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];

    public function __construct(private ConsoleAccess $console, private AutomationTemplateAccess $access, private UrlGeneratorInterface $urls, private TranslatorInterface $translator) {}

    #[Route('/automation/networks/legacy', name: 'automation_networks_legacy', methods: ['GET', 'HEAD', 'POST'])]
    public function networks(Request $request): Response
    {
        $actor = $this->console->consoleActor();
        if ($actor === null) {
            return new Response($this->translator->trans('Access denied.', [], 'automation'), 401, self::HEADERS);
        }
        try {
            $this->access->authorize();
        } catch (AutomationTemplateAccessDenied $error) {
            return new Response($this->translator->trans('Access denied.', [], 'automation'), $error->unauthenticated ? 401 : 403, self::HEADERS);
        } catch (\Throwable) {
            return new Response($this->translator->trans('Unable to load Networks. Reload before retrying.', [], 'automation'), 502, self::HEADERS);
        }
        return $this->forward($request, 'This Network Discovery Range form has expired. Open the network again and use its current form.', 'Invalid Network request.', 'Unable to load Networks. Reload before retrying.', fn(string $action, array $query): ?string => match ($action) {
            'edit' => ($id = self::id($query['id'] ?? '', 'Invalid Network request.')) === 0
                ? $this->urls->generate('automation_network_create')
                : $this->urls->generate('automation_network_edit', ['id' => $id]),
            // A bulk action without a posted selection returned to the list.
            'actions' => $this->urls->generate('admin_networks'),
            '' => $this->urls->generate('admin_networks', self::filters(ListScreen::Networks, $query, 'Invalid Network request.')),
            'save' => null,
            default => throw new \InvalidArgumentException('Invalid Network request.'),
        });
    }

    /** automation_devices.php's sort columns, by the list column that shows the same value. */
    private const array DEVICE_SORT = [
        'hostname' => 'name', 'ip' => 'ip', 'sysName' => 'sys_name', 'sysLocation' => 'sys_location', 'sysContact' => 'sys_contact',
        'sysDescr' => 'sys_description', 'os' => 'os', 'time' => 'last_check', 'mytime' => 'last_check', 'snmp' => 'snmp_available', 'up' => 'device_up',
    ];

    #[Route('/automation/discovered-devices/legacy', name: 'automation_discovered_devices_legacy', methods: ['GET', 'HEAD', 'POST'])]
    public function discoveredDevices(Request $request): Response
    {
        $actor = $this->console->consoleActor();
        if ($actor === null) {
            return new Response($this->translator->trans('Access denied.', [], 'automation'), 401, self::HEADERS);
        }
        try {
            $this->access->authorize();
        } catch (AutomationTemplateAccessDenied $error) {
            return new Response($this->translator->trans('Access denied.', [], 'automation'), $error->unauthenticated ? 401 : 403, self::HEADERS);
        } catch (\Throwable) {
            return new Response($this->translator->trans('Unable to load Discovered Devices. Reload before retrying.', [], 'automation'), 502, self::HEADERS);
        }
        $invalid = 'Invalid Discovered Device request.';
        return $this->forward($request, 'This Discovered Device form has expired. Open the list again and use its current form.', $invalid, 'Unable to load Discovered Devices. Reload before retrying.', fn(string $action, array $query): string => match ($action) {
            // Export and Purge now open their own pages; Purge asks before deleting. The list's Purge button sent network_id.
            'export' => $this->urls->generate('automation_discovered_device_export', self::filters(ListScreen::DiscoveredDevices, array_intersect_key($query, ['filter' => true, 'os' => true]), $invalid)),
            'purge' => $this->urls->generate('automation_discovered_device_purge', ($network = self::network($query['network'] ?? $query['network_id'] ?? '', $invalid)) > 0 ? ['network' => $network] : []),
            'actions' => $this->urls->generate('admin_discovered_devices'),
            '' => $this->urls->generate('admin_discovered_devices', self::filters(ListScreen::DiscoveredDevices, self::deviceSort($query, $invalid), $invalid)),
            default => throw new \InvalidArgumentException($invalid),
        });
    }

    /** The list's Network filter used -1 for any Network. */
    private static function network(mixed $raw, string $invalid): int
    {
        return $raw === '-1' ? 0 : self::id($raw, $invalid);
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private static function deviceSort(array $query, string $invalid): array
    {
        if (array_key_exists('sort_column', $query)) {
            $column = $query['sort_column'];
            $query['sort_column'] = is_string($column) && isset(self::DEVICE_SORT[$column]) ? self::DEVICE_SORT[$column] : throw new \InvalidArgumentException($invalid);
        }
        return $query;
    }

    /**
     * @param \Closure(string, array<string, mixed>): ?string $target the page an old link opens, or null for an expired form
     */
    private function forward(Request $request, string $expired, string $invalid, string $unavailable, \Closure $target): Response
    {
        try {
            if ($request->isMethod('POST')) {
                return $this->message($expired, 409);
            }
            $query = $request->query->all();
            unset($query['header']);
            $action = $query['action'] ?? '';
            if (!is_string($action)) {
                throw new \InvalidArgumentException($invalid);
            }
            $url = $target($action, $query);
            return $url === null ? $this->message($expired, 409) : new RedirectResponse($url, 302, self::HEADERS);
        } catch (\InvalidArgumentException) {
            return $this->message($invalid, 400);
        } catch (\Throwable) {
            return $this->message($unavailable, 502);
        }
    }

    private function message(string $message, int $status): Response
    {
        return new Response($this->translator->trans($message, [], 'automation'), $status, self::HEADERS);
    }

    /** An absent or empty ID is 0, as the legacy pages read it. */
    private static function id(mixed $raw, string $invalid): int
    {
        return LegacyRequestId::parse($raw, $invalid, 10);
    }

    /**
     * Bookmarked list filters carry over; clear=1 and anything else the new list ignores are dropped.
     *
     * @param array<string, mixed> $query
     * @return array<string, string>
     */
    private static function filters(ListScreen $screen, array $query, string $invalid): array
    {
        if (($query['clear'] ?? '1') !== '1') {
            throw new \InvalidArgumentException($invalid);
        }
        $context = array_key_exists('clear', $query) ? [] : array_intersect_key($query, array_flip(['filter', 'rows', 'page', 'sort_column', 'sort_direction']));
        if ($screen === ListScreen::DiscoveredDevices && !array_key_exists('clear', $query) && ($query['os'] ?? '-1') !== '-1') {
            $context['os'] = $query['os'];
        }
        return $context === [] ? [] : array_intersect_key(ListFilters::fromQuery($screen, $context)->query(), $context);
    }
}
