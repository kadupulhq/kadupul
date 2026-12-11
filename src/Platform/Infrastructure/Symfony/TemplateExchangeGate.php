<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Platform\Infrastructure\Symfony;

use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Admission for the template export and import routes: the firewall has
 * resolved a console account (realm 8), and the realm voter must grant
 * Export Templates (16) or Import Templates (17), the realms
 * templates_export.php, templates_import.php and package_import.php required.
 */
final readonly class TemplateExchangeGate
{
    public const array HEADERS = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
    public const string EXPORT = 'KADUPUL_REALM_16';
    public const string IMPORT = 'KADUPUL_REALM_17';

    public function __construct(private Security $security, private TranslatorInterface $translator) {}

    /** The admitted account's ID, or the 401 or 403 response to send instead. */
    public function admit(string $realm): int|Response
    {
        $user = $this->security->getUser();
        if ($user === null) {
            return $this->refuse('Access denied.', 401);
        }
        if (!$this->security->isGranted($realm) || preg_match('/\A[1-9][0-9]{0,18}\z/D', $user->getUserIdentifier()) !== 1) {
            return $this->refuse('Access denied.', 403);
        }

        return (int) $user->getUserIdentifier();
    }

    /** @param array<string, string|int> $parameters */
    public function refuse(string $message, int $status, array $parameters = []): Response
    {
        return new Response($this->translator->trans($message, $parameters, 'template_exchange'), $status, self::HEADERS);
    }
}
