<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Kadupul\Graphing\Application\Port\DataTemplateAccess;
use Kadupul\Graphing\Application\Query\DataTemplateAccessDenied;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsAlias(DataTemplateAccess::class)]
final readonly class DbalDataTemplateAccess implements DataTemplateAccess
{
    /** include/global_arrays.php maps data_templates.php to realm 11. */
    private const int DATA_TEMPLATES_REALM = 11;

    private DbalRealmPolicy $policy;

    public function __construct(
        private ConsoleAccess $console,
        #[Autowire(service: 'doctrine.dbal.web_connection')]
        Connection $database,
    ) {
        $this->policy = new DbalRealmPolicy($database);
    }

    public function authorize(): Actor
    {
        $actor = $this->console->consoleActor();
        if ($actor === null) {
            throw new DataTemplateAccessDenied(true);
        }
        if (!$this->policy->allowsRead($actor->id, self::DATA_TEMPLATES_REALM)) {
            throw new DataTemplateAccessDenied(false);
        }

        return $actor;
    }

    public function assertCurrent(int $actorId): void
    {
        $this->policy->assertTransaction();
        $actor = $this->console->consoleActor();
        if ($actor === null || $actor->id !== $actorId || !$this->policy->allowsWrite($actorId, self::DATA_TEMPLATES_REALM)) {
            throw new DataTemplateAccessDenied($actor === null);
        }
    }
}
