<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Extensions\Infrastructure\Symfony;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;

/** Responses shared by the Plugin Management controllers. */
final readonly class PluginManagementGate
{
    public const array HEADERS = ['Cache-Control' => 'private, no-store'];

    public function __construct(private TranslatorInterface $translator) {}

    public function refuse(int $status): Response
    {
        return new Response($this->translator->trans('Access denied.', [], 'plugins'), $status, self::HEADERS);
    }

    public function message(string $key, int $status): Response
    {
        return new Response($this->translator->trans($key, [], 'plugins'), $status, self::HEADERS);
    }
}
