<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Inventory\Domain;

/**
 * A batch of 1 to 100 device templates for Delete, Duplicate or Sync Devices,
 * each paired with the revision the confirmation page showed. The revision
 * covers the template's columns and, for the delete confirmation, the number
 * of host rows that reference it, so a delete confirmed against a template in use goes stale.
 */
final readonly class DeviceTemplateSelection
{
    public const int MAX = 100;
    /** The title format the duplicate confirmation offers. */
    public const string TITLE_FORMAT = '<template_title> (1)';
    public const int TITLE_FORMAT_LENGTH = 255;

    /** @var array<int, string> SHA-256 revision tokens keyed by device template id, ascending */
    public array $revisions;

    /**
     * @param array<int|string, string> $revisions each checked to be a SHA-256 hash before it is kept
     * @throws \InvalidArgumentException when the ids or revisions are invalid
     */
    public function __construct(array $revisions)
    {
        self::validateIds(array_keys($revisions));
        SelectionIds::normalizeRevisions($revisions, 'Invalid device template selection.');
        $typed = [];
        foreach ($revisions as $id => $revision) {
            $typed[(int) $id] = $revision;
        }
        ksort($typed, SORT_NUMERIC);
        $this->revisions = $typed;
    }

    /**
     * @param array<int|string> $ids
     * @return list<int> ascending and distinct
     * @throws \InvalidArgumentException when there are not 1 to 100 ids, or one is malformed, repeated or beyond the column
     */
    public static function validateIds(array $ids): array
    {
        SelectionIds::normalize($ids, 8, DeviceTemplateSettings::ID_MAX, 'Select between 1 and 100 device templates.', 'Invalid device template selection.');
        $normalized = array_map(static fn(int|string $id): int => (int) $id, array_values($ids));
        sort($normalized, SORT_NUMERIC);

        return $normalized;
    }

    /** @return list<int> */
    public function ids(): array
    {
        return array_keys($this->revisions);
    }

    /**
     * The title a duplicate of $name gets: legacy's `<template_title>` substitution,
     * checked against the column width the substitution would overflow.
     *
     * @throws DeviceTemplateRejected when the format is not single-line text, or a resulting name is empty or too long
     */
    public static function duplicateName(string $format, string $name): string
    {
        $format = trim($format);
        if (preg_match('//u', $format) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $format) === 1 || mb_strlen($format) > self::TITLE_FORMAT_LENGTH) {
            throw new DeviceTemplateRejected('Enter single-line text.', [], 'title_format');
        }
        $title = str_replace('<template_title>', $name, $format);
        if ($title === '') {
            throw new DeviceTemplateRejected('Enter a value.', [], 'title_format');
        }
        if (mb_strlen($title) > DeviceTemplateSettings::NAME_LENGTH) {
            throw new DeviceTemplateRejected('Each new name may have at most %count% characters.', ['%count%' => (string) DeviceTemplateSettings::NAME_LENGTH], 'title_format');
        }

        return $title;
    }
}
