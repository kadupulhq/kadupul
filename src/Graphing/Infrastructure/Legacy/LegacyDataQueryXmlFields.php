<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Kadupul\Graphing\Application\Port\DataQueryXmlFields;
use Kadupul\Graphing\Contract\DataQueryWorker;
use Kadupul\Platform\Contract\DatabaseConnection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** Runs bin/legacy-data-query-fields.php, so get_data_query_array() stays the only reader of data query XML paths. */
#[AsAlias(DataQueryXmlFields::class)]
final readonly class LegacyDataQueryXmlFields implements DataQueryXmlFields
{
    public const string MARKER = 'KADUPUL_DATA_QUERY_FIELDS_RESULT';

    private DataQueryWorker $worker;

    public function __construct(DatabaseConnection $database, string $projectDir)
    {
        $this->worker = new LegacyDataQueryWorker($database, $projectDir);
    }

    #[\Override]
    public function outputs(int $queryId): ?array
    {
        $answer = $this->worker->ask('legacy-data-query-fields.php', '/^' . self::MARKER . '=(\{[^\r\n]+\})$/m', $queryId);

        return match ($answer->result['xml'] ?? null) {
            'found' => $answer->labels(),
            'missing' => null,
            default => throw new \RuntimeException(DataQueryWorker::UNREADABLE),
        };
    }
}
