<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Extensions\Infrastructure\Symfony;

use Kadupul\Platform\Contract\BrowserWorkerAccessDenied;
use Kadupul\Platform\Contract\BrowserWorkerNotStarted;
use Kadupul\Platform\Contract\InstallationUpgradeRequired;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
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

    /**
     * Answers a worker failure by what it proves. Only a worker that started and
     * then failed leaves the outcome unknown; every other failure ran nothing.
     */
    public function workerFailure(\RuntimeException $error, bool $change): Response
    {
        return match (true) {
            // auth.php sent the browser to the installer before any page ran.
            $error instanceof InstallationUpgradeRequired => new RedirectResponse($error->location(), 302, self::HEADERS),
            $error instanceof BrowserWorkerAccessDenied => $this->message('Access denied.', $error->sessionEnded() ? 401 : 403),
            $error instanceof HttpExceptionInterface => $this->message('Invalid selection.', $error->getStatusCode()),
            $error instanceof BrowserWorkerNotStarted => $this->message($change ? 'The form was not submitted. Reload before retrying.' : 'Unable to load this list. Reload before retrying.', 503),
            default => $this->message($change ? 'Operation outcome is unknown. Reload before retrying.' : 'Unable to load this list. Reload before retrying.', 502),
        };
    }
}
