<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../Helpers/PestCodeCoverageCompatibility.php';

abstract class AuthPolicyNativeCoverageFixture extends TestCase
{
    use \PestCodeCoverageCompatibility;

    public static function graphItemChoiceCases(): iterable
    {
        yield 'Any includes disabled, unattached and non-device sources' => [[], [20,22,23], 200];
        yield 'zero filter preserves Any' => [['choices_request' => ['host_id' => 0]], [20,22,23], 200];
        yield 'allowed host filter' => [['choices_request' => ['host_id' => 100]], [20], 200];
        yield 'denied host' => [['choices_request' => ['host_id' => 101]], [], 403];
        yield 'denied pinned source' => [['choices_request' => ['host_id' => 100, 'rrd_id' => 21]], [20], 200];
        yield 'allowed pinned cross-host bypasses search' => [['choices_request' => ['host_id' => 102, 'rrd_id' => 20, 'term' => 'absent']], [20], 200];
        yield 'unattached source search' => [['choices_request' => ['term' => 'Unattached']], [23], 200];
        yield 'device-less pinned bypasses host filter' => [['choices_request' => ['host_id' => 100, 'rrd_id' => 22]], [20,22], 200];
        yield 'missing pinned source' => [['choices_request' => ['rrd_id' => 999]], [20,22,23], 200];
        yield 'no management realm' => [['no_realm' => true], [], 403];
        foreach (['host_id', 'rrd_id', 'term'] as $field) {
            yield 'array ' . $field => [['choices_request' => [$field => []]], [], 400];
        }
        foreach (['host_id', 'rrd_id'] as $field) {
            foreach ([-1, '1e2', '1.5', '100x'] as $invalid) {
                yield $field . ' malformed ' . $invalid => [['choices_request' => [$field => $invalid]], [], 400];
            }
        }
        for ($method = 1; $method <= 4; $method++) {
            foreach ([false,true] as $group) {
                yield 'actual method ' . $method . ' group ' . (int) $group => [['group_grant' => $group,
                    'config' => ['graph_auth_method' => $method, 'autocomplete_rows' => 30]], in_array($method, [2,4], true) ? [20,22] : [20,22,23], 200];
            }
        }
    }

    public static function graphCacheActors(): iterable
    {
        foreach (['session', 'guest', 'report'] as $actor) {
            yield $actor . ' revoked' => [$actor, false];
            yield $actor . ' retains explicit grant' => [$actor, true];
        }
    }

    public static function graphImageCacheActors(): iterable
    {
        foreach (self::graphCacheActors() as $name => $case) {
            if ($case[0] !== 'report') yield $name => $case;
        }
    }

    public static function graphCacheFailures(): iterable
    {
        foreach (['session', 'guest', 'report'] as $actor) {
            foreach (['missing', 'backend'] as $failure) {
                yield $actor . ' ' . $failure => [$actor, $failure, false];
                if ($actor !== 'report') yield $actor . ' image ' . $failure => [$actor, $failure, true];
            }
        }
    }

    protected static array $coverageEvidenceChecked = [];

    public static function realmCases(): array
    {
        return [
            'direct current grant' => [['realms' => [42]], true, true],
            'foreign direct realm ignored' => [['realms' => [43]], false, false],
            'enabled group grant' => [['groups' => [[]]], true, true],
            'disabled group ignored' => [['groups' => [['enabled' => '']]], false, false],
            'foreign membership ignored' => [['groups' => [['user' => 43]]], false, false],
            'explicit user bypasses current cache' => [['realms' => [43], 'check_user' => 43], true, false],
            'anonymous denied' => [['anonymous' => true], false, false],
            'authentication disabled' => [['auth_method' => 0], true, true],
        ];
    }

    public static function viewCases(): array
    {
        return [
            'user fallback grant' => [['view_default' => 'on'], true],
            'user fallback deny' => [[], false],
            'enabled group textual grant' => [['groups' => [['view' => 'on']]], true],
            'enabled group numeric grant' => [['groups' => [['view' => '2']]], true],
            'veto beats user and other group grant' => [['view_default' => 'on', 'groups' => [['view' => '2'], ['view' => '3']]], false],
            'disabled group grant ignored' => [['groups' => [['view' => 'on', 'enabled' => '']]], false],
            'foreign group veto ignored' => [['view_default' => 'on', 'groups' => [['view' => '3', 'user' => 43]]], true],
            'anonymous denied' => [['anonymous' => true], false],
            'invalid view fails closed' => [['view' => 'invalid', 'auth_method' => 0], false],
            'authentication disabled' => [['auth_method' => 0], true],
        ];
    }

    public static function simpleCases(): array
    {
        return [
            'default allow without exceptions' => [[], true],
            'default deny without memberships' => [['policy' => 2], false],
            'typed direct exceptions' => [['exceptions' => [1, 3, 4]], false],
            'typed group exceptions do not simplify deny policy' => [['policy' => 2, 'groups' => [['exceptions' => [1, 3, 4]]]], false],
            'foreign group exceptions ignored with direct default' => [['groups' => [['user' => 43, 'exceptions' => [1, 3, 4]]]], true],
        ];
    }

