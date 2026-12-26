<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Infrastructure\Symfony;

use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Twig\Environment;
use Twig\TemplateWrapper;

/** Keep the native header and session hooks in their original execution scope. */
#[Autoconfigure(public: true)]
final readonly class ChangePasswordPage
{
    private TemplateWrapper $template;

    public function __construct(Environment $twig)
    {
        $this->template = $twig->load('identity_access/change_password.html.twig');
    }

    public function begin(): string
    {
        return $this->template->renderBlock('begin');
    }

    /** @param array<string, bool|int|string|list<string>> $fields */
    public function form(array $fields): string
    {
        return $this->template->renderBlock('form', $fields);
    }

    public function end(): string
    {
        return $this->template->renderBlock('end');
    }
}
