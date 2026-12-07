<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Graphing\Infrastructure\Legacy;

use Kadupul\Graphing\Application\Port\DataQueryXmlFields;
use Kadupul\Platform\Contract\DatabaseConnection;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Process\Process;

/** Runs bin/legacy-data-query-fields.php, so get_data_query_array() stays the only reader of data query XML paths. */
#[AsAlias(DataQueryXmlFields::class)]
final readonly class LegacyDataQueryXmlFields implements DataQueryXmlFields
{
    public const string MARKER = 'KADUPUL_DATA_QUERY_FIELDS_RESULT';
    private const float TIMEOUT = 30.0;
    private const string UNREADABLE = 'The data query XML file could not be read.';

    public function __construct(private DatabaseConnection $database, private string $projectDir) {}

    #[\Override]
    public function outputs(int $queryId): ?array
    {
        $process = new Process(
            [$this->php(), $this->projectDir . '/bin/legacy-data-query-fields.php'],
            $this->projectDir,
            null,
            json_encode(['snmp_query_id' => $queryId], JSON_THROW_ON_ERROR),
            self::TIMEOUT
        );
        $process->run();
        if (!$process->isSuccessful() || preg_match('/^' . self::MARKER . '=(\{[^\r\n]+\})$/m', $process->getOutput(), $match) !== 1) {
            throw new \RuntimeException(self::UNREADABLE);
        }
        $answer = json_decode($match[1], true, 16);
        $result = is_array($answer) ? ($answer['result'] ?? null) : null;
        if (!is_array($answer) || ($answer['status'] ?? null) !== 'ok' || !is_array($result) || !in_array($result['xml'] ?? null, ['found', 'missing'], true)
            || !is_array($result['fields'] ?? null)) {
            throw new \RuntimeException(self::UNREADABLE);
        }
        if ($result['xml'] === 'missing') {
            return null;
        }
        $fields = [];
        foreach ($result['fields'] as $name => $label) {
            if (!is_string($label)) {
                throw new \RuntimeException(self::UNREADABLE);
            }
            $fields[(string) $name] = $label;
        }
        return $fields;
    }

    private function php(): string
    {
        $setting = $this->database->get()->query("SELECT value FROM settings WHERE name = 'path_php_binary'");
        $configured = $setting === false ? false : $setting->fetchColumn();
        // This runs in web requests, where PHP_BINARY names the server rather than the CLI interpreter.
        return is_string($configured) && trim($configured) !== '' ? trim($configured) : PHP_BINDIR . (PHP_OS_FAMILY === 'Windows' ? '/php.exe' : '/php');
    }
}
