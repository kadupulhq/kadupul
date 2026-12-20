<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

use Kadupul\Graphing\Domain\DataTemplateConflict;
use Kadupul\Graphing\Domain\DataTemplateEdit;
use Kadupul\Graphing\Domain\DataTemplateNotFound;
use Kadupul\Graphing\Domain\DataTemplateRejected;
use Kadupul\Graphing\Domain\DataTemplateSelection;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('KADUPUL_REDACT_DATABASE_LOGS', true);
define('KADUPUL_THROW_DATABASE_ERRORS', true);
ob_start();
require __DIR__ . '/../include/cli_check.php';
require_once __DIR__ . '/../lib/data_input_worker.php';
require_once __DIR__ . '/worker-io.php';
foreach (['api_data_source', 'api_tree', 'html_tree', 'poller', 'template', 'utility'] as $library) {
    require_once __DIR__ . "/../lib/$library.php";
}

const DATA_TEMPLATE_MARKER = 'KADUPUL_DATA_TEMPLATE_RESULT';
const DATA_TEMPLATE_SNMP_GET_HASH = '3eb92bb845b9660a7445cf9740726522';

/** @param array<string, mixed> $field */
function dataTemplateWorkerIsSecret(array $field): bool
{
    $haystack = strtolower((string) ($field['data_name'] ?? '') . ' ' . (string) ($field['type_code'] ?? '') . ' ' . (string) ($field['name'] ?? ''));

    return str_contains($haystack, 'password') || str_contains($haystack, 'passphrase') || str_contains($haystack, 'priv_pass') || str_contains($haystack, 'auth_pass');
}

