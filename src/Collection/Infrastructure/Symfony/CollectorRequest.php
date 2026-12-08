<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Collection\Infrastructure\Symfony;

use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/** The plain responses the pollers.php replacements share, in the collector domain. */
final class CollectorRequest
{
    public const array HEADERS = ['Cache-Control' => 'private, no-store'];
    public const string DOMAIN = 'collector';

    public static function message(string $message, int $status, TranslatorInterface $translator): Response
    {
        return new Response($translator->trans($message, [], self::DOMAIN), $status, self::HEADERS);
    }


    public static function unavailable(TranslatorInterface $translator): Response
    {
        return self::message('Unable to load the Data Collector. Reload before retrying.', 502, $translator);
    }

    /** Refuses a change posted on a Remote Data Collector: the poller table is replicated from the primary, and the audited write runs only there. */
    public static function refuseChange(Request $request, LegacyConfiguration $configuration, TranslatorInterface $translator): ?Response
    {
        if (!$request->isMethod('POST') || ($configuration->values()['collector_id'] ?? null) === 1) {
            return null;
        }
        return self::message('Data Collectors can only be changed on the Main Data Collector.', 409, $translator);
    }
}
