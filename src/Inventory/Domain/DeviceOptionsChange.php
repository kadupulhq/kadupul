<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Domain;

/**
 * A partial change to the location and polling options, applied to many devices at once.
 * Only the fields present are changed.
 */
final readonly class DeviceOptionsChange
{
    public const DEFAULTS = ['location' => ''] + DevicePolling::DEFAULTS;

    /** @var array<string, string> */
    public array $fields;

    /**
     * Validates the selected fields.
     *
     * @param array<string, mixed> $fields Any subset of the keys in DEFAULTS.
     * @throws \InvalidArgumentException When no supported field is given or a value is invalid.
     */
    public function __construct(array $fields)
    {
        if ($fields === [] || array_diff_key($fields, self::DEFAULTS) !== []) {
            throw new \InvalidArgumentException('Select at least one supported device option.');
        }
        $locationField = [];
        if (array_key_exists('location', $fields)) {
            $location = $fields['location'];
            if (!is_string($location) || !mb_check_encoding($location, 'UTF-8') || mb_strlen($location, 'UTF-8') > 40 || str_contains($location, "\0")) {
                throw new \InvalidArgumentException('Location must be valid text of at most 40 characters.');
            }
            $locationField = ['location' => $location];
        }
        $polling = array_intersect_key($fields, DevicePolling::DEFAULTS);
        $validated = (new DevicePolling(array_replace(DevicePolling::DEFAULTS, $polling)))->fields;
        $this->fields = array_intersect_key($validated, $polling) + $locationField;
    }
}
