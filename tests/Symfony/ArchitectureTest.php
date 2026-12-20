<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests;

use PHPUnit\Framework\TestCase;

final class ArchitectureTest extends TestCase
{
    /** Keep in step with the ConsoleSupport layer in deptrac.yaml. */
    private const array CONSOLE_SUPPORT = [
        'Kadupul\\Platform\\Infrastructure\\Symfony\\Console\\CliPresentation',
        'Kadupul\\Platform\\Infrastructure\\Symfony\\Console\\CommandResult',
        'Kadupul\\Platform\\Infrastructure\\Symfony\\Console\\InvalidLegacyArgument',
        'Kadupul\\Platform\\Infrastructure\\Symfony\\Console\\LegacyArguments',
        'Kadupul\\Platform\\Infrastructure\\Symfony\\Console\\LegacyCli',
        'Kadupul\\Platform\\Infrastructure\\Symfony\\Console\\LegacyRequest',
        'Kadupul\\Platform\\Infrastructure\\Symfony\\Console\\OutputMode',
        'Kadupul\\Platform\\Infrastructure\\Symfony\\Console\\ResultRenderer',
        'Kadupul\\Platform\\Infrastructure\\Legacy\\InstallationVersion',
    ];

    /** Keep in step with the PersistenceSupport layer in deptrac.yaml. */
    private const array PERSISTENCE_SUPPORT = [
        'Kadupul\\Platform\\Infrastructure\\Persistence\\AuditedPrimaryWrite',
    ];

