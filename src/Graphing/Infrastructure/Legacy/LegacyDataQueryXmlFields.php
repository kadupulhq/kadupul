<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Kadupul\Graphing\Application\Port\DataQueryXmlFields;
use Kadupul\Platform\Contract\LegacyWorkerRunner;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** Runs bin/legacy-data-query-fields.php, so get_data_query_array() stays the only reader of data query XML paths. */
#[AsAlias(DataQueryXmlFields::class)]
final readonly class LegacyDataQueryXmlFields implements DataQueryXmlFields
{
    public const string MARKER = 'KADUPUL_DATA_QUERY_FIELDS_RESULT';
    private const float TIMEOUT = 30.0;

    public function __construct(private LegacyWorkerRunner $worker) {}

    #[\Override]
    public function outputs(int $queryId): ?array
    {
        $run = $this->worker->run('legacy-data-query-fields.php', self::MARKER, ['snmp_query_id' => $queryId], self::TIMEOUT);
        $result = $run['result']['result'] ?? null;
        if (!$run['ok'] || ($run['result']['status'] ?? null) !== 'ok' || !is_array($result) || !in_array($result['xml'] ?? null, ['found', 'missing'], true) || !is_array($result['fields'] ?? null)) {
            throw new \RuntimeException('The data query XML file could not be read.');
        }
        if ($result['xml'] === 'missing') {
            return null;
        }
        $fields = [];
        foreach ($result['fields'] as $name => $label) {
            if (!is_string($label)) {
                throw new \RuntimeException('The data query XML file could not be read.');
            }
            $fields[(string) $name] = $label;
        }
        return $fields;
    }
}