/** @return ?array<string, string> */
function dataTemplateWorkerRow(PDO $db, int $id, bool $lock): ?array
{
    $stmt = $db->prepare('SELECT id, hash, name FROM data_template WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return is_array($row) ? array_map('strval', $row) : null;
}

/** @return array<string, string|null> */
function dataTemplateWorkerDataRow(PDO $db, int $id, bool $lock): array
{
    $stmt = $db->prepare('SELECT * FROM data_template_data WHERE data_template_id = ? AND local_data_id = 0 ORDER BY id LIMIT 1' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([$id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return is_array($row) ? $row : [];
}

/** @return list<array<string, string|null>> */
function dataTemplateWorkerRrdRows(PDO $db, int $id, bool $lock): array
{
    $stmt = $db->prepare('SELECT * FROM data_template_rrd WHERE data_template_id = ? AND local_data_id = 0 ORDER BY data_source_name, id' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([$id]);
    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        if (is_array($row)) {
            $rows[] = array_map(static fn(mixed $val): ?string => $val === null ? null : (string) $val, $row);
        }
    }

    return $rows;
}

/**
 * Counts local data sources using the template (under shared lock when mutating).
 */
function dataTemplateWorkerInstanceCount(PDO $db, int $id, bool $lock): int
{
    $suffix = $lock ? ' LOCK IN SHARE MODE' : '';
    $total = 0;
    foreach ([
        "SELECT COUNT(*) FROM data_local WHERE data_template_id = ?$suffix",
        "SELECT COUNT(*) FROM data_template_data WHERE data_template_id = ? AND local_data_id <> 0$suffix",
        "SELECT COUNT(*) FROM data_template_rrd WHERE data_template_id = ? AND local_data_id <> 0$suffix",
    ] as $sql) {
        $stmt = $db->prepare($sql);
        $stmt->execute([$id]);
        $total = max($total, (int) $stmt->fetchColumn());
    }

    return $total;
}

/**
 * Counts external graph template / graph item references pointing to this template's RRD definitions.
 */
function dataTemplateWorkerGraphReferenceCount(PDO $db, int $id, bool $lock): int
{
    $stmt = $db->prepare('SELECT COUNT(*) FROM data_template_rrd r INNER JOIN graph_templates_item g ON g.task_item_id = r.id WHERE r.data_template_id = ? AND r.local_data_id = 0' . ($lock ? ' LOCK IN SHARE MODE' : ''));
    $stmt->execute([$id]);

    return (int) $stmt->fetchColumn();
}

/** @return array<int, array{t_value: string, value: string}> keyed by data_input_field_id */
function dataTemplateWorkerCustomValues(PDO $db, int $dataRowId, bool $lock): array
{
    if ($dataRowId < 1) {
        return [];
    }
    $stmt = $db->prepare('SELECT data_input_field_id, t_value, value FROM data_input_data WHERE data_template_data_id = ? ORDER BY data_input_field_id' . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute([$dataRowId]);
    $values = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $values[(int) $row['data_input_field_id']] = [
            't_value' => (string) ($row['t_value'] ?? ''),
            'value' => (string) ($row['value'] ?? ''),
        ];
    }

    return $values;
}

function dataTemplateWorkerRevision(
    array $templateRow,
    array $dataRow,
    array $rrdRows,
    array $customValues,
    int $instanceCount,
): string {
    ksort($templateRow);
    ksort($dataRow);
    $normalizedRrds = [];
    foreach ($rrdRows as $rrd) {
        ksort($rrd);
        $normalizedRrds[] = $rrd;
    }
    ksort($customValues);

    return DataTemplateEdit::revision([
        'template' => $templateRow,
        'data' => $dataRow,
        'rrds' => $normalizedRrds,
        'custom' => $customValues,
        'instances' => $instanceCount,
    ]);
}

/**
 * @param list<int> $ids
 * @return array<int, array{row: array<string, string>, usage: int}>
 */
function dataTemplateWorkerSelectionRows(PDO $db, array $ids, bool $lock): array
{
    $in = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $db->prepare('SELECT ' . implode(', ', DataTemplateSelection::REVISION_COLUMNS) . " FROM data_template WHERE id IN ($in) ORDER BY id" . ($lock ? ' FOR UPDATE' : ''));
    $stmt->execute($ids);
    $rows = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $tid = (int) $row['id'];
        $rows[$tid] = [
            'row' => array_map('strval', $row),
            'usage' => dataTemplateWorkerInstanceCount($db, $tid, $lock) + dataTemplateWorkerGraphReferenceCount($db, $tid, $lock),
        ];
    }

    return $rows;
}

$status = 'failed';
$result = [];
$command = [];
$db = null;

try {
    $command = \Kadupul\LegacyWorker\read_json_command(STDIN, 65536, 8, InvalidArgumentException::class, 'Invalid command.');
    $singleActions = ['find', 'save', 'rrd_add', 'rrd_remove'];
    $bulkActions = ['select', 'delete', 'duplicate', 'change_profile'];
    if (!is_array($command) || array_diff(array_keys($command), ['actor', 'action', 'id', 'nonce', 'payload']) !== []
        || !is_int($command['actor'] ?? null) || $command['actor'] < 1
        || !is_int($command['id'] ?? null) || $command['id'] < 0 || $command['id'] > DataTemplateSelection::ID_MAX
        || !is_string($command['nonce'] ?? null) || preg_match('/\A[a-f0-9]{32}\z/', $command['nonce']) !== 1
        || !in_array($command['action'] ?? null, [...$singleActions, ...$bulkActions], true)
        || !is_array($command['payload'] ?? null)
        || ($command['id'] !== 0 && !in_array($command['action'], $singleActions, true))
        || ($command['id'] === 0 && in_array($command['action'], ['rrd_add', 'rrd_remove'], true))) {
        throw new InvalidArgumentException('Invalid command.');
    }

    $db = $database_sessions["$database_hostname:$database_port:$database_default"] ?? null;
    if (!$db instanceof PDO || (int) ($config['poller_id'] ?? 0) !== 1) {
        throw new RuntimeException('Primary database required.');
    }
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    if (!$db->beginTransaction()) {
        throw new RuntimeException('Transaction unavailable.');
    }
    dataInputWorkerAuthorize($db, $command['actor'], [8, 11]);
    $payload = $command['payload'];
    $id = $command['id'];
    $_SESSION = ['sess_user_id' => $command['actor'], 'sess_error_fields' => [], 'sess_field_values' => [], 'sess_messages' => []];

    if ($command['action'] === 'find') {
        $viewRrd = $payload['view_rrd'] ?? 0;
        if (!is_int($viewRrd) || $viewRrd < 0 || $viewRrd > DataTemplateEdit::ROW_ID_MAX) {
            throw new DataTemplateRejected('Invalid command.');
        }

        $row = $id === 0 ? null : dataTemplateWorkerRow($db, $id, false);
        if ($id > 0 && $row === null) {
            throw new DataTemplateNotFound('Data Template not found.');
        }
        $dataRow = $row === null ? [] : dataTemplateWorkerDataRow($db, $id, false);
        $rrdRows = $row === null ? [] : dataTemplateWorkerRrdRows($db, $id, false);
        $instances = $row === null ? 0 : dataTemplateWorkerInstanceCount($db, $id, false);
        $dataRowId = (int) ($dataRow['id'] ?? 0);
        $customValues = $row === null ? [] : dataTemplateWorkerCustomValues($db, $dataRowId, false);

        $selectedRrd = [];
        if ($rrdRows !== []) {
            if ($viewRrd === 0) {
                $selectedRrd = $rrdRows[0];
                $viewRrd = (int) $selectedRrd['id'];
            } else {
                foreach ($rrdRows as $candidate) {
                    if ((int) $candidate['id'] === $viewRrd) {
                        $selectedRrd = $candidate;
                        break;
                    }
                }
                if ($selectedRrd === []) {
                    throw new DataTemplateNotFound('Data Template item not found.');
                }
            }
        } elseif ($viewRrd > 0) {
            throw new DataTemplateNotFound('Data Template item not found.');
        }

        $pairMap = static function (PDOStatement $stmt, array $initial = []): array {
            $map = $initial;
            foreach ($stmt->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $v) {
                $map[(string) $k] = (string) $v;
            }

            return $map;
        };

        $dataInputs = $pairMap($db->query('SELECT id, name FROM data_input ORDER BY name, id'));
        $profiles = $pairMap($db->query('SELECT id, name FROM data_source_profiles ORDER BY name, id'));
        $sourceTypes = [];
        foreach ($data_source_types as $typeId => $label) {
            $sourceTypes[(string) $typeId] = (string) $label;
        }

        $dataInputId = (int) ($dataRow['data_input_id'] ?? (array_key_first($dataInputs) ?? 0));
        $isSnmpGet = false;
        $hasOutputFieldSelector = false;
        $dataInputName = '';
        $nonSystemInputId = 0;
        $outputFields = [];

        if ($dataInputId > 0) {
            $diStmt = $db->prepare('SELECT id, hash, name, type_id FROM data_input WHERE id = ?');
            $diStmt->execute([$dataInputId]);
            $diRow = $diStmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($diRow)) {
                $isSnmpGet = (string) ($diRow['hash'] ?? '') === DATA_TEMPLATE_SNMP_GET_HASH;
                $dataInputName = (string) ($diRow['name'] ?? '');
                $typeId = (int) ($diRow['type_id'] ?? 0);
                if (in_array($typeId, [1, 5], true)) {
                    $hasOutputFieldSelector = true;
                    $outStmt = $db->prepare("SELECT id, CONCAT(data_name, ' - ', name) AS label FROM data_input_fields WHERE data_input_id = ? AND input_output = 'out' AND update_rra = 'on' ORDER BY data_name, name, id");
                    $outStmt->execute([$dataInputId]);
                    $outputFields = $pairMap($outStmt);
                }
            }
            if ($row !== null) {
                $nonSys = get_nonsystem_data_input($dataInputId);
                $nonSystemInputId = is_numeric($nonSys) && (int) $nonSys > 0 ? (int) $nonSys : 0;
            }
        }
        if ($outputFields === []) {
            $outputFields = ['0' => __('None')];
        }

        $customFields = [];
        if ($row !== null && $dataInputId > 0) {
            $inStmt = $db->prepare("SELECT id, name, data_name, type_code, allow_nulls, regexp_match FROM data_input_fields WHERE data_input_id = ? AND input_output = 'in' ORDER BY name, id");
            $inStmt->execute([$dataInputId]);
            $immutableWhenInUse = ['index_type', 'index_value', 'output_type'];
            foreach ($inStmt->fetchAll(PDO::FETCH_ASSOC) as $field) {
                $fid = (int) $field['id'];
                $stored = $customValues[$fid] ?? null;
                $alwaysChecked = (bool) data_input_field_always_checked($fid);
                $isHostId = (string) ($field['type_code'] ?? '') === 'host_id';
                $secret = dataTemplateWorkerIsSecret($field);
                $dataName = (string) $field['data_name'];
                $disabled = $alwaysChecked || $isHostId || ($instances > 0 && in_array($dataName, $immutableWhenInUse, true));
                $override = $alwaysChecked ? true : ($isHostId ? false : (($stored['t_value'] ?? '') === 'on'));
                $storedVal = (string) ($stored['value'] ?? '');
                $derivedHint = !$override && (string) ($field['type_code'] ?? '') !== '' && preg_match('/^' . VALID_HOST_FIELDS . '$/i', (string) $field['type_code']) === 1;

                $customFields[] = [
                    'id' => $fid,
                    'data_name' => $dataName,
                    'name' => (string) $field['name'],
                    'help' => DataTemplateEdit::customFieldHelp($field, is_array($fields_host_edit ?? null) ? $fields_host_edit : []),
                    'secret' => $secret,
                    'has_stored_secret' => $secret && $storedVal !== '',
                    'disabled' => $disabled,
                    'override' => $override,
                    'value' => $secret ? '' : $storedVal,
                    'derived_hint' => $derivedHint,
                ];
            }
        }

        $warnings = [];
        if ($row !== null && $hasOutputFieldSelector) {
            $warnStmt = $db->prepare('SELECT dtr.data_source_name FROM data_template dt INNER JOIN data_template_data dtd ON dt.id = dtd.data_template_id AND dtd.local_data_id = 0 INNER JOIN data_input di ON dtd.data_input_id = di.id INNER JOIN data_template_rrd dtr ON dt.id = dtr.data_template_id AND dtr.local_data_id = 0 LEFT JOIN data_input_fields dif ON dtr.data_input_field_id = dif.id WHERE di.type_id IN (1, 5) AND dt.id = ? AND dif.id IS NULL ORDER BY dtr.data_source_name, dtr.id');
            $warnStmt->execute([$id]);
            foreach ($warnStmt->fetchAll(PDO::FETCH_COLUMN) as $missingDs) {
                $warnings[] = (string) $missingDs;
            }
        }

        $result = [
            'template' => $row === null ? null : ['id' => $id, 'name' => $row['name']],
            'data_template_data_id' => $dataRowId,
            'data_template_rrd_id' => (int) ($selectedRrd['id'] ?? 0),
            'view_rrd' => $viewRrd,
            'in_use' => $instances > 0,
            'data_sources' => $instances,
            'is_snmp_get' => $isSnmpGet,
            'nonsystem_data_input_id' => $nonSystemInputId,
            'data_input_name' => $dataInputName,
            'has_output_field_selector' => $hasOutputFieldSelector,
            'revision' => $row === null ? '' : dataTemplateWorkerRevision($row, $dataRow, $rrdRows, $customValues, $instances),
            'rrd_tabs' => array_map(static fn(array $r): array => ['id' => (int) $r['id'], 'name' => (string) ($r['data_source_name'] ?? '')], $rrdRows),
            'values' => [
                'data_input_id' => $dataInputId,
                't_name' => ($dataRow['t_name'] ?? '') === 'on',
                'name' => (string) ($dataRow['name'] ?? ''),
                't_active' => ($dataRow['t_active'] ?? '') === 'on',
                'active' => $row === null ? true : (($dataRow['active'] ?? '') === 'on'),
                't_data_source_profile_id' => ($dataRow['t_data_source_profile_id'] ?? '') === 'on',
                'data_source_profile_id' => (int) ($dataRow['data_source_profile_id'] ?? 0),
                't_rrd_maximum' => ($selectedRrd['t_rrd_maximum'] ?? '') === 'on',
                'rrd_maximum' => (string) ($selectedRrd['rrd_maximum'] ?? 'U'),
                't_rrd_minimum' => ($selectedRrd['t_rrd_minimum'] ?? '') === 'on',
                'rrd_minimum' => (string) ($selectedRrd['rrd_minimum'] ?? '0'),
                't_data_source_type_id' => ($selectedRrd['t_data_source_type_id'] ?? '') === 'on',
                'data_source_type_id' => (int) ($selectedRrd['data_source_type_id'] ?? 1),
                't_data_source_name' => ($selectedRrd['t_data_source_name'] ?? '') === 'on',
                'data_source_name' => (string) ($selectedRrd['data_source_name'] ?? 'ds'),
                't_data_input_field_id' => ($selectedRrd['t_data_input_field_id'] ?? '') === 'on',
                'data_input_field_id' => (int) ($selectedRrd['data_input_field_id'] ?? 0),
            ],
            'custom_fields' => $customFields,
            'choices' => [
                'data_inputs' => $dataInputs,
                'profiles' => $profiles,
                'source_types' => $sourceTypes,
                'output_fields' => $outputFields,
            ],
            'missing_output_warnings' => $warnings,
        ];
        $db->rollBack();
        $status = 'ok';
    } elseif ($command['action'] === 'save') {
        if (!is_array($payload['settings'] ?? null)) {
            throw new DataTemplateRejected('Invalid command.');
        }
        $edit = DataTemplateEdit::fromArray($payload['settings']);
        $previous = null;
        $dataRow = [];
        $rrdRows = [];
        $selectedRrd = [];
        $instances = 0;
        $customValues = [];

        if ($id > 0) {
            $previous = dataTemplateWorkerRow($db, $id, true);
            if ($previous === null) {
                throw new DataTemplateNotFound('Data Template not found.');
            }
            $dataRow = dataTemplateWorkerDataRow($db, $id, true);
            $rrdRows = dataTemplateWorkerRrdRows($db, $id, true);
            $instances = dataTemplateWorkerInstanceCount($db, $id, true);
            $customValues = dataTemplateWorkerCustomValues($db, (int) ($dataRow['id'] ?? 0), true);
            $revision = $payload['revision'] ?? null;
            if (!is_string($revision) || !hash_equals(dataTemplateWorkerRevision($previous, $dataRow, $rrdRows, $customValues, $instances), $revision)) {
                throw new DataTemplateConflict();
            }
            if ($edit->dataTemplateDataId !== (int) ($dataRow['id'] ?? 0)) {
                throw new DataTemplateRejected('Invalid command.', [], 'data_template_data_id');
            }
            if ($rrdRows !== []) {
                foreach ($rrdRows as $candidate) {
                    if ((int) $candidate['id'] === $edit->dataTemplateRrdId) {
                        $selectedRrd = $candidate;
                        break;
                    }
                }
                if ($selectedRrd === []) {
                    throw new DataTemplateRejected('Invalid command.', [], 'data_template_rrd_id');
                }
            } elseif ($edit->dataTemplateRrdId !== 0) {
                throw new DataTemplateRejected('Invalid command.', [], 'data_template_rrd_id');
            }
        } elseif ($edit->dataTemplateDataId !== 0 || $edit->dataTemplateRrdId !== 0) {
            throw new DataTemplateRejected('Invalid command.');
        }

        if ($instances > 0) {
            if ($edit->dataInputId !== (int) ($dataRow['data_input_id'] ?? 0)) {
                throw new DataTemplateRejected('Data Templates in use cannot change their Data Input Method.', [], 'data_input_id');
            }
            if ($edit->dataSourceName !== (string) ($selectedRrd['data_source_name'] ?? '')
                || $edit->tDataSourceName !== (($selectedRrd['t_data_source_name'] ?? '') === 'on')) {
                throw new DataTemplateRejected('Data Templates in use cannot change their internal Data Source Name.', [], 'data_source_name');
            }
            if ($edit->dataSourceTypeId !== (int) ($selectedRrd['data_source_type_id'] ?? 1)
                || $edit->tDataSourceTypeId !== (($selectedRrd['t_data_source_type_id'] ?? '') === 'on')) {
                throw new DataTemplateRejected('Data Templates in use cannot change their Data Source Type.', [], 'data_source_type_id');
            }
        }

        if (!isset($data_source_types[$edit->dataSourceTypeId])) {
            throw new DataTemplateRejected('Choose one of the offered values.', [], 'data_source_type_id');
        }
        $profStmt = $db->prepare('SELECT step, heartbeat FROM data_source_profiles WHERE id = ?');
        $profStmt->execute([$edit->dataSourceProfileId]);
        $profile = $profStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($profile) || !is_numeric($profile['step'] ?? null) || (int) $profile['step'] < 1 || !is_numeric($profile['heartbeat'] ?? null)) {
            throw new DataTemplateRejected('Choose one of the offered values.', [], 'data_source_profile_id');
        }
        $rrdStep = (int) $profile['step'];
        $rrdHeartbeat = (int) $profile['heartbeat'];

        $inputType = 0;
        if ($edit->dataInputId > 0) {
            $diStmt = $db->prepare('SELECT type_id FROM data_input WHERE id = ?');
            $diStmt->execute([$edit->dataInputId]);
            $fetchedType = $diStmt->fetchColumn();
            if ($fetchedType === false) {
                throw new DataTemplateRejected('Choose one of the offered values.', [], 'data_input_id');
            }
            $inputType = (int) $fetchedType;
        }
        $resolvedFieldId = 0;
        $resolvedTFieldId = false;
        if (in_array($inputType, [1, 5], true) && $edit->dataInputFieldId > 0) {
            $ofStmt = $db->prepare("SELECT id FROM data_input_fields WHERE id = ? AND data_input_id = ? AND input_output = 'out' AND update_rra = 'on'");
            $ofStmt->execute([$edit->dataInputFieldId, $edit->dataInputId]);
            if ($ofStmt->fetchColumn() === false) {
                throw new DataTemplateRejected('Choose one of the offered values.', [], 'data_input_field_id');
            }
            $resolvedFieldId = $edit->dataInputFieldId;
            $resolvedTFieldId = $edit->tDataInputFieldId;
        }

        // Check duplicate RRD data_source_name within the same template.
        if ($id > 0 && $edit->dataSourceName !== '') {
            foreach ($rrdRows as $otherRrd) {
                if ((int) $otherRrd['id'] !== $edit->dataTemplateRrdId
                    && strcasecmp((string) ($otherRrd['data_source_name'] ?? ''), $edit->dataSourceName) === 0) {
                    throw new DataTemplateRejected('Another Data Source Item in this template already uses that name.', [], 'data_source_name');
                }
            }
        }

        // Validate custom input fields for the selected data input method.
        $customToStore = [];
        if ($id > 0 && $edit->dataInputId > 0) {
            $inStmt = $db->prepare("SELECT id, name, data_name, type_code, allow_nulls, regexp_match FROM data_input_fields WHERE data_input_id = ? AND input_output = 'in' ORDER BY id");
            $inStmt->execute([$edit->dataInputId]);
            $immutableWhenInUse = ['index_type', 'index_value', 'output_type'];
            foreach ($inStmt->fetchAll(PDO::FETCH_ASSOC) as $field) {
                $fid = (int) $field['id'];
                $dataName = (string) $field['data_name'];
                $stored = $customValues[$fid] ?? ['t_value' => '', 'value' => ''];
                $alwaysChecked = (bool) data_input_field_always_checked($fid);
                $isHostId = (string) ($field['type_code'] ?? '') === 'host_id';
                $secret = dataTemplateWorkerIsSecret($field);

                if ($alwaysChecked) {
                    $customToStore[] = ['id' => $fid, 't_value' => 'on', 'value' => $stored['value']];
                    continue;
                }
                if ($isHostId || ($instances > 0 && in_array($dataName, $immutableWhenInUse, true))) {
                    $customToStore[] = ['id' => $fid, 't_value' => $isHostId ? '' : $stored['t_value'], 'value' => $stored['value']];
                    continue;
                }

                $posted = $edit->customData[$dataName] ?? null;
                $override = $posted !== null ? $posted['override'] : ($stored['t_value'] === 'on');
                if ($secret) {
                    if ($posted !== null && $posted['clear']) {
                        $val = '';
                    } elseif ($posted !== null && trim($posted['value']) !== '') {
                        $val = trim($posted['value']);
                    } else {
                        $val = $stored['value'];
                    }
                } else {
                    $val = $posted !== null ? trim($posted['value']) : $stored['value'];
                }

                if ((string) ($field['type_code'] ?? '') === '') {
                    $notRequired = $override || (string) ($field['allow_nulls'] ?? '') === 'on';
                    $_SESSION['sess_error_fields'] = [];
                    form_input_validate($val, 'custom_' . $dataName, (string) ($field['regexp_match'] ?? ''), $notRequired, 3);
                    if (is_error_message()) {
                        throw new DataTemplateRejected('Enter a valid value.', [], 'custom_' . $dataName);
                    }
                }

                $customToStore[] = ['id' => $fid, 't_value' => $override ? 'on' : '', 'value' => $val];
            }
        }

        $save1 = [
            'id' => $id,
            'hash' => get_hash_data_template($id),
            'name' => $edit->templateName,
        ];
        $savedTemplateId = (int) sql_save($save1, 'data_template');
        if ($savedTemplateId < 1 || ($id > 0 && $savedTemplateId !== $id)) {
            throw new RuntimeException('Data Template save was not confirmed.');
        }

        $save2 = [
            'id' => $edit->dataTemplateDataId,
            'local_data_template_data_id' => 0,
            'local_data_id' => 0,
            'data_template_id' => $savedTemplateId,
            'data_input_id' => $edit->dataInputId,
            't_name' => $edit->tName ? 'on' : '',
            'name' => $edit->name,
            't_active' => $edit->tActive ? 'on' : '',
            'active' => $edit->active ? 'on' : '',
            'rrd_step' => $rrdStep,
            't_data_source_profile_id' => $edit->tDataSourceProfileId ? 'on' : '',
            'data_source_profile_id' => $edit->dataSourceProfileId,
        ];
        $savedDataId = (int) sql_save($save2, 'data_template_data');
        if ($savedDataId < 1 || ($edit->dataTemplateDataId > 0 && $savedDataId !== $edit->dataTemplateDataId)) {
            throw new RuntimeException('Data Template data save was not confirmed.');
        }

        if ($edit->dataTemplateDataId > 0) {
            $updInput = $db->prepare('UPDATE data_template_data SET data_input_id = ? WHERE data_template_id = ?');
            $updInput->execute([$edit->dataInputId, $savedTemplateId]);
            $updHb = $db->prepare('UPDATE data_template_rrd SET rrd_heartbeat = ? WHERE data_template_id = ? AND local_data_id = 0');
            $updHb->execute([$rrdHeartbeat, $savedTemplateId]);
        }

        $save3 = [
            'id' => $edit->dataTemplateRrdId,
            'hash' => get_hash_data_template($edit->dataTemplateRrdId, 'data_template_item'),
            'local_data_template_rrd_id' => 0,
            'local_data_id' => 0,
            'data_template_id' => $savedTemplateId,
            't_rrd_maximum' => $edit->tRrdMaximum ? 'on' : '',
            'rrd_maximum' => $edit->rrdMaximum,
            't_rrd_minimum' => $edit->tRrdMinimum ? 'on' : '',
            'rrd_minimum' => $edit->rrdMinimum,
            'rrd_heartbeat' => $rrdHeartbeat,
            't_data_source_type_id' => $edit->tDataSourceTypeId ? 'on' : '',
            'data_source_type_id' => $edit->dataSourceTypeId,
            't_data_source_name' => $edit->tDataSourceName ? 'on' : '',
            'data_source_name' => $edit->dataSourceName,
            't_data_input_field_id' => $resolvedTFieldId ? 'on' : '',
            'data_input_field_id' => $resolvedFieldId,
        ];
        $savedRrdId = (int) sql_save($save3, 'data_template_rrd');
        if ($savedRrdId < 1 || ($edit->dataTemplateRrdId > 0 && $savedRrdId !== $edit->dataTemplateRrdId)) {
            throw new RuntimeException('Data Template RRD save was not confirmed.');
        }

        if ($id > 0) {
            push_out_data_source($savedDataId);
            push_out_data_source_item($savedRrdId);

            $delCustom = $db->prepare('DELETE FROM data_input_data WHERE data_template_data_id = ?');
            $delCustom->execute([$savedDataId]);
            if ($customToStore !== []) {
                $insCustom = $db->prepare('INSERT INTO data_input_data (data_input_field_id, data_template_data_id, t_value, value) VALUES (?, ?, ?, ?)');
                foreach ($customToStore as $entry) {
                    $insCustom->execute([$entry['id'], $savedDataId, $entry['t_value'], $entry['value']]);
                }
            }

            push_out_data_source_custom_data($savedTemplateId);

            $hostStmt = $db->prepare('SELECT DISTINCT host_id FROM data_local WHERE data_template_id = ? AND host_id > 0');
            $hostStmt->execute([$savedTemplateId]);
            foreach ($hostStmt->fetchAll(PDO::FETCH_COLUMN) as $hostId) {
                push_out_host((int) $hostId, 0, $savedTemplateId);
            }

            $delMap = $db->prepare('DELETE FROM poller_data_template_field_mappings WHERE data_template_id = ?');
            $delMap->execute([$savedTemplateId]);
            $repMap = $db->prepare('REPLACE INTO poller_data_template_field_mappings SELECT dtr.data_template_id, dif.data_name, GROUP_CONCAT(DISTINCT dtr.data_source_name ORDER BY dtr.data_source_name) AS data_source_names, NOW() AS last_updated FROM graph_templates_item AS gti INNER JOIN data_template_rrd AS dtr ON gti.task_item_id = dtr.id INNER JOIN data_input_fields AS dif ON dtr.data_input_field_id = dif.id WHERE dtr.local_data_id = 0 AND gti.local_graph_id = 0 AND dtr.data_template_id = ? GROUP BY dtr.data_template_id, dif.data_name');
            $repMap->execute([$savedTemplateId]);
        }

        $verifyRow = dataTemplateWorkerRow($db, $savedTemplateId, true);
        if ($verifyRow === null || $verifyRow['name'] !== $edit->templateName) {
            throw new RuntimeException('Save was not confirmed.');
        }

        $db->commit() || throw new RuntimeException('Commit was not confirmed.');
        $result = ['id' => $savedTemplateId, 'rrd_id' => $savedRrdId];
        $status = 'ok';
    } elseif ($command['action'] === 'rrd_add') {
        $revision = $payload['revision'] ?? null;
        if (!is_string($revision) || preg_match('/\A[a-f0-9]{64}\z/', $revision) !== 1) {
            throw new DataTemplateRejected('Invalid command.');
        }
        $row = dataTemplateWorkerRow($db, $id, true);
        if ($row === null) {
            throw new DataTemplateNotFound('Data Template not found.');
        }
        $dataRow = dataTemplateWorkerDataRow($db, $id, true);
        $rrdRows = dataTemplateWorkerRrdRows($db, $id, true);
        $instances = dataTemplateWorkerInstanceCount($db, $id, true);
        $customValues = dataTemplateWorkerCustomValues($db, (int) ($dataRow['id'] ?? 0), true);
        if (!hash_equals(dataTemplateWorkerRevision($row, $dataRow, $rrdRows, $customValues, $instances), $revision)) {
            throw new DataTemplateConflict();
        }
        if ($instances > 0) {
            throw new DataTemplateRejected('Data Templates in use cannot add Data Source Items.');
        }
        $diHashStmt = $db->prepare('SELECT i.hash FROM data_template_data d INNER JOIN data_input i ON i.id = d.data_input_id WHERE d.data_template_id = ? AND d.local_data_id = 0');
        $diHashStmt->execute([$id]);
        if ($diHashStmt->fetchColumn() === DATA_TEMPLATE_SNMP_GET_HASH) {
            throw new DataTemplateRejected('SNMP Get Data Templates support only one Data Source Item.');
        }
        $existingNames = array_map(static fn(array $r): string => strtolower((string) ($r['data_source_name'] ?? '')), $rrdRows);
        $newName = '';
        for ($n = 0; $n <= count($existingNames) + 1; $n++) {
            $candidate = $n === 0 ? 'ds' : 'ds_' . $n;
            if (!in_array($candidate, $existingNames, true)) {
                $newName = $candidate;
                break;
            }
        }
        if ($newName === '') {
            throw new DataTemplateRejected('Unable to allocate a new Data Source Item name.');
        }
        $profileHb = 600;
        if ((int) ($dataRow['data_source_profile_id'] ?? 0) > 0) {
            $hbStmt = $db->prepare('SELECT heartbeat FROM data_source_profiles WHERE id = ?');
            $hbStmt->execute([(int) $dataRow['data_source_profile_id']]);
            $fetchedHb = $hbStmt->fetchColumn();
            if ($fetchedHb !== false && is_numeric($fetchedHb)) {
                $profileHb = (int) $fetchedHb;
            }
        }
        $ins = $db->prepare('INSERT INTO data_template_rrd (hash, data_template_id, local_data_id, local_data_template_rrd_id, rrd_maximum, rrd_minimum, rrd_heartbeat, data_source_type_id, data_source_name) VALUES (?, ?, 0, 0, ?, ?, ?, 1, ?)');
        $ins->execute([get_hash_data_template(0, 'data_template_item'), $id, 'U', '0', $profileHb, $newName]);
        $newRrdId = (int) $db->lastInsertId();
        if ($newRrdId < 1) {
            throw new RuntimeException('Data Source Item creation was not confirmed.');
        }
        $db->commit() || throw new RuntimeException('Commit was not confirmed.');
        $result = ['rrd_id' => $newRrdId];
        $status = 'ok';
    } elseif ($command['action'] === 'rrd_remove') {
        $item = $payload['item'] ?? null;
        $revision = $payload['revision'] ?? null;
        if (!is_int($item) || $item < 1 || $item > DataTemplateEdit::ROW_ID_MAX
            || !is_string($revision) || preg_match('/\A[a-f0-9]{64}\z/', $revision) !== 1) {
            throw new DataTemplateRejected('Invalid command.');
        }
        $row = dataTemplateWorkerRow($db, $id, true);
        if ($row === null) {
            throw new DataTemplateNotFound('Data Template not found.');
        }
        $dataRow = dataTemplateWorkerDataRow($db, $id, true);
        $rrdRows = dataTemplateWorkerRrdRows($db, $id, true);
        $instances = dataTemplateWorkerInstanceCount($db, $id, true);
        $customValues = dataTemplateWorkerCustomValues($db, (int) ($dataRow['id'] ?? 0), true);
        if (!hash_equals(dataTemplateWorkerRevision($row, $dataRow, $rrdRows, $customValues, $instances), $revision)) {
            throw new DataTemplateConflict();
        }
        $rrdIds = array_map(static fn(array $r): int => (int) $r['id'], $rrdRows);
        if (!in_array($item, $rrdIds, true)) {
            throw new DataTemplateNotFound('Data Template item not found.');
        }
        if ($instances > 0) {
            throw new DataTemplateRejected('Data Templates in use cannot remove Data Source Items.');
        }
        if (count($rrdIds) < 2) {
            throw new DataTemplateRejected('A Data Template must retain at least one Data Source Item.');
        }
        $childStmt = $db->prepare('SELECT id FROM data_template_rrd WHERE local_data_template_rrd_id = ? LIMIT 1 FOR UPDATE');
        $childStmt->execute([$item]);
        if ($childStmt->fetchColumn() !== false) {
            throw new DataTemplateRejected('Data Templates in use cannot remove Data Source Items.');
        }
        $del = $db->prepare('DELETE FROM data_template_rrd WHERE id = ? AND data_template_id = ? AND local_data_id = 0');
        $del->execute([$item, $id]);
        if ($del->rowCount() !== 1) {
            throw new RuntimeException('Data Source Item removal was not confirmed.');
        }
        $delQuery = $db->prepare('DELETE FROM snmp_query_graph_rrd WHERE data_template_rrd_id = ?');
        $delQuery->execute([$item]);
        $updGraph = $db->prepare('UPDATE graph_templates_item SET task_item_id = 0 WHERE task_item_id = ?');
        $updGraph->execute([$item]);

        $db->commit() || throw new RuntimeException('Commit was not confirmed.');
        $result = ['item' => $item];
        $status = 'ok';
    } elseif ($command['action'] === 'select') {
        $ids = DataTemplateSelection::validateIds(is_array($payload['ids'] ?? null) ? $payload['ids'] : []);
        $rows = dataTemplateWorkerSelectionRows($db, $ids, false);
        if (count($rows) !== count($ids)) {
            throw new DataTemplateNotFound('One or more selected Data Templates no longer exist.');
        }
        $profiles = [];
        foreach ($db->query('SELECT id, name FROM data_source_profiles ORDER BY name, id')->fetchAll(PDO::FETCH_KEY_PAIR) as $pid => $pname) {
            $profiles[(string) $pid] = (string) $pname;
        }
        $result = [
            'templates' => array_map(static fn(array $found): array => [
                'id' => (int) $found['row']['id'],
                'name' => $found['row']['name'],
                'usage' => $found['usage'],
                'revision' => DataTemplateSelection::revision($found['row'], $found['usage']),
            ], array_values($rows)),
            'profiles' => $profiles,
        ];
        $db->rollBack();
        $status = 'ok';
    } else {
        $selection = new DataTemplateSelection(is_array($payload['revisions'] ?? null) ? $payload['revisions'] : []);
        $ids = $selection->ids();
        $format = '';
        if ($command['action'] === 'duplicate') {
            if (!is_string($payload['title_format'] ?? null)) {
                throw new DataTemplateRejected('Enter single-line text.', [], 'title_format');
            }
            $format = DataTemplateSelection::titleFormat($payload['title_format']);
        }
        $profileRow = null;
        $profileId = 0;
        if ($command['action'] === 'change_profile') {
            $rawPid = $payload['profile_id'] ?? null;
            if (!is_int($rawPid) || $rawPid < 1 || $rawPid > DataTemplateSelection::ID_MAX) {
                throw new DataTemplateRejected('Choose one of the offered values.', [], 'data_source_profile_id');
            }
            $profileId = $rawPid;
            $pStmt = $db->prepare('SELECT step, heartbeat FROM data_source_profiles WHERE id = ?');
            $pStmt->execute([$profileId]);
            $fetchedProf = $pStmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($fetchedProf) || !is_numeric($fetchedProf['step'] ?? null) || (int) $fetchedProf['step'] < 1 || !is_numeric($fetchedProf['heartbeat'] ?? null)) {
                throw new DataTemplateRejected('Choose one of the offered values.', [], 'data_source_profile_id');
            }
            $profileRow = $fetchedProf;
        }

        $rows = dataTemplateWorkerSelectionRows($db, $ids, true);
        if (count($rows) !== count($ids)) {
            throw new DataTemplateNotFound('One or more selected Data Templates no longer exist.');
        }
        foreach ($rows as $found) {
            $tid = (int) $found['row']['id'];
            if (!hash_equals(DataTemplateSelection::revision($found['row'], $found['usage']), $selection->revisions[$tid])) {
                throw new DataTemplateConflict();
            }
        }

        $in = implode(',', array_fill(0, count($ids), '?'));
        if ($command['action'] === 'delete') {
            foreach ($rows as $found) {
                if ($found['usage'] > 0) {
                    throw new DataTemplateRejected('Data Templates that are in use by Data Sources or Graph Items cannot be deleted.');
                }
            }
            $db->prepare("DELETE FROM data_input_data WHERE data_template_data_id IN (SELECT id FROM data_template_data WHERE data_template_id IN ($in) AND local_data_id = 0)")->execute($ids);
            foreach (['data_template_data', 'data_template_rrd'] as $table) {
                $db->prepare("DELETE FROM $table WHERE data_template_id IN ($in) AND local_data_id = 0")->execute($ids);
            }
            foreach (['snmp_query_graph_rrd', 'snmp_query_graph_rrd_sv', 'poller_data_template_field_mappings'] as $table) {
                $db->prepare("DELETE FROM $table WHERE data_template_id IN ($in)")->execute($ids);
            }
            $delStmt = $db->prepare("DELETE FROM data_template WHERE id IN ($in)");
            $delStmt->execute($ids);
            if ($delStmt->rowCount() !== count($ids)) {
                throw new DataTemplateConflict();
            }
        } elseif ($command['action'] === 'duplicate') {
            $titles = [];
            foreach ($rows as $source => $found) {
                $titles[$source] = DataTemplateSelection::duplicateName($format, $found['row']['name']);
            }
            $created = [];
            foreach ($ids as $source) {
                $copy = api_duplicate_data_source(0, $source, $format);
                $copyId = is_int($copy) || (is_string($copy) && ctype_digit($copy)) ? (int) $copy : 0;
                $copiedRow = $copyId > 0 ? dataTemplateWorkerRow($db, $copyId, true) : null;
                if ($copiedRow === null || $copiedRow['name'] !== $titles[$source]) {
                    throw new RuntimeException('Duplicate was not confirmed.');
                }
                $created[] = $copyId;
            }
            $result = ['ids' => $created];
        } else {
            $updData = $db->prepare("UPDATE data_template_data SET data_source_profile_id = ?, rrd_step = ? WHERE data_template_id IN ($in) AND local_data_id = 0");
            $updData->execute([$profileId, (int) $profileRow['step'], ...$ids]);
            $updRrd = $db->prepare("UPDATE data_template_rrd SET rrd_heartbeat = ? WHERE data_template_id IN ($in) AND local_data_id = 0");
            $updRrd->execute([(int) $profileRow['heartbeat'], ...$ids]);
        }

        $db->commit() || throw new RuntimeException('Commit was not confirmed.');
        $status = 'ok';
    }
} catch (DataInputWorkerDenied) {
    $status = 'denied';
} catch (DataTemplateConflict) {
    $status = 'conflict';
} catch (DataTemplateNotFound $error) {
    $status = 'not_found';
    $result = ['message' => $error->getMessage()];
} catch (DataTemplateRejected $error) {
    $status = 'invalid';
    $result = ['message' => $error->getMessage(), 'parameters' => $error->parameters, 'field' => $error->field];
} catch (InvalidArgumentException|JsonException) {
    $status = 'invalid';
    $result = ['message' => 'Invalid command.', 'parameters' => [], 'field' => null];
} catch (Throwable $error) {
    $status = 'failed';
    cacti_log('Data template operation failed (' . get_class($error) . ' at ' . basename($error->getFile()) . ':' . $error->getLine() . ').', false, 'DATATEMPLATE');
} finally {
    if ($db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
}

if (!\Kadupul\LegacyWorker\end_output_buffers(ob_end_clean(...))) {
    $status = 'failed';
    $result = [];
}
$envelope = is_array($command) ? $command : [];
echo DATA_TEMPLATE_MARKER . '=' . json_encode([
    'actor' => $envelope['actor'] ?? 0,
    'action' => $envelope['action'] ?? '',
    'request_id' => $envelope['id'] ?? 0,
    'nonce' => $envelope['nonce'] ?? '',
    'status' => $status,
    'result' => $result,
], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
exit($status === 'ok' ? 0 : 1);
