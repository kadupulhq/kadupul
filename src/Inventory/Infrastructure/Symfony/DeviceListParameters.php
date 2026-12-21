<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Infrastructure\Symfony;

use Kadupul\Inventory\Domain\DeviceListCriteria;
use Kadupul\Inventory\Domain\DeviceOrder;

/**
 * Converts the device list's query string to validated criteria and back.
 */
final class DeviceListParameters
{
    /**
     * Builds the list criteria from query parameters, applying defaults for absent ones.
     *
     * @param array<int|string, mixed> $query Query parameters; every filter value must be a string.
     * @throws \InvalidArgumentException When a value is malformed or out of range.
     */
    public static function parse(array $query): DeviceListCriteria
    {
        $strings = [];
        foreach (['q', 'state', 'status', 'sort', 'direction', 'page', 'size', 'site', 'template', 'collector', 'location', 'location_mode'] as $key) {
            if (isset($query[$key])) {
                if (!is_string($query[$key])) {
                    throw new \InvalidArgumentException('Invalid device list filters.');
                }
                $strings[$key] = $query[$key];
            }
        }
        $page = $strings['page'] ?? '1';
        $size = $strings['size'] ?? '25';
        if (!ctype_digit($page) || !ctype_digit($size) || strlen($page) > 6 || strlen($size) > 3) {
            throw new \InvalidArgumentException('Invalid device list filters.');
        }
        $site = $strings['site'] ?? '';
        if ($site !== '' && (!ctype_digit($site) || strlen($site) > 10)) {
            throw new \InvalidArgumentException('Invalid device site.');
        }
        $ids = [];
        foreach (['template', 'collector'] as $key) {
            $value = $strings[$key] ?? '';
            if ($value !== '' && (!ctype_digit($value) || strlen($value) > 8)) {
                throw new \InvalidArgumentException('Invalid device list filters.');
            }
            $ids[$key] = $value === '' ? null : (int) $value;
        }
        $locationMode = $strings['location_mode'] ?? 'all';
        if (!in_array($locationMode, ['all', 'exact'], true)) {
            throw new \InvalidArgumentException('Invalid device list filters.');
        }
        return new DeviceListCriteria($strings['q'] ?? '', $strings['state'] ?? 'all', (int) $page, (int) $size, $strings['status'] ?? 'all', new DeviceOrder($strings['sort'] ?? 'name', $strings['direction'] ?? 'asc'), $site === '' ? null : (int) $site, $ids['template'], $ids['collector'], $locationMode === 'exact' ? ($strings['location'] ?? '') : null);
    }

    /**
     * Reads the list filters carried in a form request's "list" parameter and returns them in normalized form.
     *
     * @param array<int|string, mixed> $query
     * @return array<string, int|string>
     * @throws \InvalidArgumentException When "list" is not an array or its filters are invalid.
     */
    public static function context(array $query): array
    {
        $list = $query['list'] ?? [];
        if (!is_array($list)) {
            throw new \InvalidArgumentException('Invalid device list filters.');
        }
        return self::encode(self::parse($list));
    }

    /**
     * Returns the criteria as query parameters, leaving out template, collector and location filters that are not set.
     *
     * @return array<string, int|string>
     */
    public static function encode(DeviceListCriteria $criteria): array
    {
        return ['q' => $criteria->search, 'state' => $criteria->state, 'status' => $criteria->status,
            'sort' => $criteria->order->field, 'direction' => $criteria->order->direction,
            'page' => $criteria->page, 'size' => $criteria->pageSize, 'site' => $criteria->siteId ?? '']
            + ($criteria->templateId === null ? [] : ['template' => $criteria->templateId])
            + ($criteria->collectorId === null ? [] : ['collector' => $criteria->collectorId])
            + ($criteria->location === null ? [] : ['location_mode' => 'exact', 'location' => $criteria->location]);
    }
}
