<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Symfony\Controller;

use Kadupul\Automation\Application\Port\AutomationTemplateAccess;
use Kadupul\Automation\Application\Port\DiscoveredDeviceStore;
use Kadupul\Automation\Application\Query\AutomationTemplateAccessDenied;
use Kadupul\Automation\Infrastructure\Symfony\Form\DiscoveredDevicePurgeType;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Navigation\Contract\Administration\ListFilters;
use Kadupul\Navigation\Contract\Administration\ListScreen;
use Kadupul\Platform\Contract\LegacyRequestId;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/** The Discovered Device list's Export and Purge, which automation_devices.php offered beside its filter. */
final readonly class DiscoveredDeviceResultsController
{
    private const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string UNAVAILABLE = 'Unable to load Discovered Devices. Reload before retrying.';
    private const string INVALID = 'Invalid Discovered Device request.';
    /** The legacy export's columns, in its order. */
    private const array COLUMNS = ['Host', 'IP', 'System Name', 'System Location', 'System Contact', 'System Description', 'OS', 'Uptime', 'SNMP', 'Status'];
    /** sysUpTime counts hundredths of a second. */
    private const int TICKS_PER_DAY = 8640000;
    private const int TICKS_PER_HOUR = 360000;

    #[Route('/automation/discovered-devices/export', name: 'automation_discovered_device_export', methods: ['GET', 'HEAD'])]
    public function export(Request $request, ConsoleAccess $console, AutomationTemplateAccess $access, TranslatorInterface $translator, DiscoveredDeviceStore $store): Response
    {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], 'automation'), 401, self::HEADERS);
        }
        try {
            $access->authorize();
        } catch (AutomationTemplateAccessDenied $error) {
            return new Response($translator->trans('Access denied.', [], 'automation'), $error->unauthenticated ? 401 : 403, self::HEADERS);
        } catch (\Throwable) {
            return new Response($translator->trans(self::UNAVAILABLE, [], 'automation'), 502, self::HEADERS);
        }
        try {
            // The list's own search rules; the export takes only its text filter.
            $query = $request->query->all();
            if (array_diff(array_keys($query), ['filter']) !== []) {
                throw new \InvalidArgumentException(self::INVALID);
            }
            $filter = ListFilters::fromQuery(ListScreen::DiscoveredDevices, $query)->filter;
        } catch (\InvalidArgumentException) {
            return new Response($translator->trans(self::INVALID, [], 'automation'), 400, self::HEADERS);
        }
        try {
            $rows = $store->export($filter);
            // Read the first row before any byte is sent, so a failed query is still a clean error.
            /** @var \Iterator<array{hostname: string, ip: string, sysName: string, sysLocation: string, sysContact: string, sysDescr: string, os: string, sysUptime: int, snmp: bool, up: bool}> $rows */
            $rows = $rows instanceof \Iterator ? $rows : new \ArrayIterator(is_array($rows) ? $rows : iterator_to_array($rows));
            $rows->rewind();
        } catch (\Throwable) {
            return new Response($translator->trans(self::UNAVAILABLE, [], 'automation'), 502, self::HEADERS);
        }
        $labels = [
            'not_detected' => $translator->trans('Not Detected', [], 'automation'),
            'up' => $translator->trans('Up', [], 'automation'),
            'down' => $translator->trans('Down', [], 'automation'),
        ];
        $response = new StreamedResponse(static function () use ($rows, $labels): void {
            $out = fopen('php://output', 'wb');
            if ($out === false) {
                return;
            }
            fputcsv($out, self::COLUMNS, ',', '"', '');
            for (; $rows->valid(); $rows->next()) {
                fputcsv($out, self::row($rows->current(), $labels), ',', '"', '');
            }
            fclose($out);
        }, 200, self::HEADERS + ['Content-Type' => 'application/csv', 'Content-Disposition' => 'attachment; filename=discovery_results.csv']);
        return $request->isMethod('HEAD') ? new Response('', 200, $response->headers->all()) : $response;
    }

    #[Route('/automation/discovered-devices/purge', name: 'automation_discovered_device_purge', methods: ['GET', 'HEAD', 'POST'])]
    public function purge(
        Request $request,
        ConsoleAccess $console,
        AutomationTemplateAccess $access,
        TranslatorInterface $translator,
        DiscoveredDeviceStore $store,
        FormFactoryInterface $forms,
        UrlGeneratorInterface $urls,
        Environment $twig,
    ): Response {
        $actor = $console->consoleActor();
        if ($actor === null) {
            return new Response($translator->trans('Access denied.', [], 'automation'), 401, self::HEADERS);
        }
        try {
            $actor = $access->authorize();
        } catch (AutomationTemplateAccessDenied $error) {
            return new Response($translator->trans('Access denied.', [], 'automation'), $error->unauthenticated ? 401 : 403, self::HEADERS);
        } catch (\Throwable) {
            return new Response($translator->trans(self::UNAVAILABLE, [], 'automation'), 502, self::HEADERS);
        }
        try {
            // automation_devices.php?action=purge&network=N named the network; an absent, empty or -1 one meant all.
            $raw = $request->query->all()['network'] ?? '';
            $network = $raw === '-1' ? 0 : LegacyRequestId::parse($raw, self::INVALID, 10);
        } catch (\InvalidArgumentException) {
            return new Response($translator->trans(self::INVALID, [], 'automation'), 400, self::HEADERS);
        }
        try {
            $networks = $store->networks();
        } catch (\Throwable) {
            return new Response($translator->trans(self::UNAVAILABLE, [], 'automation'), 502, self::HEADERS);
        }
        // A named Network without results had nothing to purge; do not open the form on every Network instead.
        if ($network > 0 && !isset($networks[$network]) && !$request->isMethod('POST')) {
            return new RedirectResponse($urls->generate('admin_discovered_devices'), 303, self::HEADERS);
        }
        // The list a purge chooses from: every Network, then each one that has results.
        $choices = [0 => $translator->trans('All Networks', [], 'automation')] + $networks;
        $form = $forms->create(DiscoveredDevicePurgeType::class, ['network' => $network], [
            'networks' => $choices,
            'action' => $urls->generate('automation_discovered_device_purge'),
        ]);
        $form->handleRequest($request);
        $status = $request->isMethod('POST') ? 422 : 200;
        if ($form->isSubmitted()) {
            if ($form->getExtraData() !== []) {
                $form->addError(new FormError($translator->trans('Unexpected fields were submitted.', [], 'automation')));
            }
            if ($form->isValid()) {
                $chosen = $form->get('network')->getData();
                try {
                    $store->purge($actor->id, is_int($chosen) && $chosen > 0 ? $chosen : null);
                    return new RedirectResponse($urls->generate('admin_discovered_devices'), 303, self::HEADERS);
                } catch (AutomationTemplateAccessDenied $error) {
                    return new Response($translator->trans('Access denied.', [], 'automation'), $error->unauthenticated ? 401 : 403, self::HEADERS);
                } catch (\Throwable) {
                    $status = 502;
                    $form->addError(new FormError($translator->trans('Purge outcome is uncertain. Check the Discovered Device list before retrying.', [], 'automation')));
                }
            }
        }
        return new Response($request->isMethod('HEAD') ? '' : $twig->render('automation/discovered_device_purge.html.twig', ['form' => $form->createView()]), $status, self::HEADERS);
    }

    /**
     * One CSV line as automation_devices.php wrote it, with operator-controlled text kept literal in spreadsheets.
     *
     * @param array{hostname: string, ip: string, sysName: string, sysLocation: string, sysContact: string, sysDescr: string, os: string, sysUptime: int, snmp: bool, up: bool} $row
     * @param array{not_detected: string, up: string, down: string} $labels
     * @return list<string>
     */
    public static function row(array $row, array $labels): array
    {
        $uptime = '';
        if ($row['sysUptime'] !== 0) {
            $days = intdiv($row['sysUptime'], self::TICKS_PER_DAY);
            $uptime = $days . ' days ' . intdiv($row['sysUptime'] - $days * self::TICKS_PER_DAY, self::TICKS_PER_HOUR) . ' hours';
        }
        $text = static fn(string $value): string => $value === '' ? 'N/A' : self::literal($value);
        return [
            $row['hostname'] === '' ? $labels['not_detected'] : self::literal($row['hostname']),
            self::literal($row['ip']),
            $text($row['sysName']),
            $text($row['sysLocation']),
            $text($row['sysContact']),
            $text($row['sysDescr']),
            $text($row['os']),
            $text($uptime),
            $row['snmp'] ? $labels['up'] : $labels['down'],
            $row['up'] ? $labels['up'] : $labels['down'],
        ];
    }

    /** As cacti_csv_safe(): a cell a spreadsheet would read as a formula gets a leading apostrophe. */
    private static function literal(string $value): string
    {
        $trimmed = ltrim($value, " \t\n\r\0\x0B");
        return $trimmed !== '' && in_array($trimmed[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'" . $value : $value;
    }
}
