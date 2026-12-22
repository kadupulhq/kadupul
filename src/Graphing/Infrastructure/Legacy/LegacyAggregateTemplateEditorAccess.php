<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Graphing\Application\Port\AggregateTemplateEditorAccess;
use Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied;
use Kadupul\Platform\Contract\DatabaseConnection;

/**
 * The console account rules with the Aggregate Templates realm, which
 * include/global_arrays.php assigns to aggregate_templates.php. The worker that
 * writes repeats the check under locks inside its transaction.
 */
final readonly class LegacyAggregateTemplateEditorAccess implements AggregateTemplateEditorAccess
{
    public const int REALM_ID = 5;

    public function __construct(private ConsoleAccess $console, private DatabaseConnection $database) {}

    #[\Override]
    public function authorize(): Actor
    {
        $actor = $this->console->consoleActor();
        if ($actor === null) {
            throw new AggregateTemplateAccessDenied(true);
        }
        if (!(new LegacyRealmPolicy($this->database))->allows($actor->id, self::REALM_ID)) {
            throw new AggregateTemplateAccessDenied(false);
        }

        return $actor;
    }
}