    public static function graphMatrix(): iterable
    {
        // Expected decisions are the documented truth table, exercised through
        // persisted permission exceptions and all three production entry points.
        $grants = [
            'none' => [[], [false, false, false, false]],
            'graph only' => [[1], [true, true, true, true]],
            'device only' => [[3], [true, false, true, false]],
            'template only' => [[4], [true, false, false, true]],
            'device and template' => [[3, 4], [true, true, true, true]],
            'graph and device' => [[1, 3], [true, true, true, true]],
            'graph and template' => [[1, 4], [true, true, true, true]],
            'all' => [[1, 3, 4], [true, true, true, true]],
        ];
        foreach ([1, 2] as $policy) {
            foreach ($grants as $name => [$types, $decisions]) {
                $exceptions = $policy === 2 ? $types : array_values(array_diff([1, 3, 4], $types));
                foreach ([1, 2, 3, 4] as $mode) {
                    foreach (['user', 'group'] as $source) {
                        $scenario = ['config' => ['graph_auth_method' => $mode], 'policy' => $source === 'user' ? $policy : 2];
                        if ($source === 'user') {
                            $scenario['graph_exceptions'] = $exceptions;
                        } else {
                            $scenario['groups'] = [['graph_policy' => $policy, 'graph_exceptions' => $exceptions]];
                        }
                        yield "$source policy $policy mode $mode $name" => [$scenario, $decisions[$mode - 1]];
                    }
                }
            }
        }
        yield 'restrictive does not combine grants from two groups' => [
            ['policy' => 2, 'config' => ['graph_auth_method' => 2], 'groups' => [
                ['graph_exceptions' => [3]], ['graph_exceptions' => [4]],
            ]], false,
        ];
        yield 'restrictive does not combine user and group grants' => [
            ['policy' => 2, 'config' => ['graph_auth_method' => 2], 'graph_exceptions' => [3], 'groups' => [
                ['graph_exceptions' => [4]],
            ]], false,
        ];
        yield 'disabled group cannot grant restrictive access' => [
            ['policy' => 2, 'config' => ['graph_auth_method' => 2], 'groups' => [
                ['enabled' => '', 'graph_exceptions' => [1, 3, 4]],
            ]], false,
        ];
        yield 'foreign membership cannot grant restrictive access' => [
            ['policy' => 2, 'config' => ['graph_auth_method' => 2], 'groups' => [
                ['user' => 43, 'graph_exceptions' => [1, 3, 4]],
            ]], false,
        ];
    }

    public static function treeCases(): array
    {
        return [
            'default allow' => [[], true],
            'default deny' => [['tree_policy' => 2], false],
            'direct allow exception' => [['tree_policy' => 2, 'exceptions' => [2]], true],
            'direct deny exception' => [['exceptions' => [2]], false],
            'group default grant' => [['tree_policy' => 2, 'groups' => [[]]], true],
            'group exception grant' => [['tree_policy' => 2, 'groups' => [['tree_policy' => 2, 'exceptions' => [2]]]], true],
            'disabled group ignored' => [['tree_policy' => 2, 'groups' => [['enabled' => '']]], false],
            'foreign membership ignored' => [['tree_policy' => 2, 'groups' => [['user' => 43]]], false],
            'anonymous denied' => [['anonymous' => true], false],
            'authentication disabled' => [['auth_method' => 0], true],
        ];
    }

    public static function branchCases(): array
    {
        return ['empty nested branches' => [[], [true,true,true]], 'nested visible graph' => [['graph' => true], [false,false,true]], 'orphan site has no permitted device' => [['site' => true], [true,true,true]]];
    }

    public static function contentCases(): array
    {
        return [[[],[]], [['graph' => true],[11]], [['site' => true],[11]]];
    }

    public static function levelCases(): array
    {
        return [[0,false,[11]], [11,false,[12]], [99,false,[]], [0,true,[11]]];
    }

    public static function ownershipCases(): array
    {
        return [ [['type' => 'reports','resource' => 1],true], [['type' => 'reports','resource' => 2],false], [['type' => 'reports','resource' => 999],false], [['type' => 'report_item','resource' => 10],true], [['type' => 'report_item','resource' => 20],false], [['type' => 'report_item','resource' => 30],false], [['type' => 'report_item','resource' => 999],false], [['type' => 'reports','resource' => 1,'user' => 0],false], [['type' => 'unknown','resource' => 1],false] ];
    }

    public static function revokedCases(): array
    {
        // The deleted account's session and row both hold the default epoch 0.
        return ['disabled' => ['disabled'],'epoch changed' => ['epoch'],'deleted' => ['deleted']];
    }

    public static function managementMaximumCases(): array
    {
        return [['graph', 'execute'], ['data', 'execute'], ['graph', 'confirmation'], ['data', 'confirmation']];
    }

    public static function managementAdmissionCases(): array
    {
        $cases = [];
        foreach (['graph', 'data'] as $resource) {
            foreach (['execute', 'confirmation'] as $phase) {
                $cases[$resource . ' oversized ' . $phase] = [$resource, ['size' => 10001, 'phase' => $phase], 'denied', null];
            }
            foreach (['actor_disabled', 'actor_locked', 'read_failure'] as $failure) {
                $cases[$resource . ' ' . $failure] = [$resource, [$failure => true], 'denied', null];
            }
            $cases[$resource . ' generation once'] = [$resource, ['generation_change' => 'once'], 'policy', []];
            $cases[$resource . ' generation repeat'] = [$resource, ['generation_change' => 'repeat'], 'denied', null];
            $cases[$resource . ' late chunk failure'] = [$resource, ['size' => 1001, 'read_failure' => 2], 'denied', null];
            $cases[$resource . ' duplicate representation'] = [$resource, ['selection' => ['01001', 1002, '1001 ', 1001]], 'policy', ['01001', 1002, '1001 ', 1001]];
            $cases[$resource . ' unassigned'] = [$resource, ['owners' => [1001 => 0]], 'policy', [1001, 1002, 1003, 1004]];
            $cases[$resource . ' disabled presentation host'] = [$resource, ['hide_disabled' => 'on'], 'policy', [1001, 1002, 1003, 1004]];
            $cases[$resource . ' no authentication'] = [$resource, ['auth_method' => 0, 'anonymous' => true], 'policy', [1001, 1002, 1003, 1004]];
        }
        foreach ([['owners' => [1001 => 999]], ['owners' => [1001 => -1]], ['selection' => [1001, 9999]], ['selection' => [1001, -1, 0]]] as $index => $scenario) {
            $expected = $index < 2 ? [1002, 1003, 1004] : [1001];
            $cases['graph invalid ' . $index] = ['graph', $scenario, 'policy', $expected];
            $cases['data invalid partial ' . $index] = ['data', $scenario, 'policy', $expected];
        }
        foreach (['decimal text' => '1001.0', 'exponent text' => '1.001e3', 'fractional float' => 1001.5] as $name => $value) {
            $cases['graph malformed numeric ' . $name] = ['graph', ['selection' => [$value, 1002]], 'policy', [1002]];
            $cases['data malformed numeric ' . $name] = ['data', ['selection' => [$value, 1002]], 'policy', [1002]];
        }
        $cases['graph integral float'] = ['graph', ['integral_float' => true], 'policy', [1002, 1003, 1004]];
        $cases['data integral float'] = ['data', ['integral_float' => true], 'policy', [1002, 1003, 1004]];
        $cases['graph restricted mixed'] = ['graph', ['restricted' => true, 'owners' => [1001 => 201]], 'policy', [1002, 1003, 1004]];
        $cases['data restricted mixed'] = ['data', ['restricted' => true, 'owners' => [1001 => 201]], 'policy', [1002, 1003, 1004]];
        $cases['data restricted confirmation'] = ['data', ['restricted' => true, 'owners' => [1001 => 201], 'phase' => 'confirmation'], 'policy', [1002, 1003, 1004]];
        return $cases;
    }

