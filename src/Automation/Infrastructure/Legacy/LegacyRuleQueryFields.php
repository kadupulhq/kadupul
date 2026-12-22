<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Automation\Infrastructure\Legacy;

use Kadupul\Automation\Application\Port\RuleQueryFields;
use Kadupul\Graphing\Contract\DataQueryWorker;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/** Runs bin/legacy-automation-rule-fields.php, so get_data_query_array() stays the only reader of data query XML paths. */
#[AsAlias(RuleQueryFields::class)]
final readonly class LegacyRuleQueryFields implements RuleQueryFields
{
    public const string MARKER = 'KADUPUL_AUTOMATION_RULE_FIELDS_RESULT';

    public function __construct(private DataQueryWorker $worker) {}

    #[\Override]
    public function inputs(int $queryId): array
    {
        // The answer must be the whole output.
        $answer = $this->worker->ask('legacy-automation-rule-fields.php', '/\A' . self::MARKER . '=(\{[^\r\n]+\})\r?\n?\z/', $queryId);
        if (($answer->result['query_id'] ?? null) !== $queryId) {
            throw new \RuntimeException(DataQueryWorker::UNREADABLE);
        }

        return $answer->labels();
    }
}
