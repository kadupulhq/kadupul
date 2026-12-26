<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Runs bin/legacy-template-exchange.php unmodified through the real legacy
 * bootstrap, against a disposable schema: a bundled package is previewed and
 * imported, the imported Device Template exported and re-imported, and the
 * account checks refuse before anything is read or written. Each run is
 * measured when this PHPUnit run collects coverage.
 */
abstract class TemplateExchangeWorkerNativeFixture extends TestCase
{
    use NativeLegacyInstallation;

    protected const string PACKAGE = 'SNMP_UPS.xml.gz';

    protected const string QUERY = 'resource/snmp_queries/snmp_ups_input.xml';

    protected const array OPTIONS = ['profile' => 0, 'remove_orphans' => false, 'replace_svalues' => false, 'image_format' => 3, 'graph_width' => 700, 'graph_height' => 200];

    protected string $package = '';

    protected function setUp(): void
    {
        $this->installLegacy('template-exchange', ['legacy-template-exchange.php']);
        // The package's own files must not reach the checkout through the links.
        foreach (['scripts', 'resource'] as $folder) {
            self::assertTrue(unlink($this->directory . '/' . $folder));
            self::assertTrue(mkdir($this->directory . '/' . $folder . '/snmp_queries', 0700, true));
        }
        $this->package = $this->directory . '/upload.xml.gz';
        self::assertTrue(copy(dirname(__DIR__, 2) . '/install/templates/' . self::PACKAGE, $this->package));

        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/cacti.sql');
        preg_match_all('/^INSERT INTO `data_source_profiles(?:_rra)?` VALUES [^;]+;$/m', $source, $profiles);
        self::assertNotEmpty($profiles[0]);
        foreach ($profiles[0] as $insert) {
            $this->database->exec($insert);
        }
        // 42 may export and import; 43 may only export; 44 is disabled.
        $this->database->exec("INSERT INTO user_auth (id, username, password, enabled, realm) VALUES
            (42, 'operator', 'x', 'on', 0), (43, 'exporter', 'x', 'on', 0), (44, 'disabled', 'x', '', 0)");
        $this->database->exec('INSERT INTO user_auth_realm (user_id, realm_id) VALUES (42, 8), (42, 16), (42, 17), (43, 8), (43, 16), (44, 8), (44, 16), (44, 17)');
    }

    protected function tearDown(): void
    {
        $this->uninstallLegacy();
    }

    /** A template file holding one item of the given hash type code, as this version exports it. */
    protected function templateXml(string $typeCode, string $fields): string
    {
        $root = dirname(__DIR__, 2);
        $version = trim((string) file_get_contents($root . '/include/cacti_version'));
        self::assertSame(1, preg_match("/'" . preg_quote($version, '/') . "'\\s*=>\\s*'([0-9a-f]{4})'/", (string) file_get_contents($root . '/include/global_arrays.php'), $code));
        $tag = 'hash_' . $typeCode . $code[1] . str_repeat('e', 32);

        return '<cacti><' . $tag . '>' . $fields . '</' . $tag . '></cacti>';
    }

    protected function rows(string $table): int
    {
        return (int) $this->database->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
    }

    /**
     * @param array<string, mixed> $command
     *
     * @return array<string, mixed>
     */
    protected function runWorker(array $command): array
    {
        $process = $this->runLegacyScript('legacy-template-exchange.php', json_encode($command, JSON_THROW_ON_ERROR));
        $lines = preg_grep('/^KADUPUL_TEMPLATE_EXCHANGE_RESULT=/', explode("\n", $process->getOutput()));
        self::assertCount(1, $lines, $process->getOutput() . $process->getErrorOutput());
        $result = json_decode(substr((string) reset($lines), strlen('KADUPUL_TEMPLATE_EXCHANGE_RESULT=')), true, 16, JSON_THROW_ON_ERROR);
        self::assertSame($result['status'] === 'ok' ? 0 : 1, $process->getExitCode());

        return $result;
    }
}

pest()->extend(TemplateExchangeWorkerNativeFixture::class);

test('a package is previewed imported exported and reimported', function (): void {
    $options = self::OPTIONS;
    $preview = $this->runWorker(['operation' => 'preview', 'actor' => 42, 'kind' => 'package', 'path' => $this->package, 'options' => $options]);

    expect($preview['status'])->toBe('ok', json_encode($preview, JSON_THROW_ON_ERROR));
    expect($preview['package']['name'])->toBe('SNMP UPS');
    self::assertNotEmpty($preview['templates']);
    expect(array_values(array_unique(array_column($preview['templates'], 'status'))))->toBe(['new']);
    self::assertContains(self::QUERY, array_column($preview['files'], 'name'));
    expect($this->rows('host_template'))->toBe(0, 'A preview must not write');

    $hashes = array_column($preview['templates'], 'hash');
    $import = $this->runWorker(['operation' => 'import', 'actor' => 42, 'kind' => 'package', 'path' => $this->package, 'options' => $options, 'hashes' => $hashes, 'files' => []]);
    expect($import['status'])->toBe('ok');
    expect($import['succeeded'])->toBeTrue(json_encode($import, JSON_THROW_ON_ERROR));
    expect($this->rows('host_template'))->toBe(1);
    expect(array_values(array_diff(scandir($this->directory . '/resource/snmp_queries'), ['.', '..'])))->toBe([], 'Only the selected templates are imported');

    $template = $this->database->query('SELECT id, name FROM host_template')->fetch(\PDO::FETCH_ASSOC);
    $export = $this->runWorker(['operation' => 'export', 'actor' => 43, 'type' => 'host_template', 'id' => (int) $template['id'], 'dependencies' => true]);
    expect($export['status'])->toBe('ok');
    expect($export['errors'])->toBe(0);
    expect($export['messages'])->toBe([]);
    expect($export['xml'])->toContain('<name>' . $template['name'] . '</name>');

    // lib/export.php's raise_message() details come back as codes for the page to translate.
    $missing = $this->runWorker(['operation' => 'export', 'actor' => 43, 'type' => 'host_template', 'id' => 999999, 'dependencies' => false]);
    expect($missing['status'])->toBe('ok');
    expect($missing['errors'])->toBeGreaterThan(0);
    expect($missing['messages'])->toBe([28]);

    $xml = $this->directory . '/export.xml';
    self::assertNotFalse(file_put_contents($xml, $export['xml']));
    $again = $this->runWorker(['operation' => 'preview', 'actor' => 42, 'kind' => 'template', 'path' => $xml, 'options' => $options]);
    expect($again['status'])->toBe('ok');
    expect($again['messages'])->toBe([]);
    // The exported Data Source Profile is offered as an imported copy, as lib/import.php names it.
    $changed = array_values(array_filter($again['templates'], static fn(array $row): bool => $row['status'] !== 'unchanged'));
    expect(array_map(static fn(array $row): array => [$row['type'], $row['status']], $changed))->toBe([['data_source_profile', 'new']]);
    self::assertContains('host_template', array_column($again['templates'], 'type'));
    // The package's script and resource files were not selected, so the template's own list reports them missing.
    self::assertNotEmpty($again['files']);
    expect(array_values(array_unique(array_merge(...array_column($again['files'], 'statuses')))))->toBe(['missing']);
    $reimport = $this->runWorker(['operation' => 'import', 'actor' => 42, 'kind' => 'template', 'path' => $xml, 'options' => $options, 'hashes' => array_column($again['templates'], 'hash'), 'files' => []]);
    expect($reimport)->toBe(['status' => 'ok', 'succeeded' => true, 'messages' => [], 'files' => []]);
    expect($this->rows('host_template'))->toBe(1);
});

test('the difference reads only the package directories', function (): void {
    $installed = $this->directory . '/' . self::QUERY;
    self::assertNotFalse(file_put_contents($installed, "<interface>\n<name>Installed</name>\n</interface>\n"));
    $diff = $this->runWorker(['operation' => 'diff', 'actor' => 42, 'path' => $this->package, 'file' => self::QUERY]);
    expect($diff['status'])->toBe('ok');
    expect($diff['installed'])->toBeTrue();
    expect($diff['packaged'])->toBeTrue();
    self::assertNotEmpty($diff['groups']);

    foreach (['include/config.php', 'resource/../include/config.php', 'resource/missing.xml/../../include/config.php', '', str_repeat('s', 513)] as $file) {
        expect($this->runWorker(['operation' => 'diff', 'actor' => 42, 'path' => $this->package, 'file' => $file]))->toBe(['status' => 'invalid'], $file);
    }
    expect($this->runWorker(['operation' => 'diff', 'actor' => 42, 'path' => ['x'], 'file' => self::QUERY]))->toBe(['status' => 'invalid']);

    // The name is allowed but the package has no such file and none is installed. Known gap, not a
    // contract: the bundled comparison throws on a side without lines, so the worker reports a failure
    // where its installed/packaged flags were meant to answer. What matters here is that nothing else is read.
    expect($this->runWorker(['operation' => 'diff', 'actor' => 42, 'path' => $this->package, 'file' => 'scripts/absent.php']))->toBe(['status' => 'failed']);
    expect((string) file_get_contents($this->directory . '/log/cacti.log'))->toContain('ERROR: Template exchange worker failed: TypeError');
});

test('a file that is not a verified package fails and is logged', function (): void {
    $unsigned = $this->directory . '/unsigned.xml.gz';
    self::assertNotFalse(file_put_contents($unsigned, (string) gzencode('<xml><info><name>Unsigned</name></info></xml>')));

    expect($this->runWorker(['operation' => 'diff', 'actor' => 42, 'path' => $unsigned, 'file' => self::QUERY]))->toBe(['status' => 'failed']);
    foreach (['preview' => [], 'import' => ['hashes' => [], 'files' => []]] as $operation => $selection) {
        $result = $this->runWorker(['operation' => $operation, 'actor' => 42, 'kind' => 'package', 'path' => $unsigned, 'options' => self::OPTIONS] + $selection);
        expect($result)->toBe(['status' => 'failed'], $operation);
    }
    $log = (string) file_get_contents($this->directory . '/log/cacti.log');
    expect(substr_count($log, 'ERROR: Template exchange worker failed: RuntimeException'))->toBe(3);
    expect($log)->toContain('The package signature line is missing, repeated or malformed.');
    expect($this->rows('host_template'))->toBe(0);
    expect(array_values(array_diff(scandir($this->directory . '/resource/snmp_queries'), ['.', '..'])))->toBe([]);
});

test('only the selected package files are written', function (): void {
    $profile = (int) $this->database->query('SELECT id FROM data_source_profiles ORDER BY id LIMIT 1')->fetchColumn();
    $import = $this->runWorker(['operation' => 'import', 'actor' => 42, 'kind' => 'package', 'path' => $this->package, 'options' => ['profile' => $profile] + self::OPTIONS, 'hashes' => [], 'files' => [self::QUERY]]);

    expect($import['status'])->toBe('ok');
    expect($import['succeeded'])->toBeTrue(json_encode($import, JSON_THROW_ON_ERROR));
    expect($import['messages'])->toBe([]);
    expect($import['files'])->toBe([self::QUERY => 'written']);
    self::assertFileExists($this->directory . '/' . self::QUERY);
    expect($this->rows('host_template'))->toBe(0, 'Selecting only files imports no template');
});

test('a template the importer refuses is not imported', function (): void {
    // lib/import.php refuses a Data Input Method whose command holds shell metacharacters, without raising a message.
    $xml = $this->directory . '/refused.xml';
    self::assertNotFalse(file_put_contents($xml, $this->templateXml('03', '<name>Probe</name><type_id>1</type_id><input_string>/bin/true; id</input_string><fields></fields>')));
    $command = ['actor' => 42, 'kind' => 'template', 'path' => $xml, 'options' => self::OPTIONS];

    // The page reports a preview that gave no reason as a file that does not read.
    expect($this->runWorker(['operation' => 'preview'] + $command))->toBe(['status' => 'ok', 'templates' => [], 'files' => [], 'messages' => [7]]);
    expect($this->runWorker(['operation' => 'import', 'hashes' => [], 'files' => []] + $command))->toBe(['status' => 'ok', 'succeeded' => false, 'messages' => [], 'files' => []]);
    expect($this->rows('data_input'))->toBe(0);
    expect((string) file_get_contents($this->directory . '/log/cacti.log'))->toContain('Refusing to import data input method');

    // A file that is absent or empty is refused before lib/import.php is asked.
    self::assertNotFalse(file_put_contents($this->directory . '/empty.xml', ''));
    foreach (['/missing.xml', '/empty.xml'] as $file) {
        expect($this->runWorker(['operation' => 'preview', 'path' => $this->directory . $file] + $command))->toBe(['status' => 'invalid'], $file);
    }
});

test('a plugin hook cannot add a malformed row or turn a failed import into a refusal', function (): void {
    // A plugin's import_action hook handles hash types lib/import.php does not import itself.
    $plugin = $this->directory . '/plugins/exchangeprobe';
    expect(mkdir($plugin, 0700, true))->toBeTrue();
    self::assertNotFalse(file_put_contents($plugin . '/setup.php', <<<'PHP'
        <?php
        function exchangeprobe_import_action($param)
        {
            if (is_file(__DIR__ . '/refuse')) {
                throw new InvalidArgumentException('probe');
            }
            // Reported without the hash the page selects a row by.
            $GLOBALS['import_debug_info'] = array('type' => 'new', 'title' => 'Probe item');

            return $param;
        }
        PHP));
    $this->database->exec("INSERT INTO plugin_hooks (name, hook, file, function, status) VALUES ('exchangeprobe', 'import_action', 'setup.php', 'exchangeprobe_import_action', 1)");
    $xml = $this->directory . '/plugin.xml';
    self::assertNotFalse(file_put_contents($xml, $this->templateXml('14', '<name>Probe</name>')));
    $command = ['actor' => 42, 'kind' => 'template', 'path' => $xml, 'options' => self::OPTIONS];

    expect($this->runWorker(['operation' => 'preview'] + $command))->toBe(['status' => 'ok', 'templates' => [], 'files' => [], 'messages' => []]);

    self::assertNotFalse(file_put_contents($plugin . '/refuse', ''));
    // Nothing was written yet, so the hook's exception is a refused request.
    expect($this->runWorker(['operation' => 'preview'] + $command))->toBe(['status' => 'invalid']);
    self::assertFileDoesNotExist($this->directory . '/log/cacti.log');
    // Once the import started, the same exception is a failure: part of it may have applied.
    expect($this->runWorker(['operation' => 'import', 'hashes' => [], 'files' => []] + $command))->toBe(['status' => 'failed']);
    expect((string) file_get_contents($this->directory . '/log/cacti.log'))->toContain('ERROR: Template exchange worker failed: InvalidArgumentException');
});

test('accounts without the realm or disabled are denied', function (): void {
    $options = self::OPTIONS;
    foreach ([43, 44, 99] as $actor) {
        $result = $this->runWorker(['operation' => 'import', 'actor' => $actor, 'kind' => 'package', 'path' => $this->package, 'options' => $options, 'hashes' => [], 'files' => []]);
        expect($result)->toBe(['status' => 'denied'], (string) $actor);
    }
    expect($this->runWorker(['operation' => 'export', 'actor' => 44, 'type' => 'host_template', 'id' => 1, 'dependencies' => false]))->toBe(['status' => 'denied']);
    expect($this->rows('host_template'))->toBe(0);
});

test('malformed commands are refused before the account is read', function (): void {
    foreach ([
        ['operation' => 'export', 'actor' => 42, 'type' => 'user_auth', 'id' => 1, 'dependencies' => false],
        ['operation' => 'export', 'actor' => 42, 'type' => 'host_template', 'id' => '1', 'dependencies' => false],
        ['operation' => 'export', 'actor' => 42, 'type' => 'host_template', 'id' => 1, 'dependencies' => false, 'extra' => 1],
        ['operation' => 'delete', 'actor' => 42],
        ['operation' => 'diff', 'actor' => 0, 'path' => $this->package, 'file' => 'resource/x.xml'],
        ['operation' => 'preview', 'actor' => 42, 'kind' => 'archive', 'path' => $this->package, 'options' => self::OPTIONS],
        ['operation' => 'preview', 'actor' => 42, 'kind' => 'package', 'path' => $this->package, 'options' => ['profile' => -1] + self::OPTIONS],
        ['operation' => 'preview', 'actor' => 42, 'kind' => 'package', 'path' => $this->package, 'options' => ['debug' => true] + self::OPTIONS],
        ['operation' => 'preview', 'actor' => 42, 'kind' => 'package', 'path' => $this->package, 'options' => ['image_format' => 0] + self::OPTIONS],
        ['operation' => 'preview', 'actor' => 42, 'kind' => 'package', 'path' => $this->package, 'options' => ['graph_width' => '700'] + self::OPTIONS],
        ['operation' => 'import', 'actor' => 42, 'kind' => 'package', 'path' => $this->package, 'options' => self::OPTIONS, 'hashes' => ['a' => 'b'], 'files' => []],
        ['operation' => 'import', 'actor' => 42, 'kind' => 'package', 'path' => $this->package, 'options' => self::OPTIONS, 'hashes' => [], 'files' => [1]],
    ] as $command) {
        expect($this->runWorker($command))->toBe(['status' => 'invalid'], json_encode($command, JSON_THROW_ON_ERROR));
    }
    expect($this->rows('host_template'))->toBe(0);
    self::assertFileDoesNotExist($this->directory . '/log/cacti.log');
});

test('a web request is refused before the worker reads input or loads cacti', function (): void {
    [$head, $body] = explode("\r\n\r\n", $this->requestWorkerOverHttp('legacy-template-exchange.php'), 2);

    self::assertStringStartsWith('HTTP/1.0 404 Not Found', $head);
    expect($body)->toBe('');
    self::assertFileDoesNotExist($this->directory . '/log/cacti.log');
});
