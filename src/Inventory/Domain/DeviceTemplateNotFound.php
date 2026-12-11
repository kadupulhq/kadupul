<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Domain;

/** The device template, or the graph template or data query being linked, does not exist. */
final class DeviceTemplateNotFound extends \RuntimeException {}