    public function testModuleDependenciesPointInwardAndCrossOnlyContracts(): void
    {
        $root = dirname(__DIR__, 2) . '/src/';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root));
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php' || $file->getFilename() === 'Kernel.php') {
                continue;
            }
            $relative = substr($file->getPathname(), strlen($root));
            [$module, $layer] = explode('/', $relative);
            $isLegacyInfrastructure = str_starts_with($relative, $module . '/Infrastructure/Legacy/');
            foreach (token_get_all(file_get_contents($file->getPathname())) as $token) {
                if (!is_array($token)) {
                    continue;
                }
                [$kind, $value] = $token;
                if (!$isLegacyInfrastructure) {
                    self::assertNotContains($kind, [T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE], $relative);
                }
                if ($layer !== 'Infrastructure') {
                    self::assertNotSame(T_GLOBAL, $kind, $relative);
                    if ($kind === T_VARIABLE) {
                        self::assertNotContains($value, ['$_SESSION', '$_SERVER', '$_GET', '$_POST', '$_COOKIE', '$_REQUEST', '$_FILES', '$_ENV', '$GLOBALS'], $relative);
                    }
                    if ($kind === T_STRING) {
                        self::assertDoesNotMatchRegularExpression('/^(db_|session_|get_allowed_)/', $value, $relative);
                    }
                }
                if (!in_array($kind, [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                    continue;
                }
                $name = ltrim($value, '\\');
                if (str_starts_with($name, 'Kadupul\\')) {
                    $parts = explode('\\', $name);
                    $targetModule = $parts[1];
                    $targetLayer = $parts[2] ?? '';
                    // A Domain/Application file may depend on its own module's other
                    // Domain/Application code (including its own namespace declaration,
                    // which tokenizes the same way as a use import) but never reaches
                    // Platform's Contract or Infrastructure layers, its own included.
                    $ownModuleUseCase = $targetModule === $module && in_array($targetLayer, ['Domain', 'Application'], true);
                    if (in_array($layer, ['Domain', 'Application'], true) && !$ownModuleUseCase) {
                        self::assertNotSame('Platform', $targetModule, $relative . ' imports technical integration API ' . $name);
                    }
                    if ($targetModule !== $module) {
                        // The shared console toolkit and audited write transaction (Deptrac layers
                        // ConsoleSupport and PersistenceSupport) are the only non-Contract APIs a
                        // module's own Infrastructure may import.
                        if ($layer === 'Infrastructure' && in_array($name, [...self::CONSOLE_SUPPORT, ...self::PERSISTENCE_SUPPORT], true)) {
                            continue;
                        }
                        self::assertSame('Contract', $targetLayer, $relative . ' imports ' . $name);
                    } elseif ($layer === 'Domain') {
                        self::assertSame('Domain', $targetLayer, $relative . ' imports ' . $name);
                    } elseif (in_array($layer, ['Application', 'Contract'], true)) {
                        self::assertNotSame('Infrastructure', $targetLayer, $relative . ' imports ' . $name);
                    }
                } elseif ($layer !== 'Infrastructure' && str_contains($name, '\\')) {
                    self::fail($relative . ' depends on external implementation ' . $name);
                }
            }
        }
    }

    public function testHttpControllersReceiveStateThroughTheirRequestBoundary(): void
    {
        $controllers = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src', \FilesystemIterator::SKIP_DOTS));
        $count = 0;
        foreach ($controllers as $file) {
            if ($file->getExtension() !== 'php' || !str_contains($file->getPathname(), '/Symfony/Controller/')) {
                continue;
            }
            ++$count;
            $source = file_get_contents($file->getPathname());
            self::assertIsString($source);
            foreach (token_get_all($source) as $token) {
                if (!is_array($token)) {
                    continue;
                }
                self::assertNotSame(T_GLOBAL, $token[0], $file->getPathname());
                if ($token[0] === T_VARIABLE) {
                    self::assertNotContains($token[1], ['$GLOBALS', '$_SESSION', '$_SERVER', '$_GET', '$_POST', '$_COOKIE', '$_REQUEST', '$_FILES', '$_ENV'], $file->getPathname());
                }
            }
        }
        self::assertGreaterThan(0, $count, 'Controller discovery must not be empty.');
    }

    /**
     * TableConversionStep sends DDL with no operator check and no audit. Only
     * ConvertTables, which adds both, and the installer's adapter may use it,
     * and only lib/installer.php may call that adapter, so a new command
     * cannot pick up unchecked DDL by injecting either one.
     */
    public function testOnlyTheInstallerConvertsTablesWithoutAnOperator(): void
    {
        $this->assertOnlyTheseFilesName([
            'TableConversionStep' => [
                'src/Platform/Application/Command/TableConversionStep.php',
                'src/Platform/Application/Command/ConvertTables.php',
                'src/Platform/Infrastructure/Legacy/InstallerTableConversion.php',
                'config/services.yaml',
            ],
            'InstallerTableConversion' => [
                'src/Platform/Infrastructure/Legacy/InstallerTableConversion.php',
                'config/services.yaml',
                'lib/installer.php',
            ],
        ]);
    }

    /**
     * The schema ports send DDL without checking an operator; only their use
     * cases, which check and audit, and their adapters may name them. The
     * catalogs name their port in a docblock.
     */
    public function testOnlyTheSchemaUseCasesReachTheSchemaPorts(): void
    {
        $this->assertOnlyTheseFilesName([
            'TableConversion' => [
                'src/Platform/Application/Command/ConvertTables.php',
                'src/Platform/Application/Command/TableConversionStep.php',
                'src/Platform/Application/Port/TableCatalog.php',
                'src/Platform/Application/Port/TableConversion.php',
                'src/Platform/Infrastructure/Legacy/InstallerTableConversion.php',
                'src/Platform/Infrastructure/Persistence/DbalTableConversion.php',
                'config/services.yaml',
            ],
            'ColumnWidening' => [
                'src/Platform/Application/Command/WidenIdColumns.php',
                'src/Platform/Application/Port/ColumnCatalog.php',
                'src/Platform/Application/Port/ColumnWidening.php',
                'src/Platform/Infrastructure/Persistence/DbalColumnWidening.php',
                'config/services.yaml',
            ],
            'SchemaAudit' => [
                'src/Platform/Application/Command/AuditDatabase.php',
                'src/Platform/Application/Port/AuditCatalog.php',
                'src/Platform/Application/Port/SchemaAudit.php',
                'src/Platform/Infrastructure/Persistence/DbalSchemaAudit.php',
                'config/services.yaml',
            ],
            'AuditBaselineStore' => [
                'src/Platform/Application/Command/AuditDatabase.php',
                'src/Platform/Application/Port/AuditBaselineStore.php',
                'src/Platform/Infrastructure/Persistence/DbalAuditBaselineStore.php',
                'config/services.yaml',
            ],
            'InstallationUpgrade' => [
                'src/Platform/Application/Command/AuditDatabase.php',
                'src/Platform/Application/Port/InstallationUpgrade.php',
                'src/Platform/Infrastructure/Legacy/LegacyInstallationUpgrade.php',
                'config/services.yaml',
            ],
        ]);
    }

    /**
     * The concrete adapters send the same unchecked DDL as their ports, and
     * MaintenanceConnections::execute() runs any statement it is given. Only
     * the container may wire the adapters, and only the adapters may hold the
     * connections, so no command can inject around the use cases.
     */
    public function testOnlyTheSchemaAdaptersReachTheMaintenanceConnections(): void
    {
        $this->assertOnlyTheseFilesName([
            'DbalTableConversion' => [
                'src/Platform/Infrastructure/Persistence/DbalTableConversion.php',
                'config/services.yaml',
            ],
            'DbalColumnWidening' => [
                'src/Platform/Infrastructure/Persistence/DbalColumnWidening.php',
                'config/services.yaml',
            ],
            'DbalSchemaAudit' => [
                'src/Platform/Infrastructure/Persistence/DbalSchemaAudit.php',
                'config/services.yaml',
            ],
            'DbalAuditBaselineStore' => [
                'src/Platform/Infrastructure/Persistence/DbalAuditBaselineStore.php',
                'config/services.yaml',
            ],
            'MaintenanceConnections' => [
                'src/Platform/Infrastructure/Persistence/MaintenanceConnections.php',
                'src/Platform/Infrastructure/Persistence/DbalTableConversion.php',
                'src/Platform/Infrastructure/Persistence/DbalColumnWidening.php',
                'src/Platform/Infrastructure/Persistence/DbalSchemaAudit.php',
                'src/Platform/Infrastructure/Persistence/DbalAuditBaselineStore.php',
            ],
        ]);
    }

    /**
     * A legacy worker runs lib/ code, including plugin upgrades, with no
     * operator check of its own. Only its adapter may start one, and only
     * the container may wire that adapter, so the upgrade stays behind
     * AuditDatabase's realm check, and only the adapter names the worker's
     * file. The worker names its caller in a comment.
     */
    public function testOnlyTheWorkerAdaptersStartALegacyWorker(): void
    {
        $this->assertOnlyTheseFilesName([
            'LegacyWorkerProcess' => [
                'src/Platform/Infrastructure/Legacy/LegacyWorkerProcess.php',
                'src/Platform/Infrastructure/Legacy/LegacyInstallationUpgrade.php',
                'src/Platform/Infrastructure/Legacy/WebLegacyWorkerProcess.php',
                'config/services.yaml',
            ],
            'LegacyWorkerRunner' => [
                'src/Platform/Contract/LegacyWorkerRunner.php',
                'src/Platform/Infrastructure/Legacy/LegacyWorkerProcess.php',
                'src/Platform/Infrastructure/Legacy/LegacyInstallerClient.php',
                'src/Platform/Infrastructure/Legacy/LegacyOperationalVerificationClient.php',
                'src/Platform/Infrastructure/Legacy/OperationalVerificationProcess.php',
                'src/Platform/Infrastructure/Legacy/LegacyTemplateExchangeWorker.php',
                'src/Platform/Infrastructure/Legacy/LegacyRrdFileInventory.php',
                'src/Platform/Infrastructure/Legacy/WebLegacyWorkerProcess.php',
                'src/Alerting/Infrastructure/Legacy/LegacyNotificationDrain.php',
                'src/Collection/Infrastructure/Legacy/LegacyCollectorSynchronizer.php',
                'src/Graphing/Infrastructure/Legacy/LegacyBoostPartitionWriter.php',
                'src/Graphing/Infrastructure/Legacy/LegacyDataSourceTitleReapplier.php',
                'src/Graphing/Infrastructure/Legacy/LegacyDataQueryIndexReorderer.php',
                'src/Graphing/Infrastructure/Legacy/LegacyGraphRemover.php',
                'src/Graphing/Infrastructure/Legacy/LegacyGraphWriter.php',
                'src/Graphing/Infrastructure/Legacy/LegacyGraphTemplateAttacher.php',
                'src/Graphing/Infrastructure/Legacy/LegacyDataQueryAssociator.php',
                'src/Graphing/Infrastructure/Legacy/LegacyDataSourceCreator.php',
                'src/Graphing/Infrastructure/Legacy/LegacyDataSourceRepairer.php',
                'src/Graphing/Infrastructure/Legacy/LegacyPollerOutputDrain.php',
                'src/Graphing/Infrastructure/Legacy/LegacyPollerCacheRebuilder.php',
                'src/Graphing/Infrastructure/Legacy/LegacyRejectedSampleReplayer.php',
                'src/Graphing/Infrastructure/Legacy/LegacyGraphTitleReapplier.php',
                'src/Graphing/Infrastructure/Legacy/LegacySpikeRemover.php',
                'src/Graphing/Infrastructure/Legacy/LegacyTreeWriter.php',
                'src/Graphing/Infrastructure/Symfony/BoostRunHandler.php',
                'src/IdentityAccess/Infrastructure/Legacy/LegacyAccountProfileGateway.php',
                'src/IdentityAccess/Infrastructure/Legacy/LegacyItemPermissions.php',
                'src/IdentityAccess/Infrastructure/Legacy/LegacyUserAdminGateway.php',
                'src/IdentityAccess/Infrastructure/Legacy/LegacyUserCopier.php',
                'src/IdentityAccess/Infrastructure/Legacy/LegacyUserGroupGateway.php',
                'config/services.yaml',
            ],
            'LegacyInstallationUpgrade' => [
                'bin/legacy-audit-upgrade.php',
                'src/Platform/Infrastructure/Legacy/LegacyInstallationUpgrade.php',
                'config/services.yaml',
            ],
            'legacy-audit-upgrade' => [
                'src/Platform/Infrastructure/Legacy/LegacyInstallationUpgrade.php',
            ],
        ]);
    }

    /**
     * DBAL on the legacy session carries the legacy writer's privileges.
     * Symfony-native code keeps its ConnectionTarget connections, so only the
     * bridge itself may name it until a legacy wrapper is reviewed in here.
     */
    public function testOnlyTheLegacyBridgeRunsDbalOnTheLegacySession(): void
    {
        $this->assertOnlyTheseFilesName([
            'SharedPdoDriver' => [
                'src/Platform/Infrastructure/Legacy/Dbal/LegacyDatabaseConnection.php',
                'src/Platform/Infrastructure/Legacy/Dbal/SharedPdoDriver.php',
            ],
            'LegacyDatabaseConnection' => [
                'src/Platform/Infrastructure/Legacy/Dbal/LegacyDatabaseCall.php',
                'src/Platform/Infrastructure/Legacy/Dbal/LegacyDatabaseConnection.php',
                'src/Platform/Infrastructure/Legacy/LegacySettingsStorage.php',
            ],
            'LegacySettingsStorage' => [
                'lib/functions.php',
                'src/Platform/Infrastructure/Legacy/LegacySettingsStorage.php',
            ],
        ]);
    }

    /**
     * The settings adapters take a Connection and nothing else, so Symfony
     * code can later run them on a ConnectionTarget connection. Whatever the
     * legacy functions need besides the statement stays in
     * LegacySettingsStorage and lib/functions.php.
     */
    public function testTheSettingsAdaptersReachNoLegacyState(): void
    {
        $root = dirname(__DIR__, 2) . '/src/Platform/Infrastructure/Persistence/';
        foreach (['DbalConfigurationSettings.php', 'DbalUserSettings.php'] as $file) {
            $tokens = token_get_all((string) file_get_contents($root . $file));
            foreach ($tokens as $token) {
                if (!is_array($token)) {
                    continue;
                }
                [$kind, $value] = $token;
                self::assertNotContains($kind, [T_GLOBAL, T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE], $file);
                if ($kind === T_VARIABLE) {
                    self::assertNotContains($value, ['$_SESSION', '$_SERVER', '$GLOBALS'], $file);
                }
                if (in_array($kind, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                    self::assertDoesNotMatchRegularExpression('/(^|\\\\)(db_|cacti_|read_config_option|LegacyDatabase)/', $value, $file);
                }
            }
        }
    }

    /**
     * Fails unless each class's short name appears, as a whole word, in
     * exactly the listed files outside tests and dependencies.
     *
     * @param array<string, list<string>> $allowed
     */
    /**
     * RealmGrants only decides which menu entries to show. Keeping its users
     * to the menu stops it from becoming a route or write guard; those keep
     * their own realm checks.
     */
    public function testRealmGrantsStaysADisplayLookup(): void
    {
        $this->assertOnlyTheseFilesName([
            'RealmGrants' => [
                'src/IdentityAccess/Contract/RealmGrants.php',
                'src/IdentityAccess/Infrastructure/Legacy/LegacyAuthenticatedSession.php',
                'src/Navigation/Infrastructure/Legacy/LegacyConsoleMenu.php',
            ],
        ]);
    }

    private function assertOnlyTheseFilesName(array $allowed): void
    {
        $root = dirname(__DIR__, 2);
        $skipped = ['.git', 'node_modules', 'tests', 'var', 'vendor'];
        $directories = new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
            static fn(\SplFileInfo $file): bool => !$file->isDir() || !in_array($file->getFilename(), $skipped, true),
        );
        $found = array_fill_keys(array_keys($allowed), []);
        foreach (new \RecursiveIteratorIterator($directories) as $file) {
            if (!in_array($file->getExtension(), ['php', 'yaml', 'yml'], true)) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            foreach (array_keys($allowed) as $class) {
                // Whole word, so DbalTableConversion does not count as TableConversion.
                if (preg_match('/\\b' . $class . '\\b/', $source) === 1) {
                    $found[$class][] = substr($file->getPathname(), strlen($root) + 1);
                }
            }
        }
        foreach ($allowed as $class => $files) {
            sort($files);
            sort($found[$class]);
            self::assertSame($files, $found[$class], $class);
        }
    }

    public function testRrdWebContextReceivesRequestStateExplicitly(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/src/Graphing/Infrastructure/Legacy/LegacyRrdWebContext.php');
        self::assertIsString($source);
        foreach (token_get_all($source) as $token) {
            if (!is_array($token)) {
                continue;
            }
            self::assertNotSame(T_GLOBAL, $token[0]);
            if ($token[0] === T_VARIABLE) {
                self::assertNotContains($token[1], ['$GLOBALS', '$_GET', '$_POST', '$_REQUEST', '$_COOKIE', '$_SESSION', '$_SERVER', '$_FILES', '$_ENV']);
            }
        }
    }

    public function testPermissionFilterReceivesItsRowCatalogExplicitly(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/src/IdentityAccess/Infrastructure/Legacy/PermissionFilter.php');
        self::assertIsString($source);
        foreach (token_get_all($source) as $token) {
            if (!is_array($token)) {
                continue;
            }
            self::assertNotSame(T_GLOBAL, $token[0]);
            if ($token[0] === T_VARIABLE) {
                self::assertNotContains($token[1], ['$GLOBALS', '$_GET', '$_POST', '$_REQUEST', '$_SESSION', '$_COOKIE', '$_SERVER', '$_FILES', '$_ENV']);
            }
        }
    }

    public function testPermissionAssociationsReceiveSubmittedFieldsExplicitly(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/src/IdentityAccess/Infrastructure/Legacy/PermissionAssociations.php');
        self::assertIsString($source);
        foreach (token_get_all($source) as $token) {
            if (!is_array($token)) {
                continue;
            }
            self::assertNotSame(T_GLOBAL, $token[0]);
            if ($token[0] === T_VARIABLE) {
                self::assertNotContains($token[1], ['$GLOBALS', '$_GET', '$_POST', '$_REQUEST', '$_COOKIE', '$_SESSION', '$_SERVER', '$_FILES', '$_ENV']);
            }
        }
    }

    public function testSymfonyEntryPointsDoNotBootstrapLegacyApplication(): void
    {
        foreach (['app.php', 'public/index.php', 'sites.php', 'host.php'] as $file) {
            $source = file_get_contents(dirname(__DIR__, 2) . '/' . $file);
            self::assertStringNotContainsString('include/auth.php', $source);
            self::assertStringNotContainsString('include/global.php', $source);
        }
    }
}
