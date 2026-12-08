<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony;

use Kadupul\Platform\Application\Port\NotificationReceiverActivity;
use Kadupul\Platform\Application\Port\NotificationReceiverStore;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What the managers.php replacements share: plain responses in the receiver
 * domain, the refusal of changes off the Main Data Collector, and the request
 * parsing the old page did with validate_store_request_vars().
 */
final class NotificationReceiverRequest
{
    public const array HEADERS = ['Cache-Control' => 'private, no-store'];
    public const string DOMAIN = 'notification_receiver';
    /** The page sizes the administration lists offer; -1 is the num_rows_table default. */
    public const array ROWS = [-1, 10, 25, 50, 100, 250, 500, 1000, 5000];

    public static function message(string $message, int $status, TranslatorInterface $translator): Response
    {
        return new Response($translator->trans($message, [], self::DOMAIN), $status, self::HEADERS);
    }

    public static function unavailable(TranslatorInterface $translator): Response
    {
        return self::message('Unable to load the notification receiver. Reload before retrying.', 502, $translator);
    }

    /**
     * Refuses a change posted on a Remote Data Collector. Its receiver tables
     * are replicated from the primary, and the audited write runs only there.
     */
    public static function refuseChange(Request $request, LegacyConfiguration $configuration, TranslatorInterface $translator): ?Response
    {
        if (!$request->isMethod('POST') || ($configuration->values()['collector_id'] ?? null) === 1) {
            return null;
        }
        return self::message('Notification receivers can only be changed on the Main Data Collector.', 409, $translator);
    }

    /**
     * The search, page and page size every tab takes, refusing arrays and out-of-range values.
     *
     * @param array<string, mixed> $query
     * @return array{filter: string, rows: int, page: int}
     * @throws \InvalidArgumentException
     */
    public static function listFilters(array $query): array
    {
        $filter = $query['filter'] ?? '';
        $rows = $query['rows'] ?? '-1';
        $page = $query['page'] ?? '1';
        if (!is_string($filter) || mb_strlen($filter) > 255 || !is_string($rows) || !in_array($rows, array_map('strval', self::ROWS), true)
            || !is_string($page) || preg_match('/\A[1-9][0-9]{0,5}\z/D', $page) !== 1) {
            throw new \InvalidArgumentException('Invalid list filters.');
        }
        return ['filter' => $filter, 'rows' => (int) $rows, 'page' => (int) $page];
    }

    /**
     * The receiver IDs a list submitted as ids[].
     *
     * @return non-empty-list<int> ascending and distinct
     * @throws \InvalidArgumentException
     */
    public static function ids(mixed $raw): array
    {
        if ($raw === null || $raw === [] || $raw === '') {
            throw new \InvalidArgumentException('Invalid notification receiver selection.');
        }
        if (!is_array($raw) || !array_is_list($raw) || count($raw) > NotificationReceiverStore::MAX_SELECTION) {
            throw new \InvalidArgumentException('Invalid notification receiver selection.');
        }
        $ids = [];
        foreach ($raw as $id) {
            // snmpagent_managers.id is an unsigned int.
            if (!is_string($id) || preg_match('/\A[1-9][0-9]{0,9}\z/D', $id) !== 1 || (int) $id > 4294967295) {
                throw new \InvalidArgumentException('Invalid notification receiver selection.');
            }
            $ids[] = (int) $id;
        }
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    /**
     * The notification OIDs the Notifications tab submitted as oids[].
     *
     * @return non-empty-list<string> sorted and distinct
     * @throws \InvalidArgumentException
     */
    public static function oids(mixed $raw): array
    {
        if ($raw === null || $raw === [] || $raw === '') {
            throw new \InvalidArgumentException('You must select at least one notification object.');
        }
        if (!is_array($raw) || !array_is_list($raw) || count($raw) > NotificationReceiverActivity::MAX_SELECTION) {
            throw new \InvalidArgumentException('Invalid notification selection.');
        }
        foreach ($raw as $oid) {
            // snmpagent_cache.oid is varchar(50). The MIB parser stores it with
            // a leading dot (.1.3.6.1...), so accept that form as well as bare.
            if (!is_string($oid) || strlen($oid) > 50 || preg_match('/\A\.?[0-9]+(\.[0-9]+)*\z/D', $oid) !== 1) {
                throw new \InvalidArgumentException('Invalid notification selection.');
            }
        }
        $oids = array_values(array_unique($raw));
        sort($oids, SORT_STRING);
        return $oids;
    }
}
