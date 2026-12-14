<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Domain;

/**
 * A batch of 1 to 100 aggregate templates for Delete, each paired with the
 * revision the confirmation page showed. The revision covers the template's
 * columns and the number of aggregate graphs that use it, so a delete
 * confirmed before a graph was created from the template, or detached from it, goes stale.
 */
final readonly class AggregateTemplateSelection extends TemplateSelection
{
    /** aggregate_graph_templates.id is an unsigned int. */
    public const int ID_MAX = 4294967295;
    /** The columns of aggregate_graph_templates the revision covers. */
    public const array REVISION_COLUMNS = ['id', 'name', 'graph_template_id', 'gprint_prefix', 'gprint_format', 'graph_type', 'total', 'total_type', 'total_prefix', 'order_type', 'user_id'];
    protected const string CARDINALITY_ERROR = 'Select between 1 and 100 aggregate templates.';
    protected const string IDENTITY_ERROR = 'Invalid aggregate template selection.';
}
