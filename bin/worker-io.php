<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Shared steps of the bin/legacy-*.php workers: reading the command, taking the
// database, answering a refusal and printing the result. Plain PHP with no
// autoloader, so a worker may load it before its bootstrap. The name is not
// legacy-*.php, so the worker runner refuses to start it as a worker.

namespace Kadupul\LegacyWorker;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * Reads one JSON command of at most $maxBytes bytes from $stream.
 *
 * Each worker passes its own cap, depth and oversize exception, since its catch
 * blocks map exception classes to result statuses. A read failure still ends in
 * the TypeError from strlen(), as the inline code did.
 *
 * @param resource $stream
 * @param int<0, max> $maxBytes
 * @param int<1, max> $depth
 * @param class-string<\Throwable> $oversize
 * @throws \JsonException when the input is not JSON or nests deeper than $depth
 */
function read_json_command($stream, int $maxBytes, int $depth, string $oversize = \RuntimeException::class, string $message = 'Payload too large'): mixed
{
    $input = stream_get_contents($stream, $maxBytes + 1);
    if (strlen($input) > $maxBytes) {
        throw new $oversize($message);
    }

    return json_decode($input, true, $depth, JSON_THROW_ON_ERROR);
}

/**
 * Ends every output buffer, innermost first, with $end: ob_end_clean(...)
 * discards what a buffer holds and ob_end_flush(...) passes it on.
 *
 * A buffer opened without PHP_OUTPUT_HANDLER_REMOVABLE cannot be ended, and
 * PHP still flushes it to stdout at exit. Stops at the first buffer that is
 * not ended, rather than retrying it for ever, and returns false so that the
 * worker can decide how to report a result it cannot print cleanly.
 *
 * @param \Closure(): bool $end
 */
function end_output_buffers(\Closure $end): bool
{
    while (($level = ob_get_level()) > 0) {
        if (!$end() || ob_get_level() >= $level) {
            return false;
        }
    }

    return true;
}

/**
 * The RRDtool command of a graph ("print_source" in $options), or what RRDtool
 * answers to it ("get_error"), as text. rrdtool_function_graph() prints the
 * command, as HTML, and an error of RRDtool; it returns only "OK", or why it did
 * not build the command.
 *
 * @param array<string, mixed> $options
 */
