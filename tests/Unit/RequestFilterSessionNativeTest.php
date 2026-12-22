<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 1) . '/Helpers/PestCodeCoverageCompatibility.php';

final class RequestFilterSessionNativeTest extends TestCase
{
    use \PestCodeCoverageCompatibility;

    private static bool $coverageEvidenceChecked = false;

    #[\PHPUnit\Framework\Attributes\DataProvider('requestCases')]
    public function testListFiltersPreserveSessionAndOrderedDefaults(string $prefix, string $selector, string $mode): void
    {
        $session = array('sentinel' => 'keep', 'sess_unrelated_filter' => 'foreign', 'sess_unrelated_page' => 6);
        $foreignPrefixes = array_diff(array('sess_dt', 'sess_gm', 'sess_gm_item'), array($prefix));
        foreach ($foreignPrefixes as $foreignPrefix) {
            $session[$foreignPrefix . '_filter'] = 'foreign ' . $foreignPrefix;
            $session[$foreignPrefix . '_page'] = 6;
        }
        $remembered = array('rows' => 13, 'page' => 5, 'filter' => 'remembered', 'associated' => 'false');
        $explicit = array('rows' => '9', 'page' => '4', 'filter' => 'Needle & <tag>', 'associated' => 'false');
        $defaults = array('rows' => 23, 'page' => '1', 'filter' => '', 'associated' => 'true');
        if ($selector !== '') {
            $remembered[$selector] = 18;
            $explicit[$selector] = '17';
            $defaults[$selector] = '-1';
        }
        if (in_array($mode, array('remembered', 'clear', 'changed', 'changed_rows', 'changed_associated', 'changed_selector', 'page_only', 'reset'), true)) {
            foreach ($remembered as $name => $value) {
                $session[$name === 'rows' ? 'sess_default_rows' : $prefix . '_' . $name] = $value;
            }
            // Rows intentionally use the shared key, not this namespaced key.
            $session[$prefix . '_rows'] = 88;
        }
        $request = array();
        $expected = $defaults;
        if ($mode === 'explicit' || $mode === 'reset') {
            $request = $explicit;
            $expected = array('rows' => 9, 'page' => 4, 'filter' => $explicit['filter'], 'associated' => 'false');
            if ($selector !== '') {
                $expected[$selector] = 17;
            }
            if ($mode === 'reset') {
                $request['reset'] = '1';
            }
        } elseif ($mode === 'remembered') {
            $expected = $remembered;
        } elseif ($mode === 'clear') {
            $request = array('clear' => '1') + $explicit;
        } elseif (str_starts_with($mode, 'changed')) {
            $name = array('changed' => 'filter', 'changed_rows' => 'rows', 'changed_associated' => 'associated', 'changed_selector' => $selector)[$mode];
            $value = array('changed' => 'changed', 'changed_rows' => 7, 'changed_associated' => 'true', 'changed_selector' => 22)[$mode];
            $request = array($name => (string) $value, 'page' => '8');
            $expected = $remembered;
            $expected[$name] = $value;
            $expected['page'] = 1;
        } elseif ($mode === 'page_only') {
            $request = array('page' => '8');
            $expected = $remembered;
            $expected['page'] = 8;
        } elseif ($mode === 'undefined') {
            $request = array_fill_keys(array_keys($defaults), 'undefined');
        }
        $filters = array(
            'rows' => array('filter' => FILTER_VALIDATE_INT, 'pageset' => true, 'default' => 23),
            'page' => array('filter' => FILTER_VALIDATE_INT, 'default' => '1'),
            'filter' => array('filter' => FILTER_DEFAULT, 'pageset' => true, 'default' => ''),
        );
        if ($selector !== '') {
            $filters[$selector] = array('filter' => FILTER_VALIDATE_INT, 'pageset' => true, 'default' => '-1');
        }
        $filters['associated'] = array('filter' => FILTER_VALIDATE_REGEXP, 'options' => array('options' => array('regexp' => '(true|false)')), 'pageset' => true, 'default' => 'true');
        $state = $this->render(array('filters' => $filters, 'prefix' => $prefix, 'request' => $request, 'session' => $session));
        foreach ($expected as $name => $value) {
            self::assertSame($value, $state['request'][$name], $name);
            self::assertSame($value, $state['session'][$name === 'rows' ? 'sess_default_rows' : $prefix . '_' . $name], $name . ' session');
        }
        self::assertSame('keep', $state['session']['sentinel']);
        self::assertSame('foreign', $state['session']['sess_unrelated_filter']);
        self::assertSame(6, $state['session']['sess_unrelated_page']);
        if (isset($session[$prefix . '_rows'])) {
            self::assertSame(88, $state['session'][$prefix . '_rows']);
        }
        foreach ($foreignPrefixes as $foreignPrefix) {
            self::assertSame('foreign ' . $foreignPrefix, $state['session'][$foreignPrefix . '_filter']);
            self::assertSame(6, $state['session'][$foreignPrefix . '_page']);
        }
        self::assertSame(str_starts_with($mode, 'changed'), isset($state['request']['changed']));
        self::assertSame('', $state['output']);
        if ($mode === 'defaults') {
            $keys = array('action', ...array_keys($filters));
            self::assertSame($keys, array_keys($state['request']));
        }
    }

