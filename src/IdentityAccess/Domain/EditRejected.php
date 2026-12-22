<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\IdentityAccess\Domain;

/** A submitted value is refused. The message is an untranslated key, and $field names the form field it concerns. */
abstract class EditRejected extends \RuntimeException
{
    /** @param array<string, int|string> $parameters translation parameters for the message */
    public function __construct(
        string $message,
        public readonly ?string $field = null,
        public readonly array $parameters = [],
    ) {
        parent::__construct($message);
    }
}
