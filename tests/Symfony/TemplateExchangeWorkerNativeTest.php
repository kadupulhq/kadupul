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
final class TemplateExchangeWorkerNativeTest extends TestCase
{
    use NativeLegacyInstallation;

    private const string PACKAGE = 'SNMP_UPS.xml.gz';
    private const string QUERY = 'resource/snmp_queries/snmp_ups_input.xml';
    private const array OPTIONS = ['profile' => 0, 'remove_orphans' => false, 'replace_svalues' => false, 'image_format' => 3, 'graph_width' => 700, 'graph_height' => 200];

    private string $package = '';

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

    public function testAPackageIsPreviewedImportedExportedAndReimported(): void
    {
        $options = self::OPTIONS;
        $preview = $this->runWorker(['operation' => 'preview', 'actor' => 42, 'kind' => 'package', 'path' => $this->package, 'options' => $options]);

        self::assertSame('ok', $preview['status'], json_encode($preview, JSON_THROW_ON_ERROR));
        self::assertSame('SNMP UPS', $preview['package']['name']);
        self::assertNotEmpty($preview['templates']);
        self::assertSame(['new'], array_values(array_unique(array_column($preview['templates'], 'status'))));
        self::assertContains(self::QUERY, array_column($preview['files'], 'name'));
        self::assertSame(0, $this->rows('host_template'), 'A preview must not write');

        $hashes = array_column($preview['templates'], 'hash');
        $import = $this->runWorker(['operation' => 'import', 'actor' => 42, 'kind' => 'package', 'path' => $this->package, 'options' => $options, 'hashes' => $hashes, 'files' => []]);
        self::assertSame('ok', $import['status']);
        self::assertTrue($import['succeeded'], json_encode($import, JSON_THROW_ON_ERROR));
        self::assertSame(1, $this->rows('host_template'));
        self::assertSame([], array_values(array_diff(scandir($this->directory . '/resource/snmp_queries'), ['.', '..'])), 'Only the selected templates are imported');

        $template = $this->database->query('SELECT id, name FROM host_template')->fetch(\PDO::FETCH_ASSOC);
        $export = $this->runWorker(['operation' => 'export', 'actor' => 43, 'type' => 'host_template', 'id' => (int) $template['id'], 'dependencies' => true]);
        self::assertSame('ok', $export['status']);
        self::assertSame(0, $export['errors']);
        self::assertSame([], $export['messages']);
        self::assertStringContainsString('<name>' . $template['name'] . '</name>', $export['xml']);

        // lib/export.php's raise_message() details come back as codes for the page to translate.
        $missing = $this->runWorker(['operation' => 'export', 'actor' => 43, 'type' => 'host_template', 'id' => 999999, 'dependencies' => false]);
        self::assertSame('ok', $missing['status']);
        self::assertGreaterThan(0, $missing['errors']);
        self::assertSame([28], $missing['messages']);

        $xml = $this->directory . '/export.xml';
        self::assertNotFalse(file_put_contents($xml, $export['xml']));
        $again = $this->runWorker(['operation' => 'preview', 'actor' => 42, 'kind' => 'template', 'path' => $xml, 'options' => $options]);
        self::assertSame('ok', $again['status']);
        self::assertSame([], $again['messages']);
        // The exported Data Source Profile is offered as an imported copy, as lib/import.php names it.
        $changed = array_values(array_filter($again['templates'], static fn(array $row): bool => $row['status'] !== 'unchanged'));
        self::assertSame([['data_source_profile', 'new']], array_map(static fn(array $row): array => [$row['type'], $row['status']], $changed));
        self::assertContains('host_template', array_column($again['templates'], 'type'));
        // The package's script and resource files were not selected, so the template's own list reports them missing.
        self::assertNotEmpty($again['files']);
        self::assertSame(['missing'], array_values(array_unique(array_merge(...array_column($again['files'], 'statuses')))));
        $reimport = $this->runWorker(['operation' => 'import', 'actor' => 42, 'kind' => 'template', 'path' => $xml, 'options' => $options, 'hashes' => array_column($again['templates'], 'hash'), 'files' => []]);
        self::assertSame(['status' => 'ok', 'succeeded' => true, 'messages' => [], 'files' => []], $reimport);
        self::assertSame(1, $this->rows('host_template'));
    }