    public static function requestCases(): array
    {
        $choices = array(array('sess_gm', 'graph_template_id'), array('sess_dt', ''));
        $cases = array();
        foreach ($choices as $choice) {
            foreach (array('defaults', 'explicit', 'remembered', 'clear', 'changed', 'changed_rows', 'changed_associated', 'changed_selector', 'page_only', 'reset', 'undefined') as $mode) {
                if ($mode === 'changed_selector' && $choice[1] === '') {
                    continue;
                }
                $cases[$choice[0] . ' ' . $mode] = array_merge($choice, array($mode));
            }
        }
        return $cases;
    }

    private function render(array $scenario): array
    {
        $root = dirname(__DIR__, 2);
        $directory = sys_get_temp_dir() . '/request-filter-' . bin2hex(random_bytes(8));
        $coverage = $this->getTestResultObject()->getCodeCoverage();
        $command = array(PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'error_reporting=24575', '-d', 'pcov.directory=' . $root, '-d', 'pcov.exclude=~/(include/vendor|tests)/~', $root . '/tests/Fixtures/request-filter-session-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), $directory);
        if ($coverage !== null) {
            $command[] = 'coverage';
        }
        try {
            $process = proc_open($command, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
            self::assertIsResource($process);
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $error . $output);
            self::assertSame('', $error);
            if ($coverage !== null) {
                $reports = glob($directory . '/*.coverage');
                self::assertCount(1, $reports);
                require_once $root . '/tests/Helpers/NativeChildCoverageEvidence.php';
                $childCoverage = NativeChildCoverageEvidence::load($reports[0], $root, 'tests/Fixtures/request-filter-session-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), array('lib/html.php', 'lib/html_utility.php', 'lib/functions.php', 'lib/variables.php', 'src/Platform/Infrastructure/Legacy/HostDataSubstitution.php', 'include/global_constants.php', 'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php', 'lib/rrd.php', 'src/Graphing/Infrastructure/Rrd/ProxyCipher.php', 'lib/dsdebug.php', 'lib/rrd_maintenance.php', 'lib/poller.php', 'lib/boost.php', 'lib/api_data_source.php', 'lib/rrdcheck.php', 'lib/dsstats.php'), array('request-validation-returned', 'request-session-observed'), array('lib/html_utility.php'));
                if (!self::$coverageEvidenceChecked) {
                    self::assertSame(29, NativeChildCoverageEvidence::verifyRejections($reports[0], $root, 'tests/Fixtures/request-filter-session-native.php', json_encode($scenario, JSON_THROW_ON_ERROR), array('lib/html.php', 'lib/html_utility.php', 'lib/functions.php', 'lib/variables.php', 'src/Platform/Infrastructure/Legacy/HostDataSubstitution.php', 'include/global_constants.php', 'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php', 'lib/rrd.php', 'src/Graphing/Infrastructure/Rrd/ProxyCipher.php', 'lib/dsdebug.php', 'lib/rrd_maintenance.php', 'lib/poller.php', 'lib/boost.php', 'lib/api_data_source.php', 'lib/rrdcheck.php', 'lib/dsstats.php'), array('request-validation-returned', 'request-session-observed'), array('lib/html_utility.php'), 'lib/rrd.php'));
                    self::$coverageEvidenceChecked = true;
                }
                $coverage->merge($childCoverage);
            }
            return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        } finally {
            foreach (glob($directory . '/*.coverage') as $report) {
                if (is_file($report . '.json')) {
                    unlink($report . '.json');
                }
                unlink($report);
            }
            unlink($directory . '/include/auth.php');
            rmdir($directory . '/include');
            rmdir($directory);
        }
    }
}
