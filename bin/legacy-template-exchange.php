<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

// Runs lib/export.php and lib/import.php for the Symfony template export,
// template import and package import pages, away from Symfony's process.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('KADUPUL_REDACT_DATABASE_LOGS', true);
ob_start();
require __DIR__ . '/../include/cli_check.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/export.php';
require_once __DIR__ . '/../lib/import.php';
require_once __DIR__ . '/../lib/poller.php';
require_once __DIR__ . '/../lib/template.php';
require_once __DIR__ . '/../lib/utility.php';
require_once __DIR__ . '/../lib/xml.php';
require_once __DIR__ . '/worker-io.php';

/** Plain text from a lib/import.php message, which may hold escaped values and color spans. */
function template_exchange_text(mixed $value): string
{
    return is_scalar($value) ? trim(html_entity_decode(strip_tags(str_replace('<br>', ' ', (string) $value)), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
}

/** @return list<string> */
function template_exchange_texts(mixed $values): array
{
    return is_array($values) ? array_values(array_filter(array_map(template_exchange_text(...), $values), static fn(string $text): bool => $text !== '')) : [];
}

/**
 * The preview rows templates_import.php and package_import.php built from
 * import_xml_data()'s debug information, as plain text.
 *
 * @return list<array<string, mixed>>
 */
function template_exchange_rows(mixed $debug, mixed $typeNames): array
{
    $typeNames = is_array($typeNames) ? $typeNames : [];
    $rows = [];
    foreach (is_array($debug) ? $debug : [] as $type => $items) {
        if ($type === 'files' || !is_array($items)) {
            continue;
        }
        foreach ($items as $item) {
            if (!is_array($item) || !is_string($item['hash'] ?? null)) {
                continue;
            }
            $status = in_array($item['type'] ?? null, ['new', 'updated', 'unchanged', 'damaged'], true) ? $item['type'] : 'unchanged';
            $met = 0;
            $unmet = 0;
            foreach (is_array($item['dep'] ?? null) ? $item['dep'] : [] as $state) {
                $state === 'met' ? $met++ : $unmet++;
            }
            $hash = $item['hash'];
            $row = $rows[$hash] ?? [
                'hash' => $hash,
                'type' => template_exchange_text($typeNames[$type] ?? $type),
                'name' => template_exchange_text($item['title'] ?? ''),
                'status' => $status,
                'met' => 0,
                'unmet' => 0,
                'differences' => [],
                'orphans' => [],
            ];
            // A hash reported twice keeps its first status, as the legacy table showed first.
            $row['met'] += $met;
            $row['unmet'] += $unmet;
            $row['differences'] = array_values(array_unique([...$row['differences'], ...template_exchange_texts($item['differences'] ?? [])]));
            $row['orphans'] = array_values(array_unique([...$row['orphans'], ...template_exchange_texts($item['orphans'] ?? [])]));
            $rows[$hash] = $row;
        }
    }

    // Legacy listed the most recently imported item first.
    return array_reverse(array_values($rows));
}

/** @return list<string> */
function template_exchange_messages(mixed $codes, mixed $catalog): array
{
    $texts = [];
    foreach (is_array($codes) ? $codes : [] as $code) {
        if (is_array($catalog) && (is_int($code) || is_string($code)) && isset($catalog[$code]['message'])) {
            $texts[] = template_exchange_text($catalog[$code]['message']);
        }
    }

    return array_values(array_unique($texts));
}

/**
 * The worker result of a template preview or import, as templates_import.php
 * decided it: an import succeeds only when import_xml_data() did not fail and
 * added no import message, so a file that only adds a message did not import,
 * while one that leaves nothing to change still succeeds. A preview of a file
 * that does not read reports a message.
 *
 * @param list<string> $texts
 *
 * @return array<string, mixed>
 */
function template_exchange_template_result(bool $preview, mixed $debug, array $texts, mixed $typeNames): array
{
    if (!$preview) {
        return ['succeeded' => $debug !== false && $texts === [], 'messages' => $texts, 'files' => []];
    }
    if ($debug === false && $texts === []) {
        $texts = ['The XML file could not be read.'];
    }

    return ['templates' => $debug === false ? [] : template_exchange_rows($debug, $typeNames), 'files' => [], 'messages' => $texts];
}

/** @return array{int, bool} the profile id and whether data templates import as new, as both pages chose them */
function template_exchange_profile(int $profile, string $kind): array
{
    if ($profile === 0) {
        return [(int) db_fetch_cell('SELECT id FROM data_source_profiles ORDER BY `default` DESC LIMIT 1'), $kind === 'template'];
    }

    return [$profile, false];
}

/** Text from a file of at most $limit bytes. */
function template_exchange_read(string $path, int $limit): string
{
    $bytes = is_file($path) ? file_get_contents($path, false, null, 0, $limit + 1) : false;
    if (!is_string($bytes) || $bytes === '' || strlen($bytes) > $limit) {
        throw new InvalidArgumentException('Invalid file');
    }

    return $bytes;
}

/**
 * The installed counterpart of a package file, or null when the name points
 * outside the script and resource directories import_package() writes.
 */
function template_exchange_installed_path(string $name, string $basePath): ?string
{
    $normalized = \Kadupul\Platform\Infrastructure\Package\VerifiedPackage::normalize($name);
    if (str_contains($normalized, "\0") || preg_match('#(^|/)\.\.(/|$)#', $normalized) || preg_match('#\A(plugins/[A-Za-z0-9_-]+/)?(scripts|resource)/#', $normalized) !== 1) {
        return null;
    }
    $path = validate_relative_path_within($normalized, $basePath);

    return $path === false ? null : $path;
}

$status = 'failed';
$result = [];
try {
    $command = \Kadupul\LegacyWorker\read_json_command(STDIN, 1048576, 8, InvalidArgumentException::class, 'Payload too large');
    $operation = is_array($command) ? ($command['operation'] ?? null) : null;
    $allowed = match ($operation) {
        'export' => ['operation', 'actor', 'type', 'id', 'dependencies'],
        'preview' => ['operation', 'actor', 'kind', 'path', 'options'],
        'import' => ['operation', 'actor', 'kind', 'path', 'options', 'hashes', 'files'],
        'diff' => ['operation', 'actor', 'path', 'file'],
        default => null,
    };
    if ($allowed === null || array_diff(array_keys($command), $allowed) !== [] || array_diff($allowed, array_keys($command)) !== []
        || !is_int($command['actor']) || $command['actor'] < 1) {
        throw new InvalidArgumentException('Invalid command');
    }
    $actor = db_fetch_row_prepared('SELECT id, username, enabled, locked FROM user_auth WHERE id = ?', [$command['actor']]);
    $realm = $operation === 'export' ? 16 : 17;
    if (!$actor || $actor['enabled'] !== 'on' || $actor['locked'] === 'on' || (int) get_guest_account() === $command['actor']
        || !cacti_authorize_has_realm($command['actor'], 8) || !cacti_authorize_has_realm($command['actor'], $realm)) {
        $status = 'denied';
        throw new RuntimeException('Access denied');
    }

    if ($operation === 'export') {
        if (!is_string($command['type']) || !isset($export_types[$command['type']]) || !is_int($command['id']) || $command['id'] < 1 || !is_bool($command['dependencies'])) {
            throw new InvalidArgumentException('Invalid command');
        }
        $export_errors = 0;
        $xml = get_item_xml($command['type'], $command['id'], $command['dependencies']);
        $result = ['xml' => is_string($xml) ? $xml : '', 'errors' => (int) $export_errors];
        $status = 'ok';
    } elseif ($operation === 'diff') {
        if (!is_string($command['path']) || !is_string($command['file']) || $command['file'] === '' || strlen($command['file']) > 512) {
            throw new InvalidArgumentException('Invalid command');
        }
        $package = import_package_verified($command['path']);
        if ($package === false) {
            throw new RuntimeException('Package not verified');
        }
        $installed = template_exchange_installed_path($command['file'], (string) $config['base_path']);
        if ($installed === null) {
            throw new InvalidArgumentException('Invalid file');
        }
        try {
            $new = $package->file($command['file']);
        } catch (\Kadupul\Platform\Infrastructure\Package\PackageRejected) {
            $new = null;
        }
        $old = is_file($installed) ? file_get_contents($installed) : false;
        require_once __DIR__ . '/../include/vendor/phpdiff/Diff.php';
        $lines = static fn(?string $text): array => $text === null ? [] : explode("\n", str_replace("\n\r", "\n", $text));
        $diff = new Diff($lines(is_string($old) ? $old : null), $lines($new), ['ignoreWhitespace' => true, 'ignoreCase' => false]);
        $oldLines = $lines(is_string($old) ? $old : null);
        $newLines = $lines($new);
        $groups = [];
        foreach ($diff->getGroupedOpcodes() as $group) {
            $blocks = [];
            foreach ($group as [$tag, $i1, $i2, $j1, $j2]) {
                $blocks[] = ['tag' => $tag, 'old' => array_slice($oldLines, $i1, $i2 - $i1), 'new' => array_slice($newLines, $j1, $j2 - $j1)];
            }
            $groups[] = $blocks;
        }
        $result = ['installed' => is_string($old), 'packaged' => $new !== null, 'groups' => $groups];
        $status = 'ok';
    } else {
        // lib/import.php reads $preview_only and fills $import_messages as globals; this is file scope.
        $options = $command['options'];
        $kind = $command['kind'];
        if (!in_array($kind, ['template', 'package'], true) || !is_string($command['path']) || !is_array($options)
            || array_diff(array_keys($options), ['profile', 'remove_orphans', 'replace_svalues', 'image_format', 'graph_width', 'graph_height']) !== []
            || !is_int($options['profile'] ?? null) || $options['profile'] < 0 || !is_bool($options['remove_orphans'] ?? null) || !is_bool($options['replace_svalues'] ?? null)) {
            throw new InvalidArgumentException('Invalid command');
        }
        // lib/import.php reads these overrides from the request, as the pages passed them.
        foreach (['image_format', 'graph_width', 'graph_height'] as $field) {
            if (!is_int($options[$field] ?? null) || $options[$field] < 1) {
                throw new InvalidArgumentException('Invalid command');
            }
            set_request_var($field, (string) $options[$field]);
        }
        $hashes = $command['hashes'] ?? [];
        $files = $command['files'] ?? [];
        foreach ([$hashes, $files] as $list) {
            if (!is_array($list) || !array_is_list($list) || array_filter($list, 'is_string') !== $list) {
                throw new InvalidArgumentException('Invalid command');
            }
        }
        [$profile, $asNew] = template_exchange_profile($options['profile'], $kind);
        $preview = $operation === 'preview';
        $import_messages = [];

        if ($kind === 'template') {
            $preview_only = $preview;
            $xml = template_exchange_read($command['path'], 16 * 1024 * 1024);
            $debug = import_xml_data($xml, $asNew, $profile, $options['remove_orphans'], $options['replace_svalues'], $hashes);
            // $messages is lib's message catalog at this scope; keep the texts apart.
            $texts = template_exchange_messages($import_messages, $messages);
            $result = template_exchange_template_result($preview, $debug, $texts, $hash_type_names);
        } else {
            $details = import_package_get_details($command['path']);
            if ($details === []) {
                throw new RuntimeException('Package not verified');
            }
            // package_import.php imported nothing of the other kind when only one kind was selected.
            if ($files !== [] && $hashes === []) {
                $hashes = ['dont import'];
            } elseif ($hashes !== [] && $files === []) {
                $files = ['dont import'];
            }
            $class = is_string($details['class'] ?? null) ? $details['class'] : '';
            $data = import_package($command['path'], $profile, $options['remove_orphans'], $options['replace_svalues'], $preview, false, false, $hashes, $files, $class);
            $fileStatus = is_array($data) && is_array($data[1] ?? null) ? $data[1] : [];
            if ($preview) {
                $listed = [];
                foreach ($fileStatus as $name => $state) {
                    $listed[] = ['name' => (string) $name, 'statuses' => array_values(array_map('trim', explode(',', (string) $state)))];
                }
                $result = [
                    'templates' => is_array($data) ? template_exchange_rows($data[0] ?? [], $hash_type_names) : [],
                    'files' => $listed,
                    'messages' => $data === false ? ['The package could not be previewed.'] : [],
                    'package' => [
                        'name' => template_exchange_text($details['name'] ?? ''),
                        'author' => template_exchange_text($details['author'] ?? ''),
                        'homepage' => template_exchange_text($details['homepage'] ?? ''),
                        'email' => template_exchange_text($details['email'] ?? ''),
                        'version' => template_exchange_text($details['version'] ?? ''),
                        'copyright' => template_exchange_text($details['copyright'] ?? ''),
                        'class' => template_exchange_text($device_classes[$class] ?? ''),
                    ],
                ];
            } else {
                $written = [];
                foreach ($fileStatus as $name => $state) {
                    $written[(string) $name] = template_exchange_text($state);
                }
                $result = ['succeeded' => $data !== false, 'messages' => template_exchange_messages($import_messages, $messages), 'files' => $written];
            }
        }
        $status = 'ok';
    }
} catch (InvalidArgumentException) {
    $status = 'invalid';
} catch (Throwable $error) {
    if ($status !== 'denied') {
        cacti_log('ERROR: Template exchange worker failed: ' . get_class($error), false, 'IMPORT');
    }
}
ob_end_clean();
echo 'KADUPUL_TEMPLATE_EXCHANGE_RESULT=' . json_encode(['status' => $status] + $result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . PHP_EOL;
exit($status === 'ok' ? 0 : 1);