function rrdtool_graph_text(int $graph, int $actor, array $options): string
{
    $meta = [];
    ob_start();
    try {
        $answer = @\rrdtool_function_graph($graph, 1, $options + ['output_flag' => RRDTOOL_OUTPUT_STDERR], '', $meta, $actor);
    } finally {
        $printed = (string) ob_get_clean();
    }
    if (isset($options['print_source'])) {
        $printed = html_entity_decode(strip_tags(str_replace('</pre>', PHP_EOL, $printed)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    return trim($printed . (is_string($answer) ? $answer : ''));
}

/**
 * Lets legacy output through unchanged and returns the function that prints the
 * result marker, on a line of its own, after that output.
 *
 * @return \Closure(string, array<mixed>, int): void
 */
function pass_through_output(): \Closure
{
    $endsWithNewline = true;
    ob_start(static function (string $chunk) use (&$endsWithNewline): string {
        if ($chunk !== '') {
            $endsWithNewline = str_ends_with($chunk, "\n");
        }

        return $chunk;
    }, 1);

    return static function (string $marker, array $result, int $flags) use (&$endsWithNewline): void {
        ob_end_flush();
        if (!$endsWithNewline) {
            echo PHP_EOL;
        }
        echo $marker . '=' . json_encode($result, $flags) . PHP_EOL;
    };
}

/**
 * Whether the decoded input is an editor command: {actor, action, id, nonce,
 * payload} and nothing else, naming one of $actions and an id up to $maxId.
 *
 * @param list<string> $actions
 */
function is_command_envelope(mixed $command, array $actions, int $maxId): bool
{
    return is_array($command)
        && array_diff(array_keys($command), ['actor', 'action', 'id', 'nonce', 'payload']) === []
        && is_int($command['actor'] ?? null) && $command['actor'] >= 1
        && is_int($command['id'] ?? null) && $command['id'] >= 0 && $command['id'] <= $maxId
        && is_string($command['nonce'] ?? null) && preg_match('/\A[a-f0-9]{32}\z/', $command['nonce']) === 1
        && in_array($command['action'] ?? null, $actions, true)
        && is_array($command['payload'] ?? null);
}

/**
 * The connection the bootstrap opened for the configured database, set to throw.
 * A command that $needsPrimary is refused on a collector.
 *
 * @param array<string, mixed> $sessions the bootstrap's $database_sessions
 * @param string $key the configured "host:port:database"
 * @throws \RuntimeException with $refusal when there is no such connection
 */
function database_connection(array $sessions, string $key, mixed $pollerId, bool $needsPrimary = true, string $refusal = 'Primary database required.'): \PDO
{
    $db = $sessions[$key] ?? null;
    if (!$db instanceof \PDO || ($needsPrimary && (int) $pollerId !== 1)) {
        throw new \RuntimeException($refusal);
    }
    $db->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

    return $db;
}

function begin_repeatable_read(\PDO $db): void
{
    $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    if (!$db->beginTransaction()) {
        throw new \RuntimeException('Transaction unavailable.');
    }
}

/** Undoes whatever the worker has not committed. */
function roll_back(?\PDO $db): void
{
    if ($db !== null && $db->inTransaction()) {
        $db->rollBack();
    }
}

/**
 * The session the legacy validators and libraries report through.
 *
 * @return array{sess_user_id: int, sess_error_fields: array<never>, sess_field_values: array<never>, sess_messages: array<never>}
 */
function editor_session(int $actor): array
{
    return ['sess_user_id' => $actor, 'sess_error_fields' => [], 'sess_field_values' => [], 'sess_messages' => []];
}

/**
 * Whether a list can search for this regular expression. validate_is_regex()
 * compiles it under its own match limits. db_qstr_rlike() then drops "|", "{"
 * and "}", so what is left has to be an expression too, and in UTF-8, as the
 * database reads it: "[ü-é]" is a range of bytes, but not of characters.
 */
function is_list_search(string $search): bool
{
    return \is_usable_regex($search) && \is_usable_regex(str_replace(['|', '{', '}'], '', $search), "\x01(*UTF)", "\x01");
}

/**
 * The answer of the graph, data source and graph creation workers to a command
 * that threw: a refusal is "rejected", and any other failure names its class.
 * A denial keeps $result.
 *
 * @param array<mixed> $result what the worker had put in its answer
 * @param class-string<\Throwable> $notFound
 * @param class-string<\Throwable> $rejected with public field and parameters
 * @param class-string<\Throwable>|null $conflict
 * @return array{string, array<mixed>} status and result
 */
function editor_failure(\Throwable $error, array $result, string $notFound, string $rejected, ?string $conflict = null): array
{
    return match (true) {
        $error instanceof \DataInputWorkerDenied => ['denied', $result],
        $error instanceof $notFound => ['not_found', ['message' => $error->getMessage()]],
        $conflict !== null && $error instanceof $conflict => ['conflict', ['message' => $error->getMessage()]],
        $error instanceof $rejected => ['rejected', ['message' => $error->getMessage(), 'field' => $error->field, 'parameters' => $error->parameters]],
        $error instanceof \InvalidArgumentException, $error instanceof \JsonException => ['rejected', ['message' => 'Invalid command.', 'field' => null, 'parameters' => []]],
        default => ['failed', ['error' => $error::class]],
    };
}

/**
 * The answer of the template and data query workers to a command that threw: a
 * refusal is "invalid". Any other failure is logged as "$operation failed" with
 * the class and place only, since a message can carry stored values. A denial,
 * a conflict and a failure keep $result.
 *
 * @param array<mixed> $result what the worker had put in its answer
 * @param class-string<\Throwable> $notFound
 * @param class-string<\Throwable> $rejected with public parameters and field; it may extend InvalidArgumentException
 * @param class-string<\Throwable> $conflict
 * @return array{string, array<mixed>} status and result
 */
function form_failure(\Throwable $error, array $result, string $notFound, string $rejected, string $conflict, string $operation, string $environ): array
{
    if ($error instanceof \DataInputWorkerDenied) {
        return ['denied', $result];
    }
    if ($error instanceof $conflict) {
        return ['conflict', $result];
    }
    if ($error instanceof $notFound) {
        return ['not_found', ['message' => $error->getMessage()]];
    }
    if ($error instanceof $rejected) {
        return ['invalid', ['message' => $error->getMessage(), 'parameters' => $error->parameters, 'field' => $error->field]];
    }
    if ($error instanceof \InvalidArgumentException || $error instanceof \JsonException) {
        return ['invalid', ['message' => 'Invalid command.', 'parameters' => [], 'field' => null]];
    }
    cacti_log($operation . ' failed (' . $error::class . ' at ' . basename($error->getFile()) . ':' . $error->getLine() . ').', false, $environ);

    return ['failed', $result];
}

/**
 * The framed result line of an editor command, echoing what the command named so
 * that the caller can match the answer to its call.
 *
 * @param array<mixed> $result
 */
function command_result(string $marker, mixed $command, string $status, array $result): string
{
    $command = is_array($command) ? $command : [];

    return $marker . '=' . json_encode([
        'actor' => $command['actor'] ?? 0,
        'action' => $command['action'] ?? '',
        'request_id' => $command['id'] ?? 0,
        'nonce' => $command['nonce'] ?? '',
        'status' => $status,
        'result' => $result,
    ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
}

/**
 * The data query a column listing worker is asked about, as {"snmp_query_id":n}.
 *
 * @throws \RuntimeException|\JsonException when STDIN holds anything else
 */
function read_data_query_id(): int
{
    $command = read_json_command(STDIN, 200, 2);
    if (!is_array($command) || array_keys($command) !== ['snmp_query_id'] || !is_int($command['snmp_query_id']) || $command['snmp_query_id'] < 1) {
        throw new \RuntimeException('Invalid command');
    }

    return $command['snmp_query_id'];
}

/**
 * The columns of a data query's XML file that have one of $directions, in the
 * file's order.
 *
 * @param mixed $xml what get_data_query_array() returned
 * @param list<string> $directions
 * @return array<string> each column's display name, "" when the file gives none, keyed by column
 */
function data_query_columns(mixed $xml, array $directions): array
{
    $columns = [];
    foreach (is_array($xml) && is_array($xml['fields'] ?? null) ? $xml['fields'] : [] as $name => $field) {
        if (is_array($field) && in_array($field['direction'] ?? null, $directions, true)) {
            $columns[(string) $name] = is_scalar($field['name'] ?? null) ? (string) $field['name'] : '';
        }
    }

    return $columns;
}

/**
 * The sites, and the devices of the chosen site the actor may manage, that the
 * graph and data source lists filter by.
 *
 * @param int $siteId 0 for devices without a site, below 0 for every site
 * @param string $allowedDevicesSql the ids from get_allowed_management_device_ids_sql()
 * @return array{sites: list<array{id: int, name: string}>, devices: list<array{id: int, name: string}>}
 */
function site_and_device_choices(int $siteId, string $allowedDevicesSql): array
{
    $choice = static fn(array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name']];
    $sites = array_map($choice, db_fetch_assoc('SELECT id, name FROM sites ORDER BY name'));
    $siteClause = $siteId > 0 ? ' AND site_id = ' . $siteId : ($siteId === 0 ? ' AND (site_id = 0 OR site_id IS NULL)' : '');
    $devices = array_map($choice, db_fetch_assoc("SELECT id, CONCAT_WS('', description, ' (', hostname, ')') AS name FROM host WHERE id IN ($allowedDevicesSql)$siteClause ORDER BY description, hostname"));

    return ['sites' => array_values($sites), 'devices' => array_values($devices)];
}
