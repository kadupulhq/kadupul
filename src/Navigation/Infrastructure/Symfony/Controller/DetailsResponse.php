<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Infrastructure\Symfony\Controller;

use Kadupul\Navigation\Application\Query\AdministrationListDenied;
use Kadupul\Navigation\Contract\Management\CatalogParentNotFound;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The responses the management details controllers share once they have checked the signed-in account
 * and run the authorized read: one status for each way the read can end, and the page itself. The
 * controllers keep their own console and realm checks.
 */
final readonly class DetailsResponse
{
    public const array HEADERS = ['Cache-Control' => 'private, no-store'];

    public function __construct(private TranslatorInterface $translator, private Environment $twig) {}

    /** The refusal, missing parent, bad request or temporary failure a read ended in. */
    public function failure(\Throwable $error): Response
    {
        [$message, $status] = match (true) {
            $error instanceof AdministrationListDenied => ['Access denied.', $error->unauthenticated ? 401 : 403],
            $error instanceof CatalogParentNotFound => ['Parent record not found.', 404],
            $error instanceof \InvalidArgumentException => ['Invalid list filters.', 400],
            default => ['Unable to load this list. Reload before retrying.', 502],
        };

        return new Response($this->translator->trans($message, [], 'management'), $status, self::HEADERS);
    }

    /** @param array<string, mixed> $result */
    public function page(Request $request, string $template, array $result): Response
    {
        return new Response($request->isMethod('HEAD') ? '' : $this->twig->render($template, $result), 200, self::HEADERS);
    }
}