    public static function managementDeviceCases(): array
    {
        return [
            'five thousand direct selection' => [['size' => 5000], 'policy', range(1001, 6000)],
            'maximum ten thousand direct selection' => [['size' => 10000], 'policy', range(1001, 11000)],
            'oversized execution' => [['size' => 10001], 'denied', null],
            'oversized confirmation' => [['size' => 10001, 'phase' => 'confirmation'], 'denied', null],
            'disabled actor' => [['actor_disabled' => true], 'denied', null],
            'locked actor' => [['actor_locked' => true], 'denied', null],
            'read failure' => [['read_failure' => true], 'denied', null],
            'late chunk failure' => [['size' => 1001, 'read_failure' => 2], 'denied', null],
            'generation once' => [['generation_change' => 'once'], 'policy', []],
            'generation repeat' => [['generation_change' => 'repeat'], 'denied', null],
            'zero identifier' => [['selection' => [0, 1001]], 'policy', [1001]],
            'decimal identifier' => [['selection' => ['1001.0', 1002]], 'policy', [1002]],
            'exponent identifier' => [['selection' => ['1.001e3', 1002]], 'policy', [1002]],
            'fractional float identifier' => [['selection' => [1001.5, 1002]], 'policy', [1002]],
            'integral float identifier' => [['integral_float' => true], 'policy', [1002, 1003, 1004]],
            'negative identifier' => [['selection' => [-1, 1001]], 'policy', [1001]],
            'missing device' => [['selection' => [9999, 1001]], 'policy', [1001]],
            'restricted device' => [['restricted' => true], 'policy', []],
            'duplicate representation' => [['selection' => ['01001', 1002, '1001 ', 1001]], 'policy', ['01001', 1002, '1001 ', 1001]],
            'no authentication' => [['auth_method' => 0, 'anonymous' => true], 'policy', [1001, 1002, 1003, 1004]],
            'hidden disabled devices remain manageable' => [['hide_disabled' => 'on'], 'policy', [1001, 1002, 1003, 1004]],
        ];
    }

    public static function graphDeviceChildCases(): array
    {
        return [
            'persisted graph policy refused' => [['deny_graph' => true, 'config' => ['graph_auth_method' => 2]], false],
            'foreign child' => [['children' => [[5001,201,201]]],false],
            'foreign source without poller' => [['children' => [[5001,201,null]]],false],
            'later foreign child' => [['children' => [[5001,101,101],[5002,201,201]]],false],
            'foreign poller child' => [['children' => [[5001,101,201]]],false],
            'missing child' => [['missing' => true],false],
            'negative child owner' => [['children' => [[5001,-1,null]]],false],
            'malformed adapter child owner' => [['children' => [[5001,'invalid',null]]],false],
            'data read failure' => [['read_failure' => 'data'],false],
            'poller read failure' => [['read_failure' => 'poller'],false],
            'snmp remains refused' => [['snmp' => 1],false],
            'allowed child' => [[],true],
            'allowed destination' => [['destination' => 12],true],
            'nondevice source' => [['source' => 0],true],
            'nondevice child' => [['children' => [[5001,0,0]]],true],
            'duplicate child' => [['children' => [[5001,101,101],[5001,101,101]]],true],
            'template reference' => [['children' => [[0,null,201]]],true],
            'maximum linked sources' => [['size' => 5000],true],
            'oversized linked sources' => [['size' => 10001],false],
            'no children' => [['children' => []],true],
        ];
    }

