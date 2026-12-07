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
 * account checks refuse before anything is read or written.
 */
final class TemplateExchangeWorkerNativeTest extends TestCase
{
    use NativeLegacyInstallation;

    private const string PACKAGE = 'SNMP_UPS.xml.gz';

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
        $options = ['profile' => 0, 'remove_orphans' => false, 'replace_svalues' => false, 'image_format' => 3, 'graph_width' => 700, 'graph_height' => 200];
        $preview = $this->runWorker(['operation' => 'preview', 'actor' => 42, 'kind' => 'package', 'path' => $this->package, 'options' => $options]);

        self::assertSame('ok', $preview['status'], json_encode($preview, JSON_THROW_ON_ERROR));
        self::assertSame('SNMP UPS', $preview['package']['name']);
        self::assertNotEmpty($preview['templates']);
        self::assertSame(['new'], array_values(array_unique(array_column($preview['templates'], 'status'))));
        self::assertContains('resource/snmp_queries/snmp_ups_input.xml', array_column($preview['files'], 'name'));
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
        $installed = $this->directory . '/resource/snmp_queries/snmp_ups_input.xml';
        self::assertNotFalse(file_put_contents($installed, "<interface>\n<name>Installed</name>\n</interface>\n"));
        $diff = $this->runWorker(['operation' => 'diff', 'actor' => 42, 'path' => $this->package, 'file' => 'resource/snmp_queries/snmp_ups_input.xml']);
        self::assertSame('ok', $diff['status']);
        self::assertTrue($diff['installed']);
        self::assertTrue($diff['packaged']);
        self::assertNotEmpty($diff['groups']);

        foreach (['include/config.php', 'resource/../include/config.php', 'resource/missing.xml/../../include/config.php'] as $file) {
            self::assertSame(['status' => 'invalid'], $this->runWorker(['operation' => 'diff', 'actor' => 42, 'path' => $this->package, 'file' => $file]), $file);
        }
    }

    public function testAccountsWithoutTheRealmOrDisabledAreDenied(): void
    {
        $options = ['profile' => 0, 'remove_orphans' => false, 'replace_svalues' => false, 'image_format' => 3, 'graph_width' => 700, 'graph_height' => 200];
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
        ] as $command) {
            self::assertSame(['status' => 'invalid'], $this->runWorker($command), json_encode($command, JSON_THROW_ON_ERROR));
        }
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
        $process = $this->runLegacyScript('legacy-template-exchange.php', json_encode($command, JSON_THROW_ON_ERROR));
        $lines = preg_grep('/^KADUPUL_TEMPLATE_EXCHANGE_RESULT=/', explode("\n", $process->getOutput()));
        self::assertCount(1, $lines, $process->getOutput() . $process->getErrorOutput());
        $result = json_decode(substr((string) reset($lines), strlen('KADUPUL_TEMPLATE_EXCHANGE_RESULT=')), true, 16, JSON_THROW_ON_ERROR);
        self::assertSame($result['status'] === 'ok' ? 0 : 1, $process->getExitCode());

        return $result;
    }
}
