<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony;

use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Admission for every RRD Cleaner route: the firewall has resolved a console
 * account (realm 8), and the realm voter must grant Settings/Utilities
 * (realm 15), the realm rrdcleaner.php required. The scan and queue are
 * written on the primary only, so a remote collector refuses after admission.
 */
final readonly class RrdCleanerGate
{
    public const array HEADERS = ['Cache-Control' => 'private, no-store'];
    private const string UTILITIES = 'KADUPUL_REALM_15';

    public function __construct(private Security $security, private TranslatorInterface $translator, private LegacyConfiguration $configuration) {}

    /** The admitted account's ID, or the 401, 403 or 409 response to send instead. */
    public function admit(): int|Response
    {
        $user = $this->security->getUser();
        if ($user === null) {
            return $this->refuse('Access denied.', 401);
        }
        if (!$this->security->isGranted(self::UTILITIES) || preg_match('/\A[1-9][0-9]{0,18}\z/D', $user->getUserIdentifier()) !== 1) {
            return $this->refuse('Access denied.', 403);
        }
        if (($this->configuration->values()['collector_id'] ?? null) !== 1) {
            return $this->refuse('The RRD Cleaner is available on the primary collector only.', 409);
        }
        return (int) $user->getUserIdentifier();
    }

    /** @param array<string, string|int> $parameters */
    public function refuse(string $message, int $status, array $parameters = []): Response
    {
        return new Response($this->translator->trans($message, $parameters, 'rrd_cleaner'), $status, self::HEADERS);
    }
}
