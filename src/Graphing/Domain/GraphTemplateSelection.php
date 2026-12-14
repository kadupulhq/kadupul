<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/**
 * A batch of 1 to 100 graph templates for a bulk action (Delete, Duplicate, Change
 * Settings, Full Sync, Quick Sync), each paired with the revision the confirmation
 * page showed. The revision covers the template's columns and the number of graphs
 * that use it, so a confirmation built before a graph was created from the template,
 * or detached from it, goes stale.
 */
final readonly class GraphTemplateSelection extends TemplateSelection
{
    /** graph_templates.id is a mediumint unsigned. */
    public const int ID_MAX = 16777215;
    /** graph_templates.name is char(255). */
    public const int NAME_LENGTH = 255;
    /** The title format the duplicate confirmation offers. */
    public const string TITLE_FORMAT = '<template_title> (1)';
    public const int TITLE_FORMAT_LENGTH = 255;
    /** The columns of graph_templates the revision covers. */
    public const array REVISION_COLUMNS = ['id', 'name', 'multiple', 'test_source'];
    protected const string CARDINALITY_ERROR = 'Select between 1 and 100 graph templates.';
    protected const string IDENTITY_ERROR = 'Invalid graph template selection.';

    /**
     * The title format of a duplicate: trimmed, one line of at most 255 characters.
     *
     * @throws GraphTemplateRejected when the format is not single-line text
     */
    public static function titleFormat(string $format): string
    {
        $format = trim($format);
        if (preg_match('//u', $format) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $format) === 1 || mb_strlen($format) > self::TITLE_FORMAT_LENGTH) {
            throw new GraphTemplateRejected('Enter single-line text.', [], 'title_format');
        }

        return $format;
    }

    /**
     * The name a duplicate of $name gets: legacy's `<template_title>` substitution,
     * checked against the column width the substitution would overflow.
     *
     * @throws GraphTemplateRejected when the format is not single-line text, or a resulting name is empty or too long
     */
    public static function duplicateName(string $format, string $name): string
    {
        $title = str_replace('<template_title>', $name, self::titleFormat($format));
        if ($title === '') {
            throw new GraphTemplateRejected('Enter a value.', [], 'title_format');
        }
        if (mb_strlen($title) > self::NAME_LENGTH) {
            throw new GraphTemplateRejected('Each new name may have at most %count% characters.', ['%count%' => (string) self::NAME_LENGTH], 'title_format');
        }

        return $title;
    }
}