    protected function runPolicy(array $scenario): array
    {
        $root = dirname(__DIR__, 4);
        $directory = sys_get_temp_dir() . '/auth-policy-' . bin2hex(random_bytes(8));
        mkdir($directory, 0700);
        $coverage = $this->getTestResultObject()->getCodeCoverage();
        $command = [PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'error_reporting=24575', '-d', 'pcov.directory=' . $root, '-d', 'pcov.exclude=~/(include/vendor|tests)/~', $root . '/tests/Fixtures/auth-policy-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), $directory];
        if ($coverage !== null) {
            $command[] = 'coverage';
        }
        try {
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $stderr . $stdout);
            self::assertSame('', $stderr);
            if ($coverage !== null) {
                $reports = glob($directory . '/*.coverage');
                self::assertCount(1, $reports);
                require_once $root . '/tests/Helpers/NativeChildCoverageEvidence.php';
                if ($scenario['operation'] === 'graph-device-change') {
                    require_once $root . '/tests/Helpers/GraphDeviceChangeCoverageRegistration.php';
                    $hits = ['lib/auth.php','lib/api_graph.php'];
                    $childCoverage = NativeChildCoverageEvidence::load($reports[0], $root, 'tests/Fixtures/auth-policy-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), GraphDeviceChangeCoverageRegistration::SOURCES, GraphDeviceChangeCoverageRegistration::MARKERS, $hits);
                    if (!isset(self::$coverageEvidenceChecked['graph-device-change'])) {
                        // Four identity fields, the producer, five report/hit
                        // controls, and every registered source and marker.
                        $expectedControls = 10 + count(GraphDeviceChangeCoverageRegistration::SOURCES) + count(GraphDeviceChangeCoverageRegistration::MARKERS);
                        self::assertSame($expectedControls, NativeChildCoverageEvidence::verifyRejections($reports[0], $root, 'tests/Fixtures/auth-policy-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), GraphDeviceChangeCoverageRegistration::SOURCES, GraphDeviceChangeCoverageRegistration::MARKERS, $hits, 'lib/rrd.php'));
                        self::$coverageEvidenceChecked['graph-device-change'] = true;
                    }
                    $coverage->merge($childCoverage);
                } elseif ($scenario['operation'] === 'management-bulk') {
                    require_once $root . '/tests/Helpers/ManagementBulkCoverageRegistration.php';
                    $childCoverage = NativeChildCoverageEvidence::load($reports[0], $root, 'tests/Fixtures/auth-policy-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), ManagementBulkCoverageRegistration::SOURCES, ManagementBulkCoverageRegistration::MARKERS, ['lib/auth.php']);
                    if (!isset(self::$coverageEvidenceChecked['management-bulk'])) {
                        self::assertSame(47, NativeChildCoverageEvidence::verifyRejections($reports[0], $root, 'tests/Fixtures/auth-policy-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), ManagementBulkCoverageRegistration::SOURCES, ManagementBulkCoverageRegistration::MARKERS, ['lib/auth.php'], 'lib/rrd.php'));
                        self::$coverageEvidenceChecked['management-bulk'] = true;
                    }
                    $coverage->merge($childCoverage);
                } elseif (in_array($scenario['operation'], ['graph-cache-revocation', 'graph-image-cache'], true)) {
                    require_once $root . '/tests/Helpers/GraphCacheCoverageRegistration.php';
                    $markers = ['native-policy-operation-returned', 'policy-session-observed', 'graph-cache-revocation-observed', 'graph-cache-query-budget-observed'];
                    if ($scenario['operation'] === 'graph-image-cache') $markers[] = 'graph-cache-image-dispatch-observed';
                    $hits = $scenario['operation'] === 'graph-image-cache' ? ['lib/auth.php', 'graph_image.php', 'lib/html_utility.php'] : ['lib/auth.php'];
                    $childCoverage = NativeChildCoverageEvidence::load($reports[0], $root, 'tests/Fixtures/auth-policy-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), GraphCacheCoverageRegistration::SOURCES, $markers, $hits);
                    $kind = $scenario['operation'];
                    if (!isset(self::$coverageEvidenceChecked[$kind])) {
                        self::assertSame($kind === 'graph-image-cache' ? 44 : 43, NativeChildCoverageEvidence::verifyRejections($reports[0], $root, 'tests/Fixtures/auth-policy-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), GraphCacheCoverageRegistration::SOURCES, $markers, $hits, 'lib/rrd.php'));
                        self::$coverageEvidenceChecked[$kind] = true;
                    }
                    $coverage->merge($childCoverage);
                } else {
                    $childCoverage = NativeChildCoverageEvidence::load($reports[0], $root, 'tests/Fixtures/auth-policy-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), array('lib/auth.php', 'lib/graph_item_choices.php', 'tests/Helpers/PhpSource.php', 'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php', 'lib/rrd.php', 'src/Graphing/Infrastructure/Rrd/ProxyCipher.php', 'lib/dsdebug.php', 'lib/rrd_maintenance.php', 'lib/poller.php', 'lib/boost.php', 'lib/api_data_source.php', 'lib/rrdcheck.php', 'lib/dsstats.php', 'src/IdentityAccess/Application/Command/ApplyLocalLoginPolicy.php', 'src/IdentityAccess/Infrastructure/Legacy/NativeLocalLoginPolicy.php', 'src/IdentityAccess/Domain/PasswordComplexity.php', 'src/IdentityAccess/Infrastructure/Legacy/NativePasswordComplexity.php', 'src/IdentityAccess/Application/Port/AccountLockoutStatus.php', 'src/IdentityAccess/Application/Query/IsAccountLocked.php', 'src/IdentityAccess/Infrastructure/Legacy/NativeAccountLockoutStatus.php', 'src/IdentityAccess/Infrastructure/Legacy/LegacyPasswordHasher.php'), $scenario['operation'] === 'revoked-account' ? array('permission-revocation-shutdown', 'credential-readback') : ($scenario['operation'] === 'graph-item-choices' ? array('native-policy-operation-returned', 'policy-session-observed', 'graph-choice-policy-returned', 'graph-choice-query-budget-observed') : array('native-policy-operation-returned', 'policy-session-observed')), $scenario['operation'] === 'graph-item-choices' ? array('lib/auth.php', 'lib/graph_item_choices.php') : array('lib/auth.php'));
                    $evidenceKind = $scenario['operation'] === 'revoked-account' ? 'shutdown' : ($scenario['operation'] === 'graph-item-choices' ? 'choices' : 'returned');
                    if (!isset(self::$coverageEvidenceChecked[$evidenceKind])) {
                        self::assertSame($scenario['operation'] === 'graph-item-choices' ? 36 : 34, NativeChildCoverageEvidence::verifyRejections($reports[0], $root, 'tests/Fixtures/auth-policy-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), array('lib/auth.php', 'lib/graph_item_choices.php', 'tests/Helpers/PhpSource.php', 'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php', 'lib/rrd.php', 'src/Graphing/Infrastructure/Rrd/ProxyCipher.php', 'lib/dsdebug.php', 'lib/rrd_maintenance.php', 'lib/poller.php', 'lib/boost.php', 'lib/api_data_source.php', 'lib/rrdcheck.php', 'lib/dsstats.php', 'src/IdentityAccess/Application/Command/ApplyLocalLoginPolicy.php', 'src/IdentityAccess/Infrastructure/Legacy/NativeLocalLoginPolicy.php', 'src/IdentityAccess/Domain/PasswordComplexity.php', 'src/IdentityAccess/Infrastructure/Legacy/NativePasswordComplexity.php', 'src/IdentityAccess/Application/Port/AccountLockoutStatus.php', 'src/IdentityAccess/Application/Query/IsAccountLocked.php', 'src/IdentityAccess/Infrastructure/Legacy/NativeAccountLockoutStatus.php', 'src/IdentityAccess/Infrastructure/Legacy/LegacyPasswordHasher.php'), $scenario['operation'] === 'revoked-account' ? array('permission-revocation-shutdown', 'credential-readback') : ($scenario['operation'] === 'graph-item-choices' ? array('native-policy-operation-returned', 'policy-session-observed', 'graph-choice-policy-returned', 'graph-choice-query-budget-observed') : array('native-policy-operation-returned', 'policy-session-observed')), $scenario['operation'] === 'graph-item-choices' ? array('lib/auth.php', 'lib/graph_item_choices.php') : array('lib/auth.php'), 'lib/rrd.php'));
                        self::$coverageEvidenceChecked[$evidenceKind] = true;
                    }
                    $coverage->merge($childCoverage);
                }
            }
            return json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        } finally {
            foreach (glob($directory . '/*.coverage') as $report) {
                if (is_file($report . '.json')) {
                    unlink($report . '.json');
                }
                unlink($report);
            }
            rmdir($directory);
        }
    }
}

pest()->extend(AuthPolicyNativeCoverageFixture::class);

dataset('graph item choice cases', AuthPolicyNativeCoverageFixture::graphItemChoiceCases(...));

dataset('graph cache actors', AuthPolicyNativeCoverageFixture::graphCacheActors(...));

dataset('graph image cache actors', AuthPolicyNativeCoverageFixture::graphImageCacheActors(...));

dataset('graph cache failures', AuthPolicyNativeCoverageFixture::graphCacheFailures(...));

dataset('realm cases', AuthPolicyNativeCoverageFixture::realmCases(...));

dataset('view cases', AuthPolicyNativeCoverageFixture::viewCases(...));

dataset('simple cases', AuthPolicyNativeCoverageFixture::simpleCases(...));

dataset('graph matrix', AuthPolicyNativeCoverageFixture::graphMatrix(...));

dataset('tree cases', AuthPolicyNativeCoverageFixture::treeCases(...));

dataset('branch cases', AuthPolicyNativeCoverageFixture::branchCases(...));

dataset('content cases', AuthPolicyNativeCoverageFixture::contentCases(...));

dataset('level cases', AuthPolicyNativeCoverageFixture::levelCases(...));

dataset('ownership cases', AuthPolicyNativeCoverageFixture::ownershipCases(...));

dataset('revoked cases', AuthPolicyNativeCoverageFixture::revokedCases(...));

dataset('management maximum cases', AuthPolicyNativeCoverageFixture::managementMaximumCases(...));

dataset('management admission cases', AuthPolicyNativeCoverageFixture::managementAdmissionCases(...));

dataset('management device cases', AuthPolicyNativeCoverageFixture::managementDeviceCases(...));

dataset('graph device child cases', AuthPolicyNativeCoverageFixture::graphDeviceChildCases(...));

test('graph input choices use actual actor and data source policies', function (array $scenario, array $ids, int $status): void {
    $state = $this->runPolicy(array_merge(['operation' => 'graph-item-choices', 'hide_disabled' => 'on',
        'config' => ['graph_auth_method' => 3, 'autocomplete_rows' => 30]], $scenario));
    expect($state['result']['status'])->toBe($status);
    $actual = array_column($state['result']['choices'], 'id');
    sort($actual);
    expect($actual)->toBe($ids);
    expect($state['result']['admitted'])->toBe([10 => true, 11 => false, 12 => true, 13 => !in_array($scenario['config']['graph_auth_method'] ?? 3, [2,4], true)]);
    foreach ($state['result']['choices'] as $choice) {
        expect($choice['label'])->toBe($choice['name']);
    }
    expect($state['result']['protected_reads'])->toBe($status === 200 ? 1 : 0);
    expect($state['result']['count_reads'])->toBe(0);
    expect($state['result']['device_inventory_reads'])->toBe(0);
    self::assertLessThanOrEqual(20, $state['result']['queries']);
})->with('graph item choice cases');

test('graph input choices have constant query budget at configured maximum', function (): void {
    $small = $this->runPolicy(['operation' => 'graph-item-choices', 'choice_count' => 1,
        'config' => ['graph_auth_method' => 3, 'autocomplete_rows' => 5000]]);
    $large = $this->runPolicy(['operation' => 'graph-item-choices', 'choice_count' => 6000, 'device_count' => 20000, 'allow_inventory' => true,
        'config' => ['graph_auth_method' => 3, 'autocomplete_rows' => 5000]]);
    expect($large['result']['choices'])->toHaveCount(5000);
    expect($large['result']['queries'])->toBe($small['result']['queries']);
    expect($large['result']['protected_reads'])->toBe(1);
    expect($large['result']['count_reads'])->toBe(0);
    expect($large['result']['device_inventory_reads'])->toBe(0);
    self::assertLessThanOrEqual(5, $large['result']['max_policy_rows']);
    self::assertNotContains(21, array_column($large['result']['choices'], 'id'));
});

test('graph input choices reject invalid configured limits before listing', function (): void {
    foreach ([0, -1, '1e3', '1.5', '5001', '5000 UNION SELECT 1', null, []] as $limit) {
        $state = $this->runPolicy(['operation' => 'graph-item-choices',
            'config' => ['graph_auth_method' => 3, 'autocomplete_rows' => $limit]]);
        expect($state['result']['status'])->toBe(500);
        expect($state['result']['choices'])->toBe([]);
        expect($state['result']['protected_reads'])->toBe(0);
        expect($state['result']['device_inventory_reads'])->toBe(0);
    }
});

test('real permission caches separate owners and recheck administrative resets', function (): void {
    $state = $this->runPolicy(array('operation' => 'cache-owner-isolation'));
    expect($state['result'])->toBe(array(array(true, true, true), array(false, false, false), array(true, true, true), array(true, true, true), array(true, true, true)));
    expect($state['session']['sess_tree_perms'])->toBe(array(42 => array(100 => true), 43 => array(100 => true)));
    expect($state['session']['sess_simple_perms'])->toBe(array(42 => true, 43 => true));
    expect($state['session']['sess_simple_template_perms'])->toBe(array(42 => true, 43 => true));
});

test('graph cache rechecks persisted revocation for every actor', function (string $actor, bool $keepAllowed): void {
    $state = $this->runPolicy(['operation' => 'graph-cache-revocation', 'actor' => $actor,
        'keep_allowed' => $keepAllowed, 'config' => ['graph_auth_method' => 1]]);
    expect($state['result']['initial'])->toBe([true, true, true]);
    expect($state['result']['repeated'])->toBe(array_fill(0, 4, true));
    expect($state['result']['after'])->toBe([$keepAllowed, $keepAllowed, false]);
    expect($state['result']['stored'])->toBe(['policy_graphs' => 2, 'reset_perms' => 1]);
    expect($state['result']['reset_queries'])->toBeGreaterThan(0);
})->with('graph cache actors');

test('graph cache repeated rendering has constant queries per graph', function (): void {
    $small = $this->runPolicy(['operation' => 'graph-cache-revocation', 'repeat' => 1,
        'config' => ['graph_auth_method' => 1]]);
    $large = $this->runPolicy(['operation' => 'graph-cache-revocation', 'repeat' => 100,
        'config' => ['graph_auth_method' => 1]]);
    expect($large['result']['repeated_queries'])->toBe($small['result']['repeated_queries'] * 100);
    self::assertLessThanOrEqual(6, $small['result']['repeated_queries']);
    expect($large['result']['repeated'])->toBe(array_fill(0, 100, true));
    expect($large['result']['after'])->toBe([false, false, false]);
});

test('graph image collector checks live stored policy before transport', function (string $actor, bool $keepAllowed): void {
    $state = $this->runPolicy(['operation' => 'graph-image-cache', 'actor' => $actor,
        'keep_allowed' => $keepAllowed, 'config' => ['graph_auth_method' => 1]]);
    expect($state['result']['image']['session_closed'])->toBeTrue();
    expect($state['result']['image']['output'])->toBe($keepAllowed ? 'REMOTE_IMAGE' : 'GRAPH ACCESS DENIED');
    expect($state['result']['image']['remote_calls'])->toHaveCount($keepAllowed ? 1 : 0);
    if ($keepAllowed) {
        expect($state['result']['image']['remote_calls'][0][0])->toBe(1);
        expect($state['result']['image']['remote_calls'][0][1])->toContain('effective_user=42');
    }
})->with('graph image cache actors');

test('graph cache refuses missing accounts and failed generation reads', function (string $actor, string $failure, bool $image): void {
    $state = $this->runPolicy(['operation' => $image ? 'graph-image-cache' : 'graph-cache-revocation',
        'actor' => $actor, 'failure' => $failure, 'config' => ['graph_auth_method' => 1]]);
    expect($state['result']['failed'])->toBeTrue();
    expect($state['result']['error'])->toBe('Permission generation could not be confirmed.');
    expect($state['result']['remote_calls'])->toBe([]);
    foreach ($state['result']['queries_after'] as $sql) {
        self::assertStringNotContainsString('FROM graph_templates_graph', $sql);
    }
})->with('graph cache failures');

test('graph cache retains trusted negative and auth disabled zero callers', function (): void {
    foreach ([-1, 0] as $user) {
        $state = $this->runPolicy(['operation' => 'graph-cache-revocation', 'compatibility' => $user,
            'anonymous' => true, 'auth_method' => $user === 0 ? 0 : 1,
            'config' => ['graph_auth_method' => 1]]);
        expect($state['result']['ids'])->toBe([100]);
        expect($state['result']['total'])->toBe(1);
        expect($state['result']['generation_queries'])->toBe($user === 0 ? 0 : 1);
    }
});

test('graph cache normalizes malformed legacy reset cache', function (): void {
    foreach ([true, false, 'legacy', 7] as $cache) {
        $state = $this->runPolicy(['operation' => 'graph-cache-revocation', 'actor' => 'report',
            'reset_cache' => $cache, 'config' => ['graph_auth_method' => 1]]);
        expect($state['result']['after'])->toBe([false, false, false]);
        expect($state['session']['sess_perms_reset_key'])->toBe([42 => 1]);
    }
});

test('device authorization does not inherit graph view visibility', function (): void {
    $state = $this->runPolicy(['operation' => 'device-filter-policy', 'hide_disabled' => 'on', 'policy' => 2, 'exceptions' => [3], 'config' => ['graph_auth_method' => 1]]);
    expect($state['result'])->toBe(['view' => [], 'graph_view' => [], 'management' => [100], 'target' => true, 'foreign' => false, 'deleted' => false, 'missing' => false, 'graphs' => [true, false, false, false]]);
    $state = $this->runPolicy(['operation' => 'device-filter-policy', 'hide_disabled' => 'on']);
    expect($state['result'])->toBe(['view' => [], 'graph_view' => [], 'management' => [100, 101, 102], 'target' => true, 'foreign' => true, 'deleted' => true, 'missing' => false, 'graphs' => [true, true, true, false]]);
});

test('malformed resource identifiers are denied before policy queries', function (): void {
    $state = $this->runPolicy(['operation' => 'resource-ids']);
    expect($state['result']['refused'])->toBe(array_fill(0, 10, [false, false]));
    expect($state['result']['invalid_lists'])->toBe(array_fill(0, 9, [[], 0, [], 0]));
    expect($state['result']['invalid_queries'])->toBe(0);
    expect($state['result']['admitted'])->toBe(array_fill(0, 4, [true, true]));
});

test('realm decisions use scoped realms and enabled membership then current user cache', function (array $scenario, bool $expected, bool $cached): void {
    $state = $this->runPolicy(array_merge(['operation' => 'realm'], $scenario));
    expect($state['result'])->toBe($expected);
    expect($state['cached'])->toBe($cached);
    if (!isset($scenario['check_user']) && !isset($scenario['anonymous'])) {
        expect($state['session']['sess_user_realms'][21])->toBe($expected);
        expect($state['extra_queries'])->toBe(0);
    } elseif (isset($scenario['check_user'])) {
        self::assertArrayNotHasKey('sess_user_realms', $state['session']);
        expect($state['extra_queries'])->toBeGreaterThan(0);
    }
})->with('realm cases');

test('view uses actual group join veto and user fallback', function (array $scenario, bool $expected): void {
    $state = $this->runPolicy(array_merge(['operation' => 'view'], $scenario));
    expect($state['result'])->toBe($expected);
    expect($state['logs'])->toHaveCount(isset($scenario['view']) && $scenario['view'] === 'invalid' ? 1 : 0);
})->with('view cases');

test('plugin roles resolve list and display names without duplicates and reuse lookup cache', function (): void {
    $state = $this->runPolicy(['operation' => 'roles']);
    expect($state['result'])->toBe(['extension' => [7, 105], 'new' => [105]]);
    expect($state['session']['sess_auth_names'])->toBe(['first.php' => 105, 'middle.php' => 105, 'last.php' => 105, 'Extension realm' => 105]);
    expect($state['extra_queries'])->toBe(0);
    self::assertArrayNotHasKey('missing', $state['result']);
});

test('simple permission helpers distinguish defaults and typed exceptions and cache graph results', function (array $scenario, bool $expected): void {
    $state = $this->runPolicy(array_merge(['operation' => 'simple'], $scenario));
    expect($state['result'])->toBe(array_fill(0, 3, $expected));
    expect($state['cached'])->toBe(array_fill(0, 2, $expected));
    expect($state['session']['sess_simple_perms'])->toBe(array(42 => $expected));
    expect($state['session']['sess_simple_template_perms'])->toBe(array(42 => $expected));
    expect($state['extra_queries'])->toBe(2);
})->with('simple cases');

test('graph permission descriptions match actual queries and single graph authorization', function (array $scenario, bool $allowed): void {
    $state = $this->runPolicy(array_merge(['operation' => 'graphs'], $scenario));
    expect($state['result'])->toBe([
        'policy_rows' => $allowed ? [100] : [],
        'allowed_rows' => $allowed ? [100] : [],
        'total' => $allowed ? 1 : 0,
        'allowed' => $allowed,
        'missing' => false,
    ]);
    expect($state['logs'])->toBe([]);
})->with('graph matrix');

test('trees respect direct policy and enabled membership and reuse current cache', function (array $scenario, bool $expected): void {
    $state = $this->runPolicy(array_merge(['operation' => 'tree'], $scenario));
    expect($state['result'])->toBe($expected);
    expect($state['cached'])->toBe($expected);
    expect($state['session']['sess_tree_perms'])->toBe(array(!empty($scenario['anonymous']) ? 0 : 42 => array(100 => $expected)));
    expect($state['extra_queries'])->toBe(!empty($scenario['anonymous']) ? 0 : 1);
})->with('tree cases');

test('policy rows keep only enabled groups of the requested principal', function (): void {
    $state = $this->runPolicy(['operation' => 'policies', 'tree_policy' => 2, 'groups' => [[], ['enabled' => ''], ['user' => 43]]]);
    expect($state['result'])->toHaveCount(2);
    expect(array_column($state['result'], 'id'))->toBe([1, 42]);
    expect(array_column($state['result'], 'type'))->toBe(['group', 'user']);
    expect(array_column($state['result'], 'policy_trees'))->toBe([1, 2]);
});

test('branch emptiness uses actual children graphs and orphan sites', function (array $scenario, array $expected): void {
    $state = $this->runPolicy(['operation' => 'branch'] + $scenario);
    expect($state['result'])->toBe($expected);
})->with('branch cases');

test('tree content includes visible nested graph or site and omits empty branches', function (array $scenario, array $ids): void {
    $state = $this->runPolicy(['operation' => 'tree-content'] + $scenario);
    expect(array_column($state['result'], 'id'))->toBe($ids);
})->with('content cases');

test('tree levels scope actual parent and tree in position order', function (int $parent, bool $editing, array $ids): void {
    $state = $this->runPolicy(['operation' => 'tree-level', 'parent' => $parent, 'editing' => $editing]);
    expect(array_column($state['result'], 'id'))->toBe($ids);
})->with('level cases');

test('allowed tree list and count use the same enabled policy rows', function (): void {
    $state = $this->runPolicy(['operation' => 'trees']);
    expect(array_column($state['result']['rows'], 'id'))->toBe([102,100]);
    expect($state['result']['total'])->toBe(2);
});

test('actual row count cache reuses then refreshes only its principal and class', function (): void {
    $state = $this->runPolicy(['operation' => 'row-cache']);
    expect($state['result']['first'])->toBe(2);
    expect($state['result']['cached'])->toBe(2);
    expect($state['result']['refreshed'])->toBe(3);
    expect($state['result']['stored'])->toBe([['user_id' => 42,'class' => 'tree-test','total_rows' => 3],['user_id' => 43,'class' => 'foreign','total_rows' => 77]]);
});

test('failed native count query does not create a cache success row', function (): void {
    $state = $this->runPolicy(['operation' => 'row-cache', 'failure' => true]);
    expect($state['result']['error'])->toBe('PDOException');
    expect($state['result']['stored'])->toBe([['user_id' => 43,'class' => 'foreign','total_rows' => 77]]);
});

test('resource ownership uses persisted owner and parent join', function (array $scenario, bool $expected): void {
    $state = $this->runPolicy(['operation' => 'ownership'] + $scenario);
    expect($state['result'])->toBe($expected);
})->with('ownership cases');

test('actual stale permission exit preserves foreign tokens and clears stale session', function (string $change): void {
    $state = $this->runPolicy(['operation' => 'revoked-account','disabled' => $change === 'disabled','deleted' => $change === 'deleted']);
    $suspended = $change !== 'epoch';
    expect($state['output'])->toContain($suspended ? 'cactiLoginSuspend' : 'cactiRedirect');
    // A removed account stores no epoch that a later request could match.
    expect($state['session']['sess_user_perms_key'])->toBe($change === 'deleted' ? false : 5);
    foreach (['sess_user_realms','sess_user_config_array','sess_config_array','sess_auth_names','sess_tree_perms','sess_simple_perms','sess_simple_template_perms'] as $key) {
        self::assertArrayNotHasKey($key, $state['session']);
    }
    if ($suspended) {
        self::assertArrayNotHasKey('sess_user_id', $state['session']);
        expect($state['tokens'])->toBe([['user_id' => 43,'token' => 'foreign']]);
    } else {
        expect($state['session']['sess_user_id'])->toBe(42);
        expect($state['tokens'])->toBe([['user_id' => 42,'token' => 'target'],['user_id' => 43,'token' => 'foreign']]);
    }
})->with('revoked cases');

test('management maximum batch has bounded fresh owner policy rows', function (string $resource, string $phase): void {
    $state = $this->runPolicy(['operation' => 'management-bulk', 'resource' => $resource,
        'phase' => $phase, 'size' => 5000, 'hide_disabled' => 'on', 'config' => ['graph_auth_method' => 3]])['result'];
    expect($state['stage'])->toBe('policy');
    expect($state['selection'])->toBe(range(1001, 6000));
    expect($state['owner_queries'])->toBe(0);
    expect($state['eligibility_rows'])->toBe(array_fill(0, 5, 1000));
    self::assertLessThanOrEqual($resource === 'graph' ? 20 : 15, $state['queries']);
    expect($state['error_restored'])->toBe('preserved previous diagnostic');
    expect($state['events'])->toBe([]);
    expect($state['title_ids'])->toBe([]);
})->with('management maximum cases');

test('management batch preserves admission and fresh boundary contracts', function (string $resource, array $scenario, string $stage, ?array $selection): void {
    $state = $this->runPolicy(array_merge(['operation' => 'management-bulk', 'resource' => $resource,
        'config' => ['graph_auth_method' => 3]], $scenario))['result'];
    expect($state['stage'])->toBe($stage);
    expect($state['selection'])->toBe($selection);
    expect($state['owner_queries'])->toBe(0);
    expect($state['error_restored'])->toBe('preserved previous diagnostic');
    expect($state['events'])->toBe([]);
    expect($state['title_ids'])->toBe([]);
    if (($scenario['size'] ?? 0) === 10001) {
        expect($state['queries'])->toBe(0);
        expect($state['eligibility_rows'])->toBe([]);
    }
    if (isset($scenario['generation_change'])) {
        expect($state['injected'])->toBeGreaterThan(0);
        self::assertLessThanOrEqual(2, count($state['eligibility_rows']));
    }
})->with('management admission cases');

test('shared device selection policy uses current rows and bounded queries', function (array $scenario, string $stage, ?array $selection): void {
    $state = $this->runPolicy(array_merge(['operation' => 'management-bulk', 'resource' => 'device',
        'config' => ['graph_auth_method' => 3]], $scenario))['result'];
    expect($state['stage'])->toBe($stage);
    expect($state['selection'])->toBe($selection);
    expect($state['error_restored'])->toBe('preserved previous diagnostic');
    // The helper is a read boundary; migrated HTTP actions are tested through
    // DeviceRouteNativeTest and have their own 100-device selection contract.
    expect($state['events'])->toBe([]);
    expect($state['title_ids'])->toBe([]);
    if (($scenario['size'] ?? 0) === 10001) expect($state['queries'])->toBe(0);
    if (in_array($scenario['size'] ?? 0, [5000, 10000], true)) {
        $chunks = intdiv($scenario['size'], 1000);
        expect($state['eligibility_rows'])->toBe(array_fill(0, $chunks, 1000));
        self::assertLessThanOrEqual(6 + $chunks, $state['queries']);
    }
})->with('management device cases');

test('graph device change reviews every child before any mutation', function (array $scenario, bool $accepted): void {
    $state = $this->runPolicy(array_merge(['operation' => 'graph-device-change','policy' => 2,
        'config' => ['graph_auth_method' => 1]], $scenario))['result'];
    expect($state['admission']['graph'])->toBe(!($scenario['deny_graph'] ?? false));
    if ($scenario['deny_graph'] ?? false) expect($state['admission']['source'])->toBeTrue();
    expect($state['admission']['foreign'])->toBeFalse();
    expect($state['status'])->toBe($accepted);
    expect($state['diagnostic'])->toBe('preserved prior diagnostic');
    expect($state['titles'])->toBe($accepted ? [1001] : []);
    if (($scenario['size'] ?? 0) === 5000) {
        self::assertLessThanOrEqual(60, $state['queries']);
        expect(array_filter($state['sql'], static fn(string $sql): bool => str_contains($sql, 'SELECT id FROM data_local')))->toHaveCount(5);
        $chunkRows = [];
        foreach ($state['sql'] as $index => $sql) {
            if (str_contains($sql, 'SELECT id FROM data_local')) $chunkRows[] = $state['rows'][$index]['rows'];
        }
        expect($chunkRows)->toBe(array_fill(0, 5, 1000));
    }
    if (($scenario['size'] ?? 0) === 10001) {
        expect(array_values(array_filter($state['sql'], static fn(string $sql): bool => str_contains($sql, 'SELECT id FROM data_local'))))->toBe([]);
    }
    if (!$accepted) {
        expect($state['after'])->toBe($state['before']);
        expect($state['writes'])->toBe([]);
    } else {
        $destination = $scenario['destination'] ?? 0;
        expect($state['after']['graph'][0]['host_id'])->toBe($destination);
        foreach ($state['after']['data'] as $row) expect($row['host_id'])->toBe($destination);
        foreach ($state['after']['poller'] as $row) {
            expect($row['host_id'])->toBe($row['local_data_id'] === 0 ? 201 : $destination);
        }
    }
})->with('graph device child cases');