    public function testTheDifferenceReadsOnlyThePackageDirectories(): void
    {
        $installed = $this->directory . '/' . self::QUERY;
        self::assertNotFalse(file_put_contents($installed, "<interface>\n<name>Installed</name>\n</interface>\n"));
        $diff = $this->runWorker(['operation' => 'diff', 'actor' => 42, 'path' => $this->package, 'file' => self::QUERY]);
        self::assertSame('ok', $diff['status']);
        self::assertTrue($diff['installed']);
        self::assertTrue($diff['packaged']);
        self::assertNotEmpty($diff['groups']);

        foreach (['include/config.php', 'resource/../include/config.php', 'resource/missing.xml/../../include/config.php', '', str_repeat('s', 513)] as $file) {
            self::assertSame(['status' => 'invalid'], $this->runWorker(['operation' => 'diff', 'actor' => 42, 'path' => $this->package, 'file' => $file]), $file);
        }
        self::assertSame(['status' => 'invalid'], $this->runWorker(['operation' => 'diff', 'actor' => 42, 'path' => ['x'], 'file' => self::QUERY]));

        // The name is allowed but the package has no such file and none is installed. Known gap, not a
        // contract: the bundled comparison throws on a side without lines, so the worker reports a failure
        // where its installed/packaged flags were meant to answer. What matters here is that nothing else is read.
        self::assertSame(['status' => 'failed'], $this->runWorker(['operation' => 'diff', 'actor' => 42, 'path' => $this->package, 'file' => 'scripts/absent.php']));
        self::assertStringContainsString('ERROR: Template exchange worker failed: TypeError', (string) file_get_contents($this->directory . '/log/cacti.log'));
    }

    public function testAFileThatIsNotAVerifiedPackageFailsAndIsLogged(): void
    {
        $unsigned = $this->directory . '/unsigned.xml.gz';
        self::assertNotFalse(file_put_contents($unsigned, (string) gzencode('<xml><info><name>Unsigned</name></info></xml>')));

        self::assertSame(['status' => 'failed'], $this->runWorker(['operation' => 'diff', 'actor' => 42, 'path' => $unsigned, 'file' => self::QUERY]));
        foreach (['preview' => [], 'import' => ['hashes' => [], 'files' => []]] as $operation => $selection) {
            $result = $this->runWorker(['operation' => $operation, 'actor' => 42, 'kind' => 'package', 'path' => $unsigned, 'options' => self::OPTIONS] + $selection);
            self::assertSame(['status' => 'failed'], $result, $operation);
        }
        $log = (string) file_get_contents($this->directory . '/log/cacti.log');
        self::assertSame(3, substr_count($log, 'ERROR: Template exchange worker failed: RuntimeException'));
        self::assertStringContainsString('The package signature line is missing, repeated or malformed.', $log);
        self::assertSame(0, $this->rows('host_template'));
        self::assertSame([], array_values(array_diff(scandir($this->directory . '/resource/snmp_queries'), ['.', '..'])));
    }

    public function testOnlyTheSelectedPackageFilesAreWritten(): void
    {
        $profile = (int) $this->database->query('SELECT id FROM data_source_profiles ORDER BY id LIMIT 1')->fetchColumn();
        $import = $this->runWorker(['operation' => 'import', 'actor' => 42, 'kind' => 'package', 'path' => $this->package, 'options' => ['profile' => $profile] + self::OPTIONS, 'hashes' => [], 'files' => [self::QUERY]]);

        self::assertSame('ok', $import['status']);
        self::assertTrue($import['succeeded'], json_encode($import, JSON_THROW_ON_ERROR));
        self::assertSame([], $import['messages']);
        self::assertSame([self::QUERY => 'written'], $import['files']);
        self::assertFileExists($this->directory . '/' . self::QUERY);
        self::assertSame(0, $this->rows('host_template'), 'Selecting only files imports no template');
    }

    public function testATemplateTheImporterRefusesIsNotImported(): void
    {
        // lib/import.php refuses a Data Input Method whose command holds shell metacharacters, without raising a message.
        $xml = $this->directory . '/refused.xml';
        self::assertNotFalse(file_put_contents($xml, $this->templateXml('03', '<name>Probe</name><type_id>1</type_id><input_string>/bin/true; id</input_string><fields></fields>')));
        $command = ['actor' => 42, 'kind' => 'template', 'path' => $xml, 'options' => self::OPTIONS];

        // The page reports a preview that gave no reason as a file that does not read.
        self::assertSame(['status' => 'ok', 'templates' => [], 'files' => [], 'messages' => [7]], $this->runWorker(['operation' => 'preview'] + $command));
        self::assertSame(
            ['status' => 'ok', 'succeeded' => false, 'messages' => [], 'files' => []],
            $this->runWorker(['operation' => 'import', 'hashes' => [], 'files' => []] + $command)
        );
        self::assertSame(0, $this->rows('data_input'));
        self::assertStringContainsString('Refusing to import data input method', (string) file_get_contents($this->directory . '/log/cacti.log'));

        // A file that is absent or empty is refused before lib/import.php is asked.
        self::assertNotFalse(file_put_contents($this->directory . '/empty.xml', ''));
        foreach (['/missing.xml', '/empty.xml'] as $file) {
            self::assertSame(['status' => 'invalid'], $this->runWorker(['operation' => 'preview', 'path' => $this->directory . $file] + $command), $file);
        }
    }

