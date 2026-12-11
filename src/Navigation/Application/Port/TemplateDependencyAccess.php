<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Navigation\Application\Port;

use Kadupul\Navigation\Contract\TemplateDependencyView;

interface TemplateDependencyAccess
{
    public function authorize(TemplateDependencyView $view): void;
}
