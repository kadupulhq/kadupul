<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Kadupul\Graphing\Application\Port\DataSourceEditorAccess;
use Kadupul\Graphing\Application\Query\DataSourceAccessDenied;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Platform\Contract\DatabaseConnection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

#[AsAlias(DataSourceEditorAccess::class)]
final readonly class LegacyDataSourceEditorAccess implements DataSourceEditorAccess
{
    public const int REALM_ID = 3;

    public function __construct(private ConsoleAccess $console, private DatabaseConnection $database) {}

    #[\Override]
    public function authorize(): Actor
    {
        $actor = $this->console->consoleActor();
        if ($actor === null) {
            throw new DataSourceAccessDenied(true);
        }
        if (!(new LegacyRealmPolicy($this->database))->allows($actor->id, self::REALM_ID)) {
            throw new DataSourceAccessDenied(false);
        }

        return $actor;
    }
}