    public function testAPluginHookCannotAddAMalformedRowOrTurnAFailedImportIntoARefusal(): void
    {
        // A plugin's import_action hook handles hash types lib/import.php does not import itself.
        $plugin = $this->directory . '/plugins/exchangeprobe';
        self::assertTrue(mkdir($plugin, 0700, true));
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

        self::assertSame(['status' => 'ok', 'templates' => [], 'files' => [], 'messages' => []], $this->runWorker(['operation' => 'preview'] + $command));

        self::assertNotFalse(file_put_contents($plugin . '/refuse', ''));
        // Nothing was written yet, so the hook's exception is a refused request.
        self::assertSame(['status' => 'invalid'], $this->runWorker(['operation' => 'preview'] + $command));
        self::assertFileDoesNotExist($this->directory . '/log/cacti.log');
        // Once the import started, the same exception is a failure: part of it may have applied.
        self::assertSame(['status' => 'failed'], $this->runWorker(['operation' => 'import', 'hashes' => [], 'files' => []] + $command));
        self::assertStringContainsString('ERROR: Template exchange worker failed: InvalidArgumentException', (string) file_get_contents($this->directory . '/log/cacti.log'));
    }

    public function testAccountsWithoutTheRealmOrDisabledAreDenied(): void
    {
        $options = self::OPTIONS;
        foreach ([43, 44, 99] as $actor) {
            $result = $this->runWorker(['operation' => 'import', 'actor' => $actor, 'kind' => 'package', 'path' => $this->package, 'options' => $options, 'hashes' => [], 'files' => []]);
            self::assertSame(['status' => 'denied'], $result, (string) $actor);
        }
        self::assertSame(['status' => 'denied'], $this->runWorker(['operation' => 'export', 'actor' => 44, 'type' => 'host_template', 'id' => 1, 'dependencies' => false]));
        self::assertSame(0, $this->rows('host_template'));
    }

    public function testMalformedCommandsAreRefusedBeforeTheAccountIsRead(): void
    {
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
            self::assertSame(['status' => 'invalid'], $this->runWorker($command), json_encode($command, JSON_THROW_ON_ERROR));
        }
        self::assertSame(0, $this->rows('host_template'));
        self::assertFileDoesNotExist($this->directory . '/log/cacti.log');
    }

    public function testAWebRequestIsRefusedBeforeTheWorkerReadsInputOrLoadsCacti(): void
    {
        [$head, $body] = explode("\r\n\r\n", $this->requestWorkerOverHttp('legacy-template-exchange.php'), 2);

        self::assertStringStartsWith('HTTP/1.0 404 Not Found', $head);
        self::assertSame('', $body);
        self::assertFileDoesNotExist($this->directory . '/log/cacti.log');
    }

    /** A template file holding one item of the given hash type code, as this version exports it. */
    private function templateXml(string $typeCode, string $fields): string
    {
        $root = dirname(__DIR__, 2);
        $version = trim((string) file_get_contents($root . '/include/cacti_version'));
        self::assertSame(1, preg_match("/'" . preg_quote($version, '/') . "'\\s*=>\\s*'([0-9a-f]{4})'/", (string) file_get_contents($root . '/include/global_arrays.php'), $code));
        $tag = 'hash_' . $typeCode . $code[1] . str_repeat('e', 32);

        return '<cacti><' . $tag . '>' . $fields . '</' . $tag . '></cacti>';
    }

    private function rows(string $table): int
    {
        return (int) $this->database->query('SELECT COUNT(*) FROM `' . $table . '`')->fetchColumn();
    }

    /**
     * @param array<string, mixed> $command
     *
     * @return array<string, mixed>
     */
    private function runWorker(array $command): array
    {
        $process = $this->runMeasuredWorker('legacy-template-exchange.php', json_encode($command, JSON_THROW_ON_ERROR));
        $lines = preg_grep('/^KADUPUL_TEMPLATE_EXCHANGE_RESULT=/', explode("\n", $process->getOutput()));
        self::assertCount(1, $lines, $process->getOutput() . $process->getErrorOutput());
        $result = json_decode(substr((string) reset($lines), strlen('KADUPUL_TEMPLATE_EXCHANGE_RESULT=')), true, 16, JSON_THROW_ON_ERROR);
        self::assertSame($result['status'] === 'ok' ? 0 : 1, $process->getExitCode());

        return $result;
    }
}
