"""Reject stale, incomplete or malformed measurements before publishing Clover."""
import argparse
import copy
import json
from pathlib import Path
import shutil
import subprocess
import tempfile

ROOT = Path(__file__).resolve().parents[2]

# Independent baseline for native CLI sources already required by the PHP merger.
ADDITIONAL_REQUIRED_NATIVE_SOURCES = (
    'bin/worker-io.php',
    'cli/replay_rejected_samples.php',
    'bin/legacy-rejected-samples-replay.php',
    'src/Graphing/Application/Command/RejectedSampleReplay.php',
    'src/Graphing/Application/Command/ReplayRejectedSamples.php',
    'src/Graphing/Application/Port/RejectedSampleReplayResult.php',
    'src/Graphing/Infrastructure/Legacy/LegacyRejectedSampleReplayer.php',
    'src/Graphing/Infrastructure/Symfony/ReplayRejectedSamplesCommand.php',
    'src/Graphing/Infrastructure/Symfony/ReplayRejectedSamplesLegacyArguments.php',
    'cli/rebuild_poller_cache.php',
    'bin/legacy-poller-cache-rebuild.php',
    'src/Graphing/Application/Command/RebuildPollerCache.php',
    'src/Graphing/Infrastructure/Legacy/LegacyPollerCacheRebuilder.php',
    'src/Graphing/Infrastructure/Persistence/DbalPollerCacheSettings.php',
    'src/Graphing/Infrastructure/Symfony/RebuildPollerCacheCommand.php',
    'src/Graphing/Infrastructure/Symfony/RebuildPollerCacheLegacyArguments.php',
    'cli/poller_output_empty.php',
    'bin/legacy-poller-output-empty.php',
    'src/Graphing/Application/Command/PollerOutputEmptying.php',
    'src/Graphing/Infrastructure/Legacy/LegacyPollerOutputDrain.php',
    'src/Graphing/Infrastructure/Symfony/EmptyPollerOutputLegacyArguments.php',
    'src/Graphing/Application/Command/EmptyPollerOutput.php',
    'src/Graphing/Application/Port/PollerOutputDrainResult.php',
    'src/Graphing/Infrastructure/Symfony/EmptyPollerOutputCommand.php',
    'bin/legacy-data-query-associate.php',
    'bin/legacy-data-query-reorder.php',
    'bin/legacy-data-source-add.php',
    'bin/legacy-data-source-titles.php',
    'bin/legacy-graph-add.php',
    'bin/legacy-graph-remove.php',
    'bin/legacy-graph-template-attach.php',
    'bin/legacy-graph-titles.php',
    'bin/legacy-item-permission.php',
    'bin/legacy-tree-save.php',
    'bin/legacy-user-copy.php',
    'cli/add_data_query.php',
    'cli/add_datasource.php',
    'cli/add_graph_template.php',
    'cli/add_graphs.php',
    'cli/add_perms.php',
    'cli/add_tree.php',
    'cli/copy_user.php',
    'cli/poller_data_sources_reapply_names.php',
    'cli/poller_graphs_reapply_names.php',
    'cli/remove_broken_graphs.php',
    'cli/remove_graphs.php',
    'cli/reorder_data_query.php',
    'cli/repair_graphs.php',
    'src/Graphing/Application/Command/AddDataSource.php',
    'src/Graphing/Application/Command/AddGraphs.php',
    'src/Graphing/Application/Command/AddTree.php',
    'src/Graphing/Application/Command/AddTreeNode.php',
    'src/Graphing/Application/Command/AssociateDataQuery.php',
    'src/Graphing/Application/Command/AttachGraphTemplate.php',
    'src/Graphing/Application/Command/GraphCommandAccess.php',
    'src/Graphing/Application/Command/ListAttachmentChoices.php',
    'src/Graphing/Application/Command/ListDataQueryChoices.php',
    'src/Graphing/Application/Command/ListRemovalChoices.php',
    'src/Graphing/Application/Command/ListTreeChoices.php',
    'src/Graphing/Application/Command/ReapplyDataSourceTitles.php',
    'src/Graphing/Application/Command/ReapplyGraphTitles.php',
    'src/Graphing/Application/Command/RemoveBrokenGraphs.php',
    'src/Graphing/Application/Command/RemoveGraphs.php',
    'src/Graphing/Application/Command/ReorderDataQueries.php',
    'src/Graphing/Application/Command/RepairGraphItems.php',
    'src/Graphing/Domain/DataQuerySelection.php',
    'src/Graphing/Domain/GraphRemovalFilter.php',
    'src/Graphing/Domain/GraphSelection.php',
    'src/Graphing/Domain/ReindexMethod.php',
    'src/Graphing/Infrastructure/Legacy/LegacyDataQueryAssociator.php',
    'src/Graphing/Infrastructure/Legacy/LegacyDataQueryIndexReorderer.php',
    'src/Graphing/Infrastructure/Legacy/LegacyDataSourceCreator.php',
    'src/Graphing/Infrastructure/Legacy/LegacyDataSourceTitleReapplier.php',
    'src/Graphing/Infrastructure/Legacy/LegacyGraphRemover.php',
    'src/Graphing/Infrastructure/Legacy/LegacyGraphTemplateAttacher.php',
    'src/Graphing/Infrastructure/Legacy/LegacyGraphTitleReapplier.php',
    'src/Graphing/Infrastructure/Legacy/LegacyGraphWriter.php',
    'src/Graphing/Infrastructure/Legacy/LegacyTreeWriter.php',
    'src/Graphing/Infrastructure/Persistence/DbalBrokenGraphCatalog.php',
    'src/Graphing/Infrastructure/Persistence/DbalDataQueryAssociationCatalog.php',
    'src/Graphing/Infrastructure/Persistence/DbalDataQueryIndexCatalog.php',
    'src/Graphing/Infrastructure/Persistence/DbalDataSourceCreationCatalog.php',
    'src/Graphing/Infrastructure/Persistence/DbalDataSourceTitleCatalog.php',
    'src/Graphing/Infrastructure/Persistence/DbalGraphCreationCatalog.php',
    'src/Graphing/Infrastructure/Persistence/DbalGraphItemRepairs.php',
    'src/Graphing/Infrastructure/Persistence/DbalGraphRemovalCatalog.php',
    'src/Graphing/Infrastructure/Persistence/DbalGraphTemplateAssignmentCatalog.php',
    'src/Graphing/Infrastructure/Persistence/DbalGraphTitleCatalog.php',
    'src/Graphing/Infrastructure/Persistence/DbalTreeCatalog.php',
    'src/Graphing/Infrastructure/Symfony/AddDataSourceCommand.php',
    'src/Graphing/Infrastructure/Symfony/AddDataSourceLegacyArguments.php',
    'src/Graphing/Infrastructure/Symfony/AddGraphsCommand.php',
    'src/Graphing/Infrastructure/Symfony/AddGraphsLegacyArguments.php',
    'src/Graphing/Infrastructure/Symfony/AddTreeCommand.php',
    'src/Graphing/Infrastructure/Symfony/AddTreeLegacyArguments.php',
    'src/Graphing/Infrastructure/Symfony/AssociateDataQueryCommand.php',
    'src/Graphing/Infrastructure/Symfony/AssociateDataQueryLegacyArguments.php',
    'src/Graphing/Infrastructure/Symfony/AttachGraphTemplateCommand.php',
    'src/Graphing/Infrastructure/Symfony/AttachGraphTemplateLegacyArguments.php',
    'src/Graphing/Infrastructure/Symfony/ReapplyDataSourceTitlesCommand.php',
    'src/Graphing/Infrastructure/Symfony/ReapplyDataSourceTitlesLegacyArguments.php',
    'src/Graphing/Infrastructure/Symfony/ReapplyGraphTitlesCommand.php',
    'src/Graphing/Infrastructure/Symfony/ReapplyGraphTitlesLegacyArguments.php',
    'src/Graphing/Infrastructure/Symfony/RemoveBrokenGraphsCommand.php',
    'src/Graphing/Infrastructure/Symfony/RemoveBrokenGraphsLegacyArguments.php',
    'src/Graphing/Infrastructure/Symfony/RemoveGraphsCommand.php',
    'src/Graphing/Infrastructure/Symfony/RemoveGraphsLegacyArguments.php',
    'src/Graphing/Infrastructure/Symfony/ReorderDataQueriesCommand.php',
    'src/Graphing/Infrastructure/Symfony/ReorderDataQueriesLegacyArguments.php',
    'src/Graphing/Infrastructure/Symfony/RepairGraphItemsCommand.php',
    'src/Graphing/Infrastructure/Symfony/RepairGraphItemsLegacyArguments.php',
    'src/IdentityAccess/Application/Command/CopyUser.php',
    'src/IdentityAccess/Application/Command/GrantItemPermission.php',
    'src/IdentityAccess/Application/Command/ListPermissionTargets.php',
    'src/IdentityAccess/Application/Command/UserCommandAccess.php',
    'src/IdentityAccess/Domain/ItemPermissionRequest.php',
    'src/IdentityAccess/Infrastructure/Legacy/LegacyItemPermissions.php',
    'src/IdentityAccess/Infrastructure/Legacy/LegacyUserCopier.php',
    'src/IdentityAccess/Infrastructure/Persistence/DbalPermissionCatalog.php',
    'src/IdentityAccess/Infrastructure/Symfony/AddPermissionCommand.php',
    'src/IdentityAccess/Infrastructure/Symfony/AddPermsLegacyArguments.php',
    'src/IdentityAccess/Infrastructure/Symfony/CopyUserCommand.php',
    'src/IdentityAccess/Infrastructure/Symfony/CopyUserLegacyArguments.php',
    'src/IdentityAccess/Infrastructure/Symfony/ListPermissionsCommand.php',
)



def prepare_database_failure_reports(directory, scratch, source, mutation):
    """Retain separate real reports and corrupt only the selected observation."""
    if mutation not in ('unmeasured', 'stale'):
        raise ValueError('Unknown database measurement mutation')
    reports = [(path, json.loads(path.read_text()))
               for path in sorted((directory / 'raw').glob('coverage-*.json'))]
    names = {path.name for path, _ in reports}
    if any(path.name not in names or path.is_symlink() or not path.is_file()
           for path in (scratch / 'raw').iterdir()):
        raise RuntimeError('Unexpected scratch coverage reports')
    if not any(1 in (report['files'] or {}).get(source, {}).get('lines', {}).values()
               for _, report in reports):
        raise RuntimeError('Self-test requires real required-source measurements')
    for path, report in reports:
        destination = scratch / 'raw' / path.name
        shutil.copyfile(path, destination)
        observation = (report['files'] or {}).get(source)
        if observation is None:
            continue
        if mutation == 'unmeasured':
            observation['lines'] = {line: -1 for line in observation['lines']}
        else:
            observation['sha256'] = '0' * 64
        destination.write_text(json.dumps(report))


def buffered_wrapper_line():
    statement = r'$changed = (new \Kadupul\Inventory\Infrastructure\Legacy\PollerCacheBufferWrite($transactions))->write('
    matches = [number for number, line in enumerate((ROOT / 'lib/utility.php').read_text().splitlines(), 1)
               if line.strip() == statement]
    if len(matches) != 1:
        raise RuntimeError('Self-test requires a unique physical buffered-cache caller statement')
    return matches[0]


def prepare_wrapper_line_failure_reports(directory, scratch, anchor):
    """Remove only the real caller line from every copied physical report."""
    source = '/var/www/html/lib/utility.php'
    helper = '/var/www/html/src/Inventory/Infrastructure/Legacy/PollerCacheBufferWrite.php'
    actual_anchor = other_utility = actual_helper = False
    reports = sorted((directory / 'raw').glob('coverage-*.json'))
    if not reports:
        raise RuntimeError('Self-test requires real buffered-cache caller reports')
    for path in reports:
        if path.is_symlink() or not path.is_file():
            raise RuntimeError('Unexpected physical coverage report')
        report = json.loads(path.read_text())
        observation = (report['files'] or {}).get(source)
        actual_helper |= 1 in (report['files'] or {}).get(helper, {}).get('lines', {}).values()
        destination = scratch / 'raw' / path.name
        if observation is None:
            shutil.copyfile(path, destination)
            continue
        lines = observation['lines']
        actual_anchor |= lines.get(str(anchor)) == 1
        other_utility |= any(hit == 1 for line, hit in lines.items() if line != str(anchor))
        # All other identities, hashes, observations and helper hits stay intact.
        lines.pop(str(anchor), None)
        destination.write_text(json.dumps(report))
    if not actual_anchor or not other_utility or not actual_helper:
        raise RuntimeError('Self-test requires real caller, other utility and helper hits')


def additional_required_native_sources(root):
    """Keep the independent inventory compatible with older feature heads."""
    return [path for path in ADDITIONAL_REQUIRED_NATIVE_SOURCES if (root / path).is_file()]


def main():
    from cdef_legacy_page_scenarios import REQUIRED_CHECKS
    from cli_parity_scenarios import TREE_CHECKS

    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--php', default='php')
    parser.add_argument('--unit', type=Path, required=True)
    parser.add_argument('--files', type=Path, required=True)
    parser.add_argument('--database', type=Path, required=True)
    parser.add_argument('--offline', type=Path, required=True)
    args = parser.parse_args()
    for source in ('lib/session_data.php', 'lib/session_store.php', 'lib/session_metadata.php', 'include/session.php'):
        for mutation in ('omitted', 'unexecuted'):
            with tempfile.TemporaryDirectory(prefix='native-session-unit-negative-') as temporary:
                scratch = Path(temporary)
                unit = scratch / 'unit.php'
                subprocess.run([args.php, str(ROOT / 'tests/Symfony/native_session_coverage_mutate.php'),
                                str(args.unit.resolve()), str(unit), source, mutation], check=True,
                               capture_output=True, text=True, timeout=60)
                output = scratch / 'result.xml'
                output.write_text('previous report')
                result = subprocess.run([args.php, str(ROOT / 'tests/Symfony/merge_coverage.php'),
                                         str(unit), str(args.files.resolve()), str(args.database.resolve()),
                                         str(args.offline.resolve()), str(output)],
                                        capture_output=True, text=True, timeout=60)
                expected = 'Missing measured native session execution: ' + source
                if result.returncode == 0 or expected not in result.stdout + result.stderr:
                    raise RuntimeError(f'Native session {source}/{mutation}: unexpected merger result: {result.stdout} {result.stderr}')
                if output.read_text() != 'previous report':
                    raise RuntimeError('Missing native session execution replaced the previous report')
                print('PASS native-session-' + mutation + '-' + source, flush=True)
    manifest = json.loads((args.files / 'observations.json').read_text())
    measured = {'php': '8.2', 'files': {}}
    prefix = '/var/www/html/'
    required = [prefix + path for path in (
        'bin/legacy-console-home.php', 'index.php', 'login.php', 'lib/headers_secure.php',
        'bin/legacy-permission-denied.php', 'permission_denied.php',
        'bin/legacy-console-menu.php', 'bin/legacy-console-handoff.php',
        'src/Platform/Infrastructure/Legacy/ConsoleMenuRuntime.php',
        'src/Platform/Infrastructure/Legacy/LegacyPluginConsoleMenu.php',
        'src/Platform/Infrastructure/Legacy/PermissionDeniedRuntime.php',
        'src/Platform/Infrastructure/Symfony/Controller/PermissionDeniedController.php',
        'src/Platform/Infrastructure/Legacy/LegacyBrowserWorker.php',
        'src/Platform/Infrastructure/Legacy/LegacyBrowserWorkerRunner.php',
        'src/Platform/Infrastructure/Legacy/ConsoleExtensionRuntime.php',
        'src/Platform/Infrastructure/Legacy/ConsoleInstallation.php',
        'src/Platform/Infrastructure/Symfony/Controller/ConsoleHomeController.php',
        'src/Platform/Infrastructure/Symfony/Controller/HelpController.php',
        'links.php',
        'src/Navigation/Infrastructure/Legacy/LegacyLinkStore.php',
        'src/Navigation/Infrastructure/Symfony/Controller/LinkEditController.php',
        'src/DataInput/Infrastructure/Legacy/DataInputHandoff.php',
        'bin/legacy-data-input.php', 'bin/legacy-data-input-handoff.php', 'lib/data_input_worker.php', 'data_input.php', 'src/DataInput/Infrastructure/Symfony/Controller/DataInputController.php', 'bin/legacy-device-edit.php', 'src/IdentityAccess/Infrastructure/Legacy/SharedSession.php',
        'src/IdentityAccess/Infrastructure/Legacy/LegacyAboutAccess.php',
        'src/IdentityAccess/Infrastructure/Legacy/LegacyBrowserAuthentication.php',
        'src/IdentityAccess/Infrastructure/Legacy/BrowserAuthenticationSql.php',
        'src/IdentityAccess/Infrastructure/Legacy/NativeAuthenticationSession.php',
        'src/IdentityAccess/Infrastructure/Legacy/AuthenticationFileSessionHandler.php',
        'about.php', 'csp_report.php', 'src/Platform/Infrastructure/Symfony/Controller/AboutController.php',
        'src/Platform/Infrastructure/Symfony/Controller/LegacyAboutController.php',
        'src/IdentityAccess/Infrastructure/Legacy/LegacyPasswordHasher.php',
        'src/IdentityAccess/Application/Port/LocalCredentials.php',
        'src/IdentityAccess/Application/Command/VerifyLocalCredentials.php',
        'src/IdentityAccess/Infrastructure/Legacy/NativeLocalCredentials.php',
        'src/IdentityAccess/Application/Port/LocalLoginPolicy.php',
        'src/IdentityAccess/Application/Command/ApplyLocalLoginPolicy.php',
        'src/IdentityAccess/Infrastructure/Legacy/NativeLocalLoginPolicy.php',
        'src/IdentityAccess/Domain/PasswordComplexity.php',
        'src/IdentityAccess/Infrastructure/Legacy/NativePasswordComplexity.php',
        'src/IdentityAccess/Application/Port/AccountLockoutStatus.php',
        'src/IdentityAccess/Application/Query/IsAccountLocked.php',
        'src/IdentityAccess/Infrastructure/Legacy/NativeAccountLockoutStatus.php',
        'src/IdentityAccess/Infrastructure/Symfony/Security/NativeSessionAuthenticator.php',
        'src/IdentityAccess/Infrastructure/Symfony/Security/NativeSessionRoutes.php',
        'src/IdentityAccess/Infrastructure/Symfony/Security/RequestAuthenticationReset.php',
        'src/IdentityAccess/Infrastructure/Symfony/Security/SessionIdentity.php',
        'src/Platform/Infrastructure/Legacy/InstallationProductVersion.php',
        'vdef.php',
        'reports_admin.php', 'reports_user.php',
        'rrdcleaner.php', 'spikekill.php',
        'package_import.php', 'templates_export.php', 'templates_import.php',
        'data_source_profiles.php', 'lib/data_source_profile_integrity.php',
        'automation_devices.php', 'automation_graph_rules.php', 'automation_networks.php', 'bin/legacy-network-discover.php', 'bin/legacy-discovered-device-add.php', 'automation_snmp.php', 'automation_tree_rules.php', 'automation_templates.php', 'gprint_presets.php', 'graph_templates_inputs.php', 'clog.php', 'clog_user.php', 'help.php', 'link.php', 'auth_profile.php', 'data_sources.php', 'data_templates.php', 'graph_templates_items.php', 'graphs_new.php', 'user_admin.php', 'user_domains.php', 'user_group_admin.php', 'settings.php', 'pollers.php', 'managers.php', 'plugins.php', 'data_queries.php', 'bin/legacy-data-query-fields.php',
        'data_debug.php', 'bin/legacy-data-source-repair.php',
        'src/GraphDefinition/Infrastructure/Legacy/LegacyVdefEditor.php',
        'src/GraphDefinition/Infrastructure/Symfony/Controller/VdefItemController.php',
        'src/GraphDefinition/Infrastructure/Symfony/Controller/VdefActionController.php',
        'links.php', 'src/Navigation/Infrastructure/Legacy/LegacyLinkStore.php', 'src/Navigation/Infrastructure/Symfony/Controller/LinkEditController.php',
        'color.php',
        'src/Graphing/Domain/PaletteCsv.php',
        'src/Graphing/Domain/SelectedIds.php',
        'src/Graphing/Infrastructure/Legacy/LegacyPaletteColorStore.php',
        'src/Graphing/Infrastructure/Legacy/PaletteSql.php',
        'src/Graphing/Infrastructure/Legacy/LegacyPdoSql.php',
        'src/Graphing/Infrastructure/Legacy/LegacyPaletteColorAccess.php',
        'src/Graphing/Infrastructure/Legacy/LegacyPaletteColorPreferences.php',
        'src/Graphing/Infrastructure/Symfony/Controller/PaletteColorCsvController.php',
        'src/Graphing/Infrastructure/Symfony/Controller/PaletteColorEditController.php',
        'bin/legacy-device-edit.php', 'src/IdentityAccess/Infrastructure/Legacy/SharedSession.php',
        'src/Inventory/Infrastructure/Symfony/Controller/DeviceEditController.php',
        'src/Inventory/Infrastructure/Symfony/Controller/SiteListController.php',
        'src/Inventory/Infrastructure/Symfony/Controller/SiteEditController.php',
        'src/Inventory/Infrastructure/Legacy/LegacySiteEditor.php',
        'src/IdentityAccess/Infrastructure/Legacy/LegacyLocalePreference.php',
        'src/Inventory/Infrastructure/Symfony/Controller/SiteCreateController.php',
        'src/Inventory/Domain/DevicePolling.php',
        'src/Inventory/Domain/DeviceTemplateAssignment.php',
        'src/Inventory/Domain/DeviceCollectorAssignment.php',
        'src/Inventory/Infrastructure/Symfony/DeviceFormFailure.php',
        'src/Inventory/Infrastructure/Symfony/DeviceFormPage.php',
        'src/Inventory/Infrastructure/Symfony/DeviceAssignmentForm.php',
        'src/Inventory/Infrastructure/Legacy/DeviceAssignmentLock.php',
        'src/Inventory/Infrastructure/Legacy/DeviceAssignmentProcess.php',
        'src/Inventory/Application/Command/AssignDeviceTemplate.php',
        'src/Inventory/Application/Command/AssignDeviceCollector.php',
        'src/Inventory/Application/Query/PrepareDeviceTemplateAssignment.php',
        'src/Inventory/Application/Query/PrepareDeviceCollectorAssignment.php',
        'src/Inventory/Infrastructure/Legacy/LegacyDeviceTemplateAssignments.php',
        'src/Inventory/Infrastructure/Legacy/LegacyDeviceCollectorAssignments.php',
        'src/Inventory/Infrastructure/Legacy/DeviceWriteAuthorization.php',
        'src/Inventory/Infrastructure/Legacy/DeviceMutationSelection.php',
        'src/Inventory/Infrastructure/Legacy/DeviceCollectorReplication.php',
        'src/Inventory/Infrastructure/Symfony/Form/DeviceTemplateType.php',
        'src/Inventory/Infrastructure/Symfony/Form/DeviceCollectorType.php',
        'src/Inventory/Infrastructure/Symfony/Controller/DeviceTemplateController.php',
        'src/Inventory/Infrastructure/Symfony/Controller/DeviceCollectorController.php',
        'bin/legacy-device-template.php',
        'bin/legacy-device-collector.php', 'bin/legacy-assignment-bootstrap.php',
        'bin/legacy-device-state.php',
        'lib/api_device.php',
        'bin/legacy-device-remove.php',
        'src/Inventory/Domain/DeviceRemoval.php',
        'src/Inventory/Application/Command/RemoveDevices.php',
        'src/Inventory/Application/Query/PrepareDeviceRemoval.php',
        'src/Inventory/Infrastructure/Legacy/LegacyDeviceRemovals.php',
        'src/Inventory/Infrastructure/Legacy/DeviceRemovalSnapshot.php',
        'src/Inventory/Infrastructure/Legacy/DeviceRemovalDependencies.php',
        'src/Inventory/Infrastructure/Symfony/DeviceSelectionForm.php',
        'src/Inventory/Infrastructure/Legacy/DeviceRemovalDependencyReceipt.php',
        'src/Inventory/Infrastructure/Symfony/Form/DeviceRemovalType.php',
        'src/Inventory/Infrastructure/Symfony/Controller/DeviceRemovalController.php',
        'src/Inventory/Domain/DeviceState.php',
        'src/Inventory/Domain/DeviceSelection.php',
        'src/Inventory/Domain/SelectionIds.php',
        'src/Inventory/Application/Command/SetDevicesEnabled.php',
        'src/Inventory/Application/Query/PrepareDeviceStateChange.php',
        'src/Inventory/Infrastructure/Legacy/DeviceSelectionWorker.php',
        'src/Inventory/Infrastructure/Legacy/LegacyDeviceStates.php',
        'src/Inventory/Domain/DeviceBulkAssignment.php',
        'src/Inventory/Application/Command/AssignDevices.php',
        'src/Inventory/Application/Query/ListDeviceAssignmentTargets.php',
        'src/Inventory/Infrastructure/Legacy/DeviceBulkAssignmentWriter.php',
        'src/Inventory/Infrastructure/Legacy/DeviceCollectorTransfer.php',
        'src/Inventory/Infrastructure/Legacy/DeviceCollectorCleanup.php',
        'src/Inventory/Infrastructure/Legacy/ConfirmedRows.php',
        'src/Inventory/Infrastructure/Legacy/PollerCacheBufferWrite.php',
        'src/Platform/Infrastructure/Legacy/NativeReferenceWriteTransactionRunner.php',
        'src/Inventory/Infrastructure/Symfony/Form/DeviceBulkAssignmentType.php',
        'src/Inventory/Infrastructure/Symfony/Controller/DeviceBulkAssignmentController.php',
        'src/Inventory/Application/Command/ChangeDevicesSnmp.php',
        'src/Inventory/Infrastructure/Legacy/DeviceSnmpWriter.php',
        'src/Graphing/Infrastructure/Legacy/LegacyDeviceTreePlacement.php',
        'src/Reporting/Infrastructure/Legacy/LegacyDeviceReportPlacement.php',
        'host.php',
        'src/Automation/Infrastructure/Legacy/LegacyDeviceRules.php',
        'src/Inventory/Application/Command/ApplyDeviceRules.php',
        'src/Inventory/Application/Query/SuggestDeviceLocations.php',
        'src/Inventory/Infrastructure/Legacy/LegacyDeviceLocations.php',
        'src/Inventory/Infrastructure/Symfony/Controller/DeviceAutomationController.php',
        'src/Inventory/Infrastructure/Symfony/Controller/LegacyDevicesController.php',
        'bin/legacy-device-placement.php',
        'src/IdentityAccess/Infrastructure/Legacy/LegacyResourceAccess.php',
        'src/Inventory/Domain/DevicePlacement.php',
        'src/Inventory/Application/Command/PlaceDevices.php',
        'src/Inventory/Application/Query/ListDevicePlacementDestinations.php',
        'src/Inventory/Infrastructure/Legacy/LegacyDevicePlacements.php',
        'src/Inventory/Infrastructure/Symfony/Controller/DevicePlacementController.php',
        'src/Inventory/Infrastructure/Symfony/Form/DevicePlacementType.php',
        'bin/legacy-device-maintenance.php',
        'src/Inventory/Domain/DeviceMaintenanceRequest.php',
        'src/Inventory/Domain/DeviceMaintenanceState.php',
        'src/Inventory/Application/Command/MaintainDevice.php',
        'src/Inventory/Application/Query/PrepareDeviceMaintenance.php',
        'src/Inventory/Application/ReadModel/DeviceMaintenanceResult.php',
        'src/Inventory/Infrastructure/Legacy/LegacyDeviceMaintenance.php',
        'src/Inventory/Infrastructure/Legacy/DeviceMaintenanceRecords.php',
        'src/Inventory/Infrastructure/Legacy/DeviceMaintenanceExecutor.php',
        'src/Inventory/Infrastructure/Legacy/DeviceDiagnosticText.php',
        'src/Inventory/Infrastructure/Legacy/DeviceDiagnosticScope.php',
        'src/Inventory/Infrastructure/Symfony/Controller/DeviceMaintenanceController.php',
        'src/Inventory/Infrastructure/Symfony/Form/DeviceMaintenanceType.php',
        'bin/legacy-device-associations.php',
        'src/Inventory/Domain/DeviceAssociations.php',
        'src/Inventory/Domain/DeviceAssociationChange.php',
        'src/Inventory/Application/Command/ChangeDeviceAssociation.php',
        'src/Inventory/Application/Query/PrepareDeviceAssociations.php',
        'src/Inventory/Infrastructure/Legacy/LegacyDeviceAssociations.php',
        'src/Inventory/Infrastructure/Legacy/DeviceAssociationRecords.php',
        'src/Inventory/Infrastructure/Legacy/DeviceAssociationWriter.php',
        'src/Inventory/Infrastructure/Legacy/DeviceCollectorGuard.php',
        'src/Inventory/Infrastructure/Legacy/DeviceWorkerTimeout.php',
        'src/Inventory/Infrastructure/Symfony/Controller/DeviceAssociationController.php',
        'src/Inventory/Infrastructure/Symfony/Form/DeviceAssociationType.php',
        'src/Inventory/Domain/DeviceOptionsChange.php',
        'src/Inventory/Application/Command/ChangeDeviceOptions.php',
        'src/Inventory/Infrastructure/Legacy/DeviceOptionsWriter.php',
        'src/Inventory/Infrastructure/Symfony/Form/DeviceOptionsType.php',
        'src/Inventory/Application/Command/ClearDeviceStatistics.php',
        'src/Inventory/Application/Command/SynchronizeDeviceTemplates.php',
        'src/Inventory/Infrastructure/Legacy/DeviceStatisticsReset.php',
        'src/Inventory/Infrastructure/Symfony/Form/DeviceStateType.php',
        'src/Inventory/Infrastructure/Symfony/Controller/DeviceStateController.php',
        'src/Inventory/Domain/DeviceSnmpConfiguration.php',
        'src/Inventory/Domain/DeviceSnmpChange.php',
        'src/Inventory/Domain/DeviceBulkSnmpChange.php',
        'src/Inventory/Infrastructure/Symfony/Form/DeviceSnmpType.php',
        'src/Inventory/Infrastructure/Symfony/Form/DevicePollingType.php',
        'src/Inventory/Application/Query/ListAssignableSites.php',
        'src/Platform/Infrastructure/Doctrine/InstallationConnectionMiddleware.php',
        'src/Platform/Infrastructure/Doctrine/InstallationConnectionDriver.php',
        'src/Inventory/Infrastructure/Persistence/DoctrineSiteAssignmentCatalog.php',
        'src/Inventory/Application/Command/CreateSite.php',
        'src/Inventory/Domain/NewSite.php',
        'src/Inventory/Infrastructure/Legacy/LegacySiteCreator.php',
        'src/Platform/Infrastructure/Legacy/CollectorSiteDatabase.php',
        'sites.php',
        'lib/database.php',
        'src/Inventory/Infrastructure/Symfony/Controller/LegacySitesController.php',
        'src/Inventory/Infrastructure/Symfony/Controller/SiteActionController.php',
        'src/Inventory/Infrastructure/Legacy/LegacySiteLifecycle.php',
        'src/Inventory/Application/Command/DeleteSites.php',
        'src/Inventory/Application/Command/DuplicateSites.php',
        'src/Inventory/Application/Query/PrepareSiteAction.php',
        'src/Inventory/Domain/SiteSelection.php',
        'bin/legacy-device-create.php',
        'src/Inventory/Infrastructure/Symfony/Controller/DeviceCreateController.php',
        'src/Inventory/Application/Command/CreateDevice.php',
        'src/Inventory/Application/Query/PrepareDeviceCreation.php',
        'src/Inventory/Domain/NewDevice.php',
        'src/Inventory/Infrastructure/Persistence/DoctrineDeviceCreationCatalog.php',
        'src/Inventory/Infrastructure/Legacy/LegacyDeviceCreator.php',
        'src/Platform/Infrastructure/Symfony/LocaleSubscriber.php',
        'script_server.php',
        'cli/analyze_database.php',
        'src/Platform/Infrastructure/Symfony/Console/LegacyCli.php',
        'src/Platform/Infrastructure/Symfony/Console/LegacyArguments.php',
        'src/Platform/Infrastructure/Symfony/Console/AnalyzeDatabaseLegacyArguments.php',
        'src/Platform/Infrastructure/Symfony/Console/CliPresentation.php',
        'src/Platform/Infrastructure/Symfony/Console/AnalyzeDatabaseCommand.php',
        'src/Platform/Infrastructure/Symfony/Console/ResultRenderer.php',
        'src/Platform/Application/Command/AnalyzeDatabase.php',
        'src/IdentityAccess/Infrastructure/Cli/CliConsoleAccess.php',
        'src/Platform/Infrastructure/Persistence/DbalDatabaseMaintenance.php',
        'src/Platform/Infrastructure/Legacy/InstallationVersion.php',
        'src/Platform/Infrastructure/Legacy/LegacyOperatorLog.php',
        'cli/convert_tables.php',
        'src/Platform/Application/Command/ConvertTables.php',
        'src/Platform/Application/Command/MaintenanceRealm.php',
        'src/Platform/Application/Command/MaintenanceScope.php',
        'src/Platform/Application/Command/MaintenanceTarget.php',
        'src/Platform/Application/Command/SchemaChangeAudit.php',
        'src/Platform/Application/Command/TableConversionStep.php',
        'src/Platform/Application/Port/TableCatalog.php',
        'src/Platform/Application/Port/TableConversion.php',
        'src/Platform/Application/ReadModel/ConversionOutcome.php',
        'src/Platform/Application/ReadModel/ConversionReport.php',
        'src/Platform/Application/ReadModel/TableOutcome.php',
        'src/Platform/Application/ReadModel/TableResult.php',
        'src/Platform/Domain/Schema/ConversionFlag.php',
        'src/Platform/Domain/Schema/ConversionOptions.php',
        'src/Platform/Domain/Schema/ConversionProblem.php',
        'src/Platform/Domain/Schema/InvalidConversionOptions.php',
        'src/Platform/Domain/Schema/TableChange.php',
        'src/Platform/Domain/Schema/TableCharset.php',
        'src/Platform/Domain/Schema/TableSkip.php',
        'src/Platform/Domain/Schema/TableStatus.php',
        'src/Platform/Infrastructure/Legacy/InstallerTableConversion.php',
        'src/Platform/Infrastructure/Legacy/InstallerTableResult.php',
        'src/Platform/Infrastructure/Persistence/CactiSchemaFile.php',
        'src/Platform/Infrastructure/Persistence/DbalTableConversion.php',
        'src/Platform/Infrastructure/Persistence/MaintenanceConnections.php',
        'src/Platform/Infrastructure/Symfony/Console/ConvertTablesCommand.php',
        'src/Platform/Infrastructure/Symfony/Console/ConvertTablesInput.php',
        'src/Platform/Infrastructure/Symfony/Console/ConvertTablesLegacyArguments.php',
        'cli/fix_mediumint.php',
        'src/Platform/Application/Command/WidenIdColumns.php',
        'src/Platform/Application/Port/ColumnCatalog.php',
        'src/Platform/Application/Port/ColumnWidening.php',
        'src/Platform/Application/ReadModel/WideningEvent.php',
        'src/Platform/Application/ReadModel/WideningReport.php',
        'src/Platform/Domain/Schema/ColumnChange.php',
        'src/Platform/Domain/Schema/ColumnDefinition.php',
        'src/Platform/Domain/Schema/IdColumns.php',
        'src/Platform/Domain/Schema/IdColumnPlan.php',
        'src/Platform/Infrastructure/Persistence/DbalColumnWidening.php',
        'src/Platform/Infrastructure/Symfony/Console/WidenIdColumnsCommand.php',
        'src/Platform/Infrastructure/Symfony/Console/WidenIdColumnsInput.php',
        'src/Platform/Infrastructure/Symfony/Console/WidenIdColumnsLegacyArguments.php',
        'cli/audit_database.php',
        'bin/legacy-audit-upgrade.php',
        'src/Platform/Infrastructure/Legacy/LegacyUpgradePluginLifecycle.php',
        'src/Platform/Domain/Schema/AuditMode.php',
        'src/Platform/Domain/Schema/BaselineColumn.php',
        'src/Platform/Domain/Schema/BaselineIndex.php',
        'src/Platform/Domain/Schema/AuditBaseline.php',
        'src/Platform/Domain/Schema/InvalidAuditSchema.php',
        'src/Platform/Domain/Schema/AuditSchemaDump.php',
        'src/Platform/Domain/Schema/BaselineName.php',
        'src/Platform/Domain/Schema/LiveTable.php',
        'src/Platform/Domain/Schema/PluginSchemaChanges.php',
        'src/Platform/Domain/Schema/ColumnBase.php',
        'src/Platform/Domain/Schema/ColumnType.php',
        'src/Platform/Domain/Schema/ColumnExtra.php',
        'src/Platform/Domain/Schema/ColumnSpec.php',
        'src/Platform/Domain/Schema/IndexAlgorithm.php',
        'src/Platform/Domain/Schema/DefaultCharset.php',
        'src/Platform/Domain/Schema/AlterClause.php',
        'src/Platform/Domain/Schema/ModifyColumn.php',
        'src/Platform/Domain/Schema/AddColumn.php',
        'src/Platform/Domain/Schema/DropIndex.php',
        'src/Platform/Domain/Schema/RebuildIndex.php',
        'src/Platform/Domain/Schema/UnbuildableClause.php',
        'src/Platform/Domain/Schema/ColumnDrift.php',
        'src/Platform/Domain/Schema/IndexDrift.php',
        'src/Platform/Domain/Schema/AuditTableStatus.php',
        'src/Platform/Domain/Schema/TableAudit.php',
        'src/Platform/Domain/Schema/TableAlter.php',
        'src/Platform/Application/Port/AuditCatalog.php',
        'src/Platform/Application/Port/SchemaAudit.php',
        'src/Platform/Application/Port/AuditBaselineStore.php',
        'src/Platform/Application/Port/InstallationUpgrade.php',
        'src/Platform/Application/ReadModel/UpgradeOutput.php',
        'src/Platform/Application/ReadModel/AuditOutcome.php',
        'src/Platform/Application/ReadModel/BaselineOutcome.php',
        'src/Platform/Application/ReadModel/AlterResult.php',
        'src/Platform/Application/ReadModel/AuditReport.php',
        'src/Platform/Application/Command/AuditRun.php',
        'src/Platform/Application/Command/AuditDatabase.php',
        'src/Platform/Infrastructure/Persistence/DbalSchemaAudit.php',
        'src/Platform/Infrastructure/Persistence/DbalAuditBaselineStore.php',
        'src/Platform/Infrastructure/Symfony/Console/AuditDatabaseInput.php',
        'src/Platform/Infrastructure/Symfony/Console/AuditDatabaseLegacyArguments.php',
        'src/Platform/Infrastructure/Symfony/Console/AuditDatabaseCommand.php',
        'src/Platform/Infrastructure/Legacy/LegacyInstallationUpgrade.php',
        'src/Platform/Infrastructure/Legacy/LegacyWorkerProcess.php')]
    legacy_pages = ('graphs.php', 'cdef.php', 'color_templates.php', 'aggregate_graphs.php', 'lib/utility.php', 'lib/api_automation.php',
                    'include/top_header.php', 'include/top_header_common.php', 'include/top_graph_header.php', 'include/top_general_header.php')
    wrapper_line = buffered_wrapper_line()
    required += [prefix + path for path in legacy_pages]
    required += [prefix + path for path in additional_required_native_sources(ROOT)]
    for path in (args.files / 'raw').glob('coverage-*.json'):
        report = json.loads(path.read_text())
        for source in required:
            observation = (report['files'] or {}).get(source, {})
            lines = observation.get('lines', {})
            if (1 in lines.values() and
                    (source != prefix + 'lib/utility.php' or lines.get(str(wrapper_line)) == 1)):
                measured['files'][source] = report['files'][source]
    if set(measured['files']) != set(required):
        missing = sorted(set(required) - set(measured['files']))
        raise RuntimeError('Self-test requires real HTTP and worker measurements: ' + ', '.join(missing))
    data_input_checks = ['system page size fixture restores original absence and value', 'profile deletion confirmation page renders', 'unused profile is normally removable', 'collector retry builds real poller item from the saved command', 'offline collector yields explicit partial handoff without undoing local definition', 'whitelist update publishes the exact saved command and verifies it', 'worker independently rechecks feature grants before executing the handoff', 'French session authenticates through legacy login', 'French editor translates presentation without changing raw command definition', 'English field deletion confirmation uses a readable action label', 'French field deletion confirmation honors the authenticated preference']
    about_authentication_checks = ['About unprotected Basic headers cannot establish a web-server principal', 'About Basic identity is verified by Apache before PHP', 'About first Basic request restores native identity through the legacy forwarder', 'About Basic restoration resumes About without granting console realm 8', 'About restored Basic session refuses a revoked account', 'About first remembered request restores the native cookie identity', 'About remembered restoration resumes About without granting console realm 8', 'About remembered restoration consumes and rotates the exact native token', 'About consumed remembered token cannot be replayed', 'About replacement remembered token establishes a fresh native session', 'About restored remembered session refuses a disabled account']
    about_authentication_checks += ['About Basic transition publishes a native credential cookie', 'About remembered transition publishes protected session and replacement cookies']
    statistics_checks = ['statistics confirmation resets selected devices', 'statistics SQL rejection rolls back entire primary selection', 'remote statistics match the legacy reset', 'statistics reset invokes action 5 once with the complete selection', 'rejected statistics resets do not invoke action 5 callbacks', 'repeated statistics reset invokes action 5 once']
    state_probe_checks = ['bulk state observer records original production source identity',
                          'bulk state observer uses a separate fixture source outside production coverage',
                          'bulk state observer restores exact production bytes and removes owned fixtures']
    synchronization_checks = ['all-unassigned template synchronization invokes no mutation callbacks', 'all-unassigned template synchronization preserves the device-change marker', 'collector identity mismatch invokes no action 7 callback', 'collector identity mismatch rolls back the primary batch', 'deferred discovery failure does not publish a success audit record', 'deferred discovery failure reports uncertain completion', 'deferred discovery failure retains committed associations without a success callback', 'deferred synchronization discovery fixture registered', 'denied synchronization performs no writes or callbacks', 'each synchronized device receives only its own template associations', 'failed synchronization does not invoke the bulk action callback', 'failed synchronization does not publish a success audit record', 'missing template invokes no callbacks and preserves the marker', 'missing template preserves all primary associations', 'multiple templates do not leak associations across devices', 'multiple templates preserve per-device and complete-selection callback contracts', 'remote template synchronization preserves assigned template identity', 'slow synchronization discovery does not block a concurrent poller write', 'successful synchronization publishes exactly one success audit record', 'template synchronization GET does not add associations', 'template synchronization GET does not add data-query associations', 'template synchronization accepts an all-unassigned selection as a no-op', 'template synchronization adds required data-query associations', 'template synchronization adds required graph associations', 'template synchronization association failure cannot report success', 'template synchronization conceals inaccessible devices on GET and POST', 'template synchronization denied-realm fixture starts authorized', 'template synchronization discovery runs without an active primary transaction', 'template synchronization failure rolls back primary associations', 'template synchronization hook registered', 'template synchronization invokes action 7 once with complete selection', 'template synchronization invokes the template-change hook once per assigned device', 'template synchronization preserves the configured data-query reindex method', 'template synchronization refuses an actor without the device-management realm', 'template synchronization refuses unauthenticated POST requests', 'template synchronization refuses unauthenticated requests', 'template synchronization rejects a missing assigned template', 'template synchronization rejects altered collector template identity', 'template synchronization rejects offline collectors before writes', 'template synchronization rejects stale device revisions', 'template synchronization rejects unexpected fields', 'template synchronization removes unused graph associations', 'template synchronization repairs associations despite existing query cache', 'template synchronization requires CSRF token', 'template synchronization requires same-origin CSRF', 'template synchronization resolves the effective default reindex method', 'template synchronization retains associations used by existing graphs', 'template synchronization retains existing graphs', 'template synchronization retries safely after deferred discovery failure', 'template synchronization saves through Symfony', 'template synchronization skips unassigned devices', 'template synchronization supports a selection spanning different templates', 'template synchronization supports repeated synchronization', 'template synchronization worker independently refuses a revoked realm']
    option_checks = ['bulk options save through Symfony', 'bulk options failure rolls back entire primary batch', 'bulk options verifies remote values', 'bulk options changes selected fields and preserves unchecked values', 'bulk options invokes action 4 once for the complete selection', 'rejected bulk options do not invoke action 4', 'bulk options action hook registered', 'bulk options GET does not modify selected devices', 'bulk options requires an explicit field selection', 'bulk options requires same-origin CSRF', 'bulk options requires CSRF token', 'bulk options rejects assignment mass updates', 'bulk options validates selected polling values', 'bulk options rejects concurrent option edits', 'bulk option edits invalidate removal confirmations', 'stale options removal confirmation preserves selected devices', 'bulk options worker rejects enabled payload', 'bulk options worker rejects non-array changes', 'malformed options worker payloads preserve data and callbacks', 'bulk options rejects selected invalid ping choice', 'bulk options rejects selected invalid availability choice', 'bulk options rejects offline collectors before writes', 'bulk options write failure cannot report success', 'bulk options stored-value mismatch cannot report success', 'bulk options stored-value mismatch rolls back entire primary batch', 'bulk options stored-value mismatch does not invoke action 4', 'bulk options completion banner renders exactly once', 'bulk options unchanged values succeed on repeated submission', 'bulk options unchanged submissions preserve primary values', 'bulk options unchanged submissions preserve collector values', 'bulk options saves selected availability and ping choices', 'bulk options persists choices on primary', 'bulk options persists choices on collector', 'bulk options allows clearing location and ignores unchecked invalid values', 'bulk options ignores unchecked invalid choices']
    assignment_checks = ['bulk site assigns through Symfony', 'bulk template assigns through Symfony', 'bulk site failure rolls back whole primary selection', 'bulk template failure rolls back whole primary selection', 'bulk collector moves full selection to remote', 'bulk collector returns full selection to primary', 'bulk collector purges old remote copies']
    snmp_checks = ['bulk SNMP fixture has nonempty primary polling rows', 'bulk SNMP fixture has nonempty remote polling rows', 'bulk SNMP real data-source cache fixture initialized', 'bulk SNMP action hook registered', 'bulk SNMP never displays stored credentials', 'untouched bulk SNMP form leaves settings credentials and caches unchanged', 'bulk SNMP requires same-origin CSRF', 'bulk SNMP requires CSRF token', 'bulk SNMP rejects unrelated nested fields', 'bulk SNMP rejects concurrent protocol changes', 'bulk SNMP validates all stored credentials before writes', 'invalid stored credentials leave entire bulk selection unchanged', 'invalid stored credentials leave every collector and polling cache unchanged', 'bulk SNMP keeps each device credentials through Symfony', 'bulk SNMP invokes action 4 once for the complete selection', 'bulk SNMP failure hides submitted secrets', 'bulk SNMP failure rolls back entire primary selection', 'bulk SNMP later primary failure preserves collector credentials and caches', 'rejected bulk SNMP does not invoke action 4', 'bulk SNMP later cache failure rolls back primary and collector credentials', 'bulk SNMP cache rejection invokes no action callback', 'bulk SNMP replaces credentials through Symfony', 'bulk SNMP redirect displays its completion notice', 'bulk SNMP persists replacement credentials', 'bulk SNMP verifies remote credentials', 'bulk SNMP replacement reaches primary and collector polling rows', 'bulk SNMP applies validated version 3 credentials', 'bulk SNMP version 3 secrets reach primary and remote polling caches', 'untouched version 3 bulk form retains every secret and protocol', 'bulk SNMP rejects a later stored seven-byte passphrase without writes', 'bulk SNMP accepts stored eight-byte passphrases', 'bulk SNMP keeps distinct stored authentication secrets in polling rows', 'bulk SNMP rejects stored NUL credentials before every write', 'bulk SNMP permits leaving version 3', 'bulk version change preserves every unchecked credential and protocol', 'bulk SNMP disables protocol through Symfony', 'bulk SNMP success emits the actor and complete-selection audit line', 'bulk SNMP secrets stay out of database diagnostics', 'bulk SNMP preserves individual stored communities', 'bulk SNMP rebuilds polling rows with each devices credentials', 'bulk SNMP rejects oversized and NUL replacement credentials without writes', 'bulk SNMP disabling clears primary and remote reindex state']
    snmp_checks += ['bulk SNMP stored passphrase denial uses the actual actor French preference']
    snmp_checks += ['bulk SNMP rejects nontransactional primary cache participants before writes', 'bulk SNMP rejects nontransactional collector cache participants before writes']
    assignment_checks += ['device list exposes all bulk assignment routes', 'default mutation selection retains existing missing-site and disabled-poller behavior', 'bulk site invokes action 4 once for the complete selection', 'bulk template invokes action 4 once for the complete selection', 'rejected bulk site does not invoke action 4', 'rejected bulk template does not invoke action 4', 'bulk site displays its assignment completion notice', 'bulk template displays its assignment completion notice', 'bulk existing template repairs missing association', 'bulk existing template restores primary and collector association', 'bulk template assignment retains existing graphs and data', 'bulk template unassignment invokes the zero-template hook for each device', 'bulk template preserves site membership cache marker', 'bulk collector worker rejects disabled destination after GET', 'disabled bulk collector destination writes no ownership or copy', 'bulk collector return failure reports uncertain outcome', 'bulk collector return failure rolls back primary ownership and statistics', 'bulk collector rollback retains every previous polling copy', 'bulk collector transfers a full remote selection to another remote', 'bulk remote transfer confirms primary and destination ownership', 'bulk remote transfer preserves nonempty polling ownership', 'bulk remote transfer removes old copies after commit', 'bulk collector can return to its previous remote', 'bulk remote return cleans the second collector', 'bulk collector mid-batch failure reports uncertain outcome', 'bulk collector mid-batch failure rolls back primary host and cache ownership', 'bulk collector mid-batch failure rolls back poller statistics', 'rejected bulk collector does not invoke action 4', 'bulk collector failure retains documented first-device remote residue', 'bulk site worker rejects deleted destination after GET without writes', 'malformed bulk assignment command cannot write', 'bulk assignment worker rejects extra command keys before writes']
    assignment_checks += ['bulk site preserves preflight remote disabled state', 'bulk template preserves preflight remote disabled state', 'bulk site supports explicit unassignment', 'bulk template supports explicit unassignment']
    assignment_checks += ['bulk collector cleanup rejects changed ownership before purging', 'bulk collector cleanup failure cannot report success', 'bulk collector cleanup failure retains committed destination ownership', 'bulk collector cleanup failure leaves recoverable old copies', 'bulk collector recovers old residue by returning to remote']
    collector_cleanup_checks = ['collector cleanup failure retains committed primary ownership', 'collector cleanup failure retains committed primary polling ownership', 'collector cleanup failure leaves old collector residue', 'collector cleanup recovery restores the old collector before retrying', 'collector cleanup recovery removes old collector residue', 'collector cleanup failure retains committed primary ownership and polling rows', 'collector cleanup failure leaves a recoverable old host copy', 'collector cleanup failure emits no success audit', 'collector reassignment recovers old host and polling residue through confirmed moves']
    assignment_checks += ['collector cleanup failure persists old-owner retry receipt', 'collector same-target retry reports repeated cleanup failure', 'collector failed retry retains old copy and receipt', 'collector disabled pending owner refuses cleanup retry', 'collector unavailable cleanup retains retry receipt', 'collector successful same-target retry removes old dependent copies', 'collector successful cleanup acknowledges retry receipt', 'bulk collector cleanup failure persists complete retry inventory', 'bulk collector same-target retry reports repeated cleanup failure', 'bulk collector failed retry retains complete cleanup inventory', 'bulk collector same-target retry completes pending cleanup', 'bulk collector successful retry removes old polling copies', 'bulk collector successful cleanup acknowledges complete retry inventory']
    assignment_checks += ['collector verified cleanup publishes no redundant purge command', 'bulk collector verified cleanup publishes no redundant purge commands']
    assignment_checks += ['selected PDO runner preserves primary and collector identities and caller-owned work']
    assignment_checks += ['collector acknowledgement failure cannot report success after remote cleanup', 'collector failed acknowledgement retains receipt despite verified remote absence', 'bulk collector later acknowledgement failure cannot report success', 'bulk collector failed acknowledgement rolls back all receipts after remote absence']
    cutover_checks = ['legacy device POST is never replayed', 'legacy device GET links do not mutate state', 'legacy device entry rechecks revoked management realm', 'legacy location suggestions use authorized Inventory query', 'Inventory preserves template collector and exact location filters', 'existing device automation rules run through Symfony', 'device automation preserves action 6 once with full selection', 'device automation SQL failure cannot report success']
    placement_checks = ['tree legacy placement shares destination locks and rejects duplicates', 'report legacy placement shares destination locks and rejects duplicates', 'tree placement verifies final state after callbacks', 'report placement verifies final state after callbacks', 'tree placement saves through Symfony', 'report placement saves through Symfony', 'tree placement rolls back entire selection', 'report placement rolls back entire selection', 'tree placement preserves selected parent', 'report placement preserves display settings', 'tree placement does not duplicate existing devices', 'report placement does not duplicate existing devices']
    maintenance_checks = ['maintenance enables debug through Symfony', 'maintenance confirms remote debug setting', 'maintenance SQL rejection cannot report success', 'maintenance failure rolls back primary debug settings', 'maintenance refreshes polling cache through Symfony', 'maintenance connectivity probes the real SNMP fixture', 'collector ping returns sanitized diagnostics', 'collector runquery returns sanitized diagnostics', 'maintenance executes reload-query against the SNMP fixture', 'maintenance executes reindex against the SNMP fixture', 'maintenance executes query-diagnostics against the SNMP fixture', 'maintenance rejects stale device settings']
    graph_checks = ['graph association adds through Symfony', 'graph association invokes plugin hook once with exact payload', 'graph association automation creates a graph', 'graph association removes through Symfony', 'graph association failure rolls back primary writes', 'graph association verifies remote template', 'graph association removal retains existing graphs']
    query_checks = ['query association adds through Symfony', 'query association removes through Symfony', 'query association failure rolls back primary writes', 'query reindex method changes through Symfony', 'query reindex method is verified on collector', 'query removal retains existing graphs', 'query removal clears associations cache and reindex state']
    profile_checks = ['in-use profile heartbeat saves when the disabled step field is absent', 'selected template RRD heartbeat follows its profile', 'selected local-source RRD heartbeat follows its profile', 'unrelated template RRD heartbeat is unchanged', 'unrelated local-source RRD heartbeat is unchanged', 'unchanged structural fields permit an in-use heartbeat save', 'single forged structural field refuses the complete in-use save: x_files_factor', 'single forged structural field refuses the complete in-use save: consolidation_function_id[]', 'template-only profile propagates heartbeat without local data sources', 'unused profile consolidation-only save is independent of step submission', 'unused profile factor-only save retains interval and consolidation functions', 'new profile creation persists submitted structural fields', 'unused profile structural edits save normally', "malformed consolidation selection causes no partial writes: '2'", "malformed consolidation selection causes no partial writes: ['99']", "malformed consolidation selection causes no partial writes: ['1e0']", "malformed consolidation selection causes no partial writes: ['1', '2', '3', '4', '1']", 'template-only heartbeat save emits no existing-file tuning warning', 'non-templated local heartbeats update only for the selected profile', 'unchanged heartbeat retains existing metadata and emits no tuning warning', 'profile save rejects missing CSRF before persistence', 'template-only profile accepts every structural field', 'read-only refusal displays its error and records a failed audit event: x_files_factor', 'single forged structural field leaves propagated heartbeat unchanged: x_files_factor', 'read-only refusal displays its error and records a failed audit event: consolidation_function_id[]', 'single forged structural field leaves propagated heartbeat unchanged: consolidation_function_id[]']
    audit_baseline_failure_checks = [
        'audit report with the audit schema missing: frozen original records its historical success exit on baseline failure',
        'audit report with the audit schema missing: native command fails without claiming a clean audit',
        'audit report with the audit schema missing: refused native audit preserves all schema and baseline state',
        'audit report with an unparsable audit schema: frozen original records its historical success exit on baseline failure',
        'audit report with an unparsable audit schema: native command fails without claiming a clean audit',
        'audit report with an unparsable audit schema: refused native audit preserves all schema and baseline state',
        'audit report when table_columns cannot be created: frozen original records its historical success exit on baseline failure',
        'audit report when table_columns cannot be created: native command fails without claiming a clean audit',
        'audit report when table_columns cannot be created: refused native audit preserves all schema and baseline state',
    ]
    failures = {
        'profile-heartbeat-test-hash': 'Integration test source differs',
        'missing-profile-heartbeat-test-hash': 'Integration test source differs',
        **{f'missing-profile-heartbeat-check-{index}': 'Incomplete Symfony integration' for index in range(len(profile_checks))},
        'data-source-profile-test-hash': 'Integration test source differs',
        'about-authentication-test-hash': 'Integration test source differs',
        'link-collector-test-hash': 'Integration test source differs',
        'missing-data-source-profile-test-hash': 'Integration test source differs',
        'source-hash': 'Covered source differs',
        'test-hash': 'Integration test source differs',
        'data-input-test-hash': 'Integration test source differs',
        'data-input-review-test-hash': 'Integration test source differs',
        'palette-test-hash': 'Integration test source differs',
        'missing-palette-handoff-check': 'Incomplete Symfony integration',
        'missing-palette-concurrent-auth': 'Incomplete Symfony integration',
        'missing-palette-write-guards': 'Incomplete Symfony integration',
        'missing-palette-persistent-storage': 'Incomplete Symfony integration',
        'missing-palette-preference-guards': 'Incomplete Symfony integration',
        'missing-links-locale-restoration': 'Incomplete Symfony integration',
        'missing-palette-unicode-labels': 'Incomplete Symfony integration',
        'missing-palette-review-check-0': 'Incomplete Symfony integration',
        'missing-palette-review-check-1': 'Incomplete Symfony integration',
        'missing-palette-review-check-2': 'Incomplete Symfony integration',
        'missing-palette-review-check-3': 'Incomplete Symfony integration',
        'missing-palette-review-check-4': 'Incomplete Symfony integration',
        'missing-palette-review-check-5': 'Incomplete Symfony integration',
        'missing-palette-review-check-6': 'Incomplete Symfony integration',
        'missing-palette-review-check-7': 'Incomplete Symfony integration',
        'missing-palette-review-check-8': 'Incomplete Symfony integration',
        'palette-sql-probe-hash': 'Integration test source differs',

        'vdef-test-hash': 'Integration test source differs',
        'missing-vdef-persistent-storage': 'Incomplete Symfony integration',
        'vdef-probe-hash': 'Integration test source differs',
        'vdef-browser-probe-hash': 'Integration test source differs',
        'vdef-browser-handler-hash': 'Integration test source differs',
        'vdef-browser-receipt-helper-hash': 'Integration test source differs',
        'missing-vdef-selection-check-0': 'Incomplete Symfony integration',
        'missing-vdef-selection-check-1': 'Incomplete Symfony integration',
        'missing-vdef-selection-check-2': 'Incomplete Symfony integration',
        'missing-vdef-selection-check-3': 'Incomplete Symfony integration',
        'missing-vdef-selection-check-4': 'Incomplete Symfony integration',
        'missing-vdef-selection-check-5': 'Incomplete Symfony integration',
        'missing-vdef-selection-check-6': 'Incomplete Symfony integration',
        'missing-vdef-selection-check-7': 'Incomplete Symfony integration',
        'missing-vdef-selection-check-8': 'Incomplete Symfony integration',
        'missing-vdef-selection-check-9': 'Incomplete Symfony integration',
        'missing-vdef-selection-check-10': 'Incomplete Symfony integration',
        'missing-vdef-selection-check-11': 'Incomplete Symfony integration',
        'missing-vdef-selection-check-12': 'Incomplete Symfony integration',
        'missing-vdef-array-type-check': 'Incomplete Symfony integration',
        'missing-vdef-french-item-check': 'Incomplete Symfony integration',
        'missing-vdef-reference-check': 'Incomplete Symfony integration',
        'missing-vdef-browser-check': 'Incomplete Symfony integration',
        'missing-vdef-legacy-bound-check': 'Incomplete Symfony integration',
        'missing-vdef-engine-check': 'Incomplete Symfony integration',
        'missing-vdef-handoff': 'Incomplete Symfony integration',
        'details-test-hash': 'Integration test source differs',
        'sites-test-hash': 'Integration test source differs',
        'site-edit-test-hash': 'Integration test source differs',
        'missing-check': 'Incomplete Symfony integration',
        'missing-statistics-check-0': 'Incomplete Symfony integration',
        'missing-removal-callback-check': 'Incomplete Symfony integration',
        'missing-removal-shared-check': 'Incomplete Symfony integration',
        'missing-removal-rollback-check': 'Incomplete Symfony integration',
        'wrong-handler': 'Wrong integration suite',
        'missing-reports': 'Missing integration coverage',
        'invalid-hit': 'Invalid PCOV',
        'invalid-line': 'Invalid PCOV',
        'unmeasured-worker': 'Missing measured execution',
        'unmeasured-console-worker': 'Missing measured execution: bin/legacy-console-home.php',
        'missing-console-upgrade-check': 'Incomplete Symfony integration',
        'missing-console-chrome-default-check': 'Incomplete Symfony integration',
        'missing-console-chrome-nonce-check': 'Incomplete Symfony integration',
        'unmeasured-site-editor': 'Missing measured execution: src/Inventory/Infrastructure/Symfony/Controller/SiteEditController.php',
        'unmeasured-locale': 'Missing measured execution: src/Platform/Infrastructure/Symfony/LocaleSubscriber.php',
        'missing-site-creation-check': 'Incomplete Symfony integration',
        'site-create-test-hash': 'Integration test source differs',
        'site-lifecycle-test-hash': 'Integration test source differs',
        'missing-site-lifecycle-check': 'Incomplete Symfony integration checks',
        'unmeasured-SiteCreateController.php': 'Missing measured execution: src/Inventory/Infrastructure/Symfony/Controller/SiteCreateController.php',
        'unmeasured-CreateSite.php': 'Missing measured execution: src/Inventory/Application/Command/CreateSite.php',
        'unmeasured-NewSite.php': 'Missing measured execution: src/Inventory/Domain/NewSite.php',
        'unmeasured-LegacySiteCreator.php': 'Missing measured execution: src/Inventory/Infrastructure/Legacy/LegacySiteCreator.php',
        'missing-device-creation-check': 'Incomplete Symfony integration',
        'device-create-test-hash': 'Integration test source differs',
        'creation-plugin-test-hash': 'Integration test source differs',
        'device-compatibility-test-hash': 'Integration test source differs',
        'unmeasured-legacy-device-create.php': 'Missing measured execution: bin/legacy-device-create.php',
        'unmeasured-DeviceCreateController.php': 'Missing measured execution: src/Inventory/Infrastructure/Symfony/Controller/DeviceCreateController.php',
        'unmeasured-CreateDevice.php': 'Missing measured execution: src/Inventory/Application/Command/CreateDevice.php',
        'unmeasured-PrepareDeviceCreation.php': 'Missing measured execution: src/Inventory/Application/Query/PrepareDeviceCreation.php',
        'unmeasured-NewDevice.php': 'Missing measured execution: src/Inventory/Domain/NewDevice.php',
        'unmeasured-DoctrineDeviceCreationCatalog.php': 'Missing measured execution: src/Inventory/Infrastructure/Persistence/DoctrineDeviceCreationCatalog.php',
        'unmeasured-LegacyDeviceCreator.php': 'Missing measured execution: src/Inventory/Infrastructure/Legacy/LegacyDeviceCreator.php',
        'path-traversal': 'Invalid integration source path',
        'device_association_scenarios.py-test-hash': 'Integration test source differs',
        'device_legacy_scenarios.py-test-hash': 'Integration test source differs',
        'device_maintenance_scenarios.py-test-hash': 'Integration test source differs',
        'device_placement_scenarios.py-test-hash': 'Integration test source differs',
        'placement_lock_probe.php-test-hash': 'Integration test source differs',
        'collector-cleanup-test-hash': 'Integration test source differs',
        'script-server-test-hash': 'Integration test source differs',
        'missing-script-server-check': 'Incomplete Symfony integration checks',
        'cli-parity-test-hash': 'Integration test source differs',
        'cli-original-test-hash': 'Integration test source differs',
        'missing-cli-collector-main': 'Incomplete Symfony integration checks',
        'missing-cli-collector-local': 'Incomplete Symfony integration checks',
        'missing-cli-settings-restore': 'Incomplete Symfony integration checks',
        'missing-cli-parity-check': 'Incomplete Symfony integration checks',
        'cli-schema-test-hash': 'Integration test source differs',
        'cli-convert-original-test-hash': 'Integration test source differs',
        'missing-cli-schema-check': 'Incomplete Symfony integration checks',
        'missing-installer-conversion-check': 'Incomplete Symfony integration checks',
        'cli-widen-original-test-hash': 'Integration test source differs',
        'missing-widen-check': 'Incomplete Symfony integration checks',
        'cli-audit-test-hash': 'Integration test source differs',
        'cli-audit-original-test-hash': 'Integration test source differs',
        'cli-audit-native-test-hash': 'Integration test source differs',
        'missing-audit-check': 'Incomplete Symfony integration checks',
        'missing-retained-audit-check': 'Incomplete Symfony integration checks',
        'missing-audit-index-only-check': 'Incomplete Symfony integration checks',
        'missing-audit-extension-check': 'Incomplete Symfony integration checks',
        'missing-audit-noop-upgrade-check': 'Incomplete Symfony integration checks',
        'missing-audit-required-upgrade-check': 'Incomplete Symfony integration checks',
    }
    for index in range(len(audit_baseline_failure_checks)):
        failures['missing-audit-baseline-failure-check-' + str(index)] = 'Incomplete Symfony integration checks'
    for index in range(len(TREE_CHECKS)):
        failures['missing-tree-check-' + str(index)] = 'Incomplete Symfony integration checks'
    failures['missing-legacy-page-test-hash'] = 'Integration test source differs'
    failures['missing-selected-runner-check'] = 'Incomplete Symfony integration'
    from coverage_support import http_coverage_sources
    for source in http_coverage_sources(Path(__file__).resolve().parents[2]):
        failures['missing-runner-registration-' + source] = 'Integration test source differs'
        failures['stale-runner-registration-' + source] = 'Integration test source differs'
    for source in ['tests/Symfony/console_home_http.py', 'tests/Symfony/console_browser_probe.cjs', 'include/js/console-home.js', 'templates/platform/console_home_body.html.twig', 'tests/Symfony/permission_denied_scenarios.py', 'tests/Symfony/plugin_menu_scenarios.py']:
        failures['missing-console-source-hash-' + source] = 'Integration test source differs'
    failures['stale-legacy-page-test-hash'] = 'Integration test source differs'
    for index in range(len(REQUIRED_CHECKS)):
        failures['missing-legacy-page-check-' + str(index)] = 'Incomplete Symfony integration'
    for source in legacy_pages:
        failures['stale-legacy-page-source-' + source] = 'Covered source differs'
        failures['missing-legacy-page-source-' + source] = 'Missing measured execution'
    for index in range(len(synchronization_checks)):
        failures['missing-synchronization-check-' + str(index)] = 'Incomplete Symfony integration'
    for index in range(len(assignment_checks)):
        failures['missing-assignment-check-' + str(index)] = 'Incomplete Symfony integration'
    for index in range(len(collector_cleanup_checks)):
        failures['missing-collector-cleanup-check-' + str(index)] = 'Incomplete Symfony integration'
    for index in range(len(snmp_checks)):
        failures['missing-snmp-check-' + str(index)] = 'Incomplete Symfony integration'
    for index in range(len(collector_cleanup_checks)):
        failures['missing-collector-cleanup-check-' + str(index)] = 'Incomplete Symfony integration'
    for index in range(len(cutover_checks)):
        failures['missing-cutover-check-' + str(index)] = 'Incomplete Symfony integration'
    for index in range(len(placement_checks)):
        failures['missing-placement-check-' + str(index)] = 'Incomplete Symfony integration'
    for index in range(len(maintenance_checks)):
        failures['missing-maintenance-check-' + str(index)] = 'Incomplete Symfony integration'
    for index in range(len(graph_checks)):
        failures['missing-graph-check-' + str(index)] = 'Incomplete Symfony integration'
    for index in range(len(query_checks)):
        failures['missing-query-check-' + str(index)] = 'Incomplete Symfony integration'
    for index in range(len(option_checks)):
        failures['missing-option-check-' + str(index)] = 'Incomplete Symfony integration'
    for index in range(len(state_probe_checks)):
        failures['missing-state-probe-check-' + str(index)] = 'Incomplete Symfony integration'
    for index in range(3):
        failures['missing-palette-selection-check-' + str(index)] = 'Incomplete Symfony integration'
    for source in required:
        failures.setdefault('unmeasured-' + source.rsplit('/', 1)[-1], 'Missing measured execution')
    for source in ('tests/Symfony/cli_user_scenarios.py',
                   'tests/Fixtures/legacy-cli/copy_user.php',
                   'tests/Fixtures/legacy-cli/add_perms.php'):
        failures['missing-runner-registration-' + source] = 'Integration test source differs'
        failures['stale-runner-registration-' + source] = 'Integration test source differs'
    with tempfile.TemporaryDirectory(prefix='symfony-coverage-negative-') as directory:
        scratch = Path(directory)
        (scratch / 'raw').mkdir()
        raw = scratch / 'raw/coverage-probe.json'
        output = scratch / 'result.xml'
        for index in range(len(statistics_checks)):
            failures['missing-statistics-check-' + str(index)] = 'Incomplete Symfony integration'
        for index in range(len(data_input_checks)):
            failures['missing-data-input-check-' + str(index)] = 'Incomplete Symfony integration'
        for index in range(len(about_authentication_checks)):
            failures['missing-about-authentication-check-' + str(index)] = 'Incomplete Symfony integration'
        for case, expected in failures.items():
            data = copy.deepcopy(measured)
            evidence = copy.deepcopy(manifest)
            worker = data['files'][required[0]]
            if case == 'source-hash':
                worker['sha256'] = '0' * 64
            elif case == 'missing-selected-runner-check':
                evidence['checks'].remove('selected PDO runner preserves primary and collector identities and caller-owned work')
            elif case.startswith('missing-runner-registration-'):
                evidence['source_sha256'].pop(case.removeprefix('missing-runner-registration-'))
            elif case.startswith('stale-runner-registration-'):
                evidence['source_sha256'][case.removeprefix('stale-runner-registration-')] = '0' * 64
            elif case == 'data-source-profile-test-hash':
                evidence['source_sha256']['tests/Symfony/data_source_profile_scenarios.py'] = '0' * 64
            elif case == 'link-collector-test-hash':
                evidence['source_sha256']['tests/Symfony/link_collector_scenarios.py'] = '0' * 64
            elif case == 'about-authentication-test-hash':
                evidence['source_sha256']['tests/Symfony/about_authentication_scenarios.py'] = '0' * 64
            elif case.startswith('missing-about-authentication-check-'):
                missing = about_authentication_checks[int(case.rsplit('-', 1)[1])]
                evidence['checks'] = [check for check in evidence['checks'] if check != missing]
            elif case == 'missing-palette-handoff-check':
                evidence['checks'].remove('CSV exact name data handoff')
            elif case.startswith('missing-palette-review-check-'):
                required_palette_checks = ['silent palette SQL failures preserve rows and refuse false saves imports and dependency deletes', 'duplicate hex creation is a known validation failure after rollback', 'duplicate hex edit is a known validation failure after rollback', 'duplicate hex edit preserves the original name and hex', 'unnamed palette color has a visible edit link and accessible hex label', 'palette exports neutralize formulas and preserve exact versioned roundtrip names', 'unsupported or malformed palette literal marker rejects the whole import', 'ordinary legacy CSV import preserves its leading apostrophe literally', 'console-only palette account cannot parse or mutate any route']
                missing = required_palette_checks[int(case.removeprefix('missing-palette-review-check-'))]
                evidence['checks'] = [check for check in evidence['checks'] if check != missing]
            elif case.startswith('missing-palette-selection-check-'):
                checks = ['palette large pages keep all rows readable but enable at most 100 deletable choices', 'palette 100-color confirmation preserves every selected identity and revision', 'palette forged 101-color selection is refused before mutation']
                evidence['checks'].remove(checks[int(case.removeprefix('missing-palette-selection-check-'))])
            elif case == 'missing-palette-persistent-storage':
                evidence['checks'] = [check for check in evidence['checks'] if check != 'palette writes and preferences reject all InnoDB temporary shadows without changing persistent observer rows']
            elif case == 'missing-palette-write-guards':
                evidence['checks'].remove('palette writes refuse actual nontransactional tables, invalid collectors and caller transactions without losing prior work')
            elif case == 'missing-palette-unicode-labels':
                evidence['checks'] = [check for check in evidence['checks'] if check != 'palette Unicode invisible names use accessible hex labels while visible names and CSV bytes remain exact']
            elif case == 'missing-links-locale-restoration':
                evidence['checks'].remove('links French fixture restores exact original global and actor language settings')
            elif case == 'missing-palette-preference-guards':
                evidence['checks'].remove('palette preferences refuse actual nontransactional tables, invalid collectors and caller transactions while primary saves commit')
            elif case == 'missing-palette-concurrent-auth':
                evidence['checks'].remove('two palette actors authorize concurrently while policy, account and realm revokers wait and later denials take effect')
            elif case == 'missing-legacy-page-test-hash':
                evidence['source_sha256'].pop('tests/Symfony/cdef_legacy_page_scenarios.py')
            elif case == 'stale-legacy-page-test-hash':
                evidence['source_sha256']['tests/Symfony/cdef_legacy_page_scenarios.py'] = '0' * 64
            elif case.startswith('missing-legacy-page-check-'):
                omitted = REQUIRED_CHECKS[int(case.rsplit('-', 1)[1])]
                evidence['checks'] = [check for check in evidence['checks'] if check != omitted]
            elif case.startswith('stale-legacy-page-source-'):
                source = prefix + case.removeprefix('stale-legacy-page-source-')
                data['files'][source]['sha256'] = '0' * 64
            elif case.startswith('missing-legacy-page-source-'):
                data['files'].pop(prefix + case.removeprefix('missing-legacy-page-source-'))
            elif case == 'palette-sql-probe-hash':
                evidence['source_sha256']['tests/Symfony/palette_sql_failure_probe.php'] = '0' * 64
            elif case == 'palette-test-hash':
                evidence['source_sha256']['tests/Symfony/palette_color_scenarios.py'] = '0' * 64
            elif case == 'profile-heartbeat-test-hash':
                evidence['source_sha256']['tests/Symfony/data_source_profile_heartbeat_scenarios.py'] = '0' * 64
            elif case == 'missing-profile-heartbeat-test-hash':
                evidence['source_sha256'].pop('tests/Symfony/data_source_profile_heartbeat_scenarios.py')
            elif case.startswith('missing-profile-heartbeat-check-'):
                evidence['checks'].remove(profile_checks[int(case.rsplit('-', 1)[1])])
            elif case == 'missing-data-source-profile-test-hash':
                evidence['source_sha256'].pop('tests/Symfony/data_source_profile_scenarios.py')
            elif case.startswith('missing-console-source-hash-'):
                evidence['source_sha256'].pop(case.removeprefix('missing-console-source-hash-'))
            elif case == 'vdef-probe-hash':
                evidence['source_sha256']['tests/Symfony/vdef_transaction_probe.php'] = '0' * 64
            elif case == 'vdef-browser-probe-hash':
                evidence['source_sha256']['tests/Symfony/vdef_browser_probe.cjs'] = '0' * 64
            elif case == 'vdef-browser-receipt-helper-hash':
                evidence['source_sha256']['tests/e2e/browser-coverage.js'] = '0' * 64
            elif case == 'vdef-browser-handler-hash':
                evidence['source_sha256']['public/js/vdef-item.js'] = '0' * 64
            elif case.startswith('missing-vdef-selection-check-'):
                checks = ['VDEF malformed list arrays return controlled 400 before catalog reads: filter', 'VDEF malformed list arrays return controlled 400 before catalog reads: sort', 'VDEF malformed list arrays return controlled 400 before catalog reads: direction', 'VDEF malformed list arrays return controlled 400 before catalog reads: has_graphs', 'VDEF own legacy reference deletes through CSRF form: 0', 'VDEF own legacy reference deletes through CSRF form: 1', 'VDEF own legacy reference deletes through CSRF form: 2', 'VDEF own legacy reference deletes through CSRF form: 3', 'VDEF own legacy reference deletes through CSRF form: 4', 'VDEF own legacy reference deletes through CSRF form: 5', 'VDEF own legacy reference deletes through CSRF form: 6', 'VDEF own legacy reference deletes through CSRF form: 7', 'VDEF whole selected reference set deletes through CSRF form']
                evidence['checks'].remove(checks[int(case.rsplit('-', 1)[1])])
            elif case.startswith('missing-vdef-') and case in ['missing-vdef-array-type-check', 'missing-vdef-french-item-check', 'missing-vdef-reference-check', 'missing-vdef-browser-check', 'missing-vdef-legacy-bound-check']:
                omitted = {'missing-vdef-array-type-check': 'VDEF array type query returns controlled 400 without mutation',
                           'missing-vdef-french-item-check': 'VDEF unknown item deletion uses French catalog label',
                           'missing-vdef-reference-check': 'VDEF nested reference refuses function overwrite',
                           'missing-vdef-browser-check': 'VDEF browser type change and save pass under CSP',
                           'missing-vdef-legacy-bound-check': 'VDEF oversized legacy parent ID falls back'}[case]
                evidence['checks'].remove(omitted)
            elif case == 'missing-vdef-engine-check':
                evidence['checks'].remove('VDEF nontransactional table refused: vdef')
            elif case == 'missing-vdef-persistent-storage':
                evidence['checks'] = [check for check in evidence['checks'] if check != 'VDEF writes reject every InnoDB temporary participant and preserve persistent observer rows']
            elif case == 'vdef-test-hash':
                evidence['source_sha256']['tests/Symfony/vdef_scenarios.py'] = '0' * 64
            elif case == 'missing-vdef-handoff':
                evidence['checks'].remove('VDEF duplicate preserves all item rows')
            elif case == 'test-hash':
                evidence['source_sha256']['tests/Symfony/session_bridge.py'] = '0' * 64
            elif case == 'data-input-test-hash':
                evidence['source_sha256']['tests/Symfony/data_input_scenarios.py'] = '0' * 64
            elif case == 'data-input-review-test-hash':
                evidence['source_sha256']['tests/Symfony/data_input_review_http.py'] = '0' * 64
            elif case == 'data-source-profile-test-hash':
                evidence['source_sha256']['tests/Symfony/data_source_profile_scenarios.py'] = '0' * 64
            elif case.startswith('missing-data-input-check-'):
                omitted = data_input_checks[int(case.rsplit('-', 1)[1])]
                evidence['checks'] = [check for check in evidence['checks'] if check != omitted]
            elif case == 'details-test-hash':
                evidence['source_sha256']['tests/Symfony/details_scenarios.py'] = '0' * 64
            elif case == 'sites-test-hash':
                evidence['source_sha256']['tests/Symfony/site_catalog_scenarios.py'] = '0' * 64
            elif case == 'site-edit-test-hash':
                evidence['source_sha256']['tests/Symfony/site_edit_scenarios.py'] = '0' * 64
            elif case == 'site-create-test-hash':
                evidence['source_sha256']['tests/Symfony/site_create_scenarios.py'] = '0' * 64
            elif case == 'site-lifecycle-test-hash':
                evidence['source_sha256']['tests/Symfony/site_lifecycle_scenarios.py'] = '0' * 64
            elif case == 'missing-site-lifecycle-check':
                evidence['checks'].remove('bulk site deletion succeeds atomically')
            elif case == 'missing-site-creation-check':
                evidence['checks'].remove('site creation persists name')
            elif case.startswith('unmeasured-') and case.removeprefix('unmeasured-').endswith('.php'):
                source = next(path for path in required if path.endswith('/' + case.removeprefix('unmeasured-')))
                data['files'][source]['lines'] = {line: -1 for line in data['files'][source]['lines']}
            elif case == 'device-create-test-hash':
                evidence['source_sha256']['tests/Symfony/device_create_scenarios.py'] = '0' * 64
            elif case == 'device-compatibility-test-hash':
                evidence['source_sha256']['tests/Symfony/device_creation_review_scenarios.py'] = '0' * 64
            elif case == 'creation-plugin-test-hash':
                evidence['source_sha256']['tests/Fixtures/plugins/compatibility_test/setup.php'] = '0' * 64
            elif case == 'device_association_scenarios.py-test-hash':
                evidence['source_sha256']['tests/Symfony/device_association_scenarios.py'] = '0' * 64
            elif case == 'device_legacy_scenarios.py-test-hash':
                evidence['source_sha256']['tests/Symfony/device_legacy_scenarios.py'] = '0' * 64
            elif case == 'device_maintenance_scenarios.py-test-hash':
                evidence['source_sha256']['tests/Symfony/device_maintenance_scenarios.py'] = '0' * 64
            elif case == 'device_placement_scenarios.py-test-hash':
                evidence['source_sha256']['tests/Symfony/device_placement_scenarios.py'] = '0' * 64
            elif case == 'placement_lock_probe.php-test-hash':
                evidence['source_sha256']['tests/Symfony/placement_lock_probe.php'] = '0' * 64
            elif case == 'collector-cleanup-test-hash':
                evidence['source_sha256']['tests/Symfony/device_collector_scenarios.py'] = '0' * 64
            elif case == 'script-server-test-hash':
                evidence['source_sha256']['tests/Symfony/script_server_scenarios.py'] = '0' * 64
            elif case == 'missing-script-server-check':
                evidence['checks'].remove('script server refuses includes outside the scripts directory')
            elif case == 'cli-parity-test-hash':
                evidence['source_sha256']['tests/Symfony/cli_parity_scenarios.py'] = '0' * 64
            elif case == 'cli-original-test-hash':
                evidence['source_sha256']['tests/Fixtures/legacy-cli/analyze_database.php'] = '0' * 64
            elif case == 'missing-cli-collector-main':
                evidence['checks'].remove('analyze collector selects the Main database')
            elif case == 'missing-cli-collector-local':
                evidence['checks'].remove('analyze collector selects the Local database')
            elif case == 'missing-cli-settings-restore':
                evidence['checks'].remove('CLI settings restore backslashes and control characters byte for byte')
            elif case == 'missing-cli-parity-check':
                evidence['checks'].remove('analyze: shim analyzes every table through the kernel container')
            elif case == 'cli-schema-test-hash':
                evidence['source_sha256']['tests/Symfony/cli_schema_scenarios.py'] = '0' * 64
            elif case == 'cli-convert-original-test-hash':
                evidence['source_sha256']['tests/Fixtures/legacy-cli/convert_tables.php'] = '0' * 64
            elif case == 'missing-cli-schema-check':
                evidence['checks'].remove('convert tables refuses an operator without the Installation/Upgrades realm')
            elif case == 'missing-installer-conversion-check':
                evidence['checks'].remove('installer converts a queued MyISAM table to InnoDB and utf8mb4 in-process')
            elif case == 'cli-widen-original-test-hash':
                evidence['source_sha256']['tests/Fixtures/legacy-cli/fix_mediumint.php'] = '0' * 64
            elif case == 'missing-widen-check':
                evidence['checks'].remove('widen refuses an operator without the Installation/Upgrades realm')
            elif case == 'cli-audit-test-hash':
                evidence['source_sha256']['tests/Symfony/cli_audit_scenarios.py'] = '0' * 64
            elif case == 'cli-audit-original-test-hash':
                evidence['source_sha256']['tests/Fixtures/legacy-cli/audit_database.php'] = '0' * 64
            elif case == 'cli-audit-native-test-hash':
                evidence['source_sha256']['tests/Fixtures/native-cli/audit_database.php'] = '0' * 64
            elif case.startswith('missing-tree-check-'):
                evidence['checks'].remove(TREE_CHECKS[int(case.rsplit('-', 1)[1])])
            elif case.startswith('missing-audit-baseline-failure-check-'):
                evidence['checks'].remove(audit_baseline_failure_checks[int(case.rsplit('-', 1)[1])])
            elif case == 'missing-audit-check':
                evidence['checks'].remove('audit refuses an operator without the Installation/Upgrades realm')
            elif case == 'missing-audit-noop-upgrade-check':
                evidence['checks'].remove('audit upgrade traverses the registered no-op 1.2.32 without a schema script')
            elif case == 'missing-audit-required-upgrade-check':
                evidence['checks'].remove('audit upgrade still refuses a missing required migration without publishing its final version')
            elif case == 'missing-audit-extension-check':
                evidence['checks'].remove('audit --load records the collation extension with its actual catalog attributes')
            elif case == 'missing-audit-index-only-check':
                evidence['checks'].remove('audit repair with a failing alter: the recorded path column matches every baseline attribute before index drift')
            elif case == 'missing-retained-audit-check':
                evidence['checks'].remove('retained audit compatibility report executes successfully')
            elif case == 'missing-device-creation-check':
                evidence['checks'].remove('legacy template graph associations are preserved')
            elif case.startswith('missing-statistics-check-'):
                missing = statistics_checks[int(case.rsplit('-', 1)[1])]
                evidence['checks'] = [check for check in evidence['checks'] if check != missing]
            elif case.startswith('missing-collector-cleanup-check-'):
                missing = collector_cleanup_checks[int(case.rsplit('-', 1)[1])]
                evidence['checks'] = [check for check in evidence['checks'] if check != missing]
            elif case.startswith('missing-synchronization-check-'):
                missing = synchronization_checks[int(case.rsplit('-', 1)[1])]
                evidence['checks'] = [check for check in evidence['checks'] if check != missing]
            elif case.startswith('missing-assignment-check-'):
                missing = assignment_checks[int(case.rsplit('-', 1)[1])]
                evidence['checks'] = [check for check in evidence['checks'] if check != missing]
            elif case.startswith('missing-snmp-check-'):
                missing = snmp_checks[int(case.rsplit('-', 1)[1])]
                evidence['checks'] = [check for check in evidence['checks'] if check != missing]
            elif case.startswith('missing-collector-cleanup-check-'):
                omitted = collector_cleanup_checks[int(case.rsplit('-', 1)[1])]
                evidence['checks'] = [check for check in evidence['checks'] if check != omitted]
            elif case.startswith('missing-cutover-check-'):
                missing = cutover_checks[int(case.rsplit('-', 1)[1])]
                evidence['checks'] = [check for check in evidence['checks'] if check != missing]
            elif case.startswith('missing-placement-check-'):
                missing = placement_checks[int(case.rsplit('-', 1)[1])]
                evidence['checks'] = [check for check in evidence['checks'] if check != missing]
            elif case.startswith('missing-maintenance-check-'):
                missing = maintenance_checks[int(case.rsplit('-', 1)[1])]
                evidence['checks'] = [check for check in evidence['checks'] if check != missing]
            elif case.startswith('missing-graph-check-'):
                missing = graph_checks[int(case.rsplit('-', 1)[1])]
                evidence['checks'] = [check for check in evidence['checks'] if check != missing]
            elif case.startswith('missing-query-check-'):
                missing = query_checks[int(case.rsplit('-', 1)[1])]
                evidence['checks'] = [check for check in evidence['checks'] if check != missing]
            elif case.startswith('missing-option-check-'):
                missing = option_checks[int(case.rsplit('-', 1)[1])]
                evidence['checks'] = [check for check in evidence['checks'] if check != missing]
            elif case.startswith('missing-state-probe-check-'):
                missing = state_probe_checks[int(case.rsplit('-', 1)[1])]
                evidence['checks'] = [check for check in evidence['checks'] if check != missing]
            elif case == 'missing-removal-callback-check':
                evidence['checks'] = [check for check in evidence['checks'] if check != 'rejected removal emits no bulk action callback']
            elif case in ['missing-removal-shared-check', 'missing-removal-rollback-check']:
                omitted = 'remote removal rejects outside graph references before cleanup' if case == 'missing-removal-shared-check' else 'remote removal failure rolls back dependent cleanup'
                evidence['checks'] = [check for check in evidence['checks'] if check != omitted]
            elif case == 'missing-check':
                evidence['checks'] = []
            elif case == 'wrong-handler':
                evidence['session_handler'] = 'database'
            elif case == 'invalid-hit':
                worker['lines'][next(iter(worker['lines']))] = 2
            elif case == 'invalid-line':
                worker['lines']['0'] = 1
            elif case == 'unmeasured-console-worker':
                console = data['files'][prefix + 'bin/legacy-console-home.php']
                console['lines'] = {line: -1 for line in console['lines']}
            elif case == 'missing-console-upgrade-check':
                evidence['checks'].remove('console schema mismatch preserves the native installer redirect before worker startup')
            elif case in ('missing-console-chrome-default-check', 'missing-console-chrome-nonce-check'):
                mode = 'default' if case == 'missing-console-chrome-default-check' else 'nonce'
                evidence['checks'].remove('console retains native graph tabs and account controls under ' + mode + ' CSP')
            elif case == 'unmeasured-worker':
                worker['lines'] = {line: -1 for line in worker['lines']}
            elif case == 'unmeasured-site-editor':
                editor = data['files'][prefix + 'src/Inventory/Infrastructure/Symfony/Controller/SiteEditController.php']
                editor['lines'] = {line: -1 for line in editor['lines']}
            elif case == 'unmeasured-locale':
                locale = data['files'][prefix + 'src/Platform/Infrastructure/Symfony/LocaleSubscriber.php']
                locale['lines'] = {line: -1 for line in locale['lines']}
            elif case == 'path-traversal':
                data['files'][prefix + 'src/../bin/legacy-device-edit.php'] = data['files'].pop(required[0])
            raw.write_text(json.dumps(data))
            if case == 'missing-reports':
                raw.unlink()
            (scratch / 'observations.json').write_text(json.dumps(evidence))
            output.write_text('previous report')
            result = subprocess.run([args.php, str(ROOT / 'tests/Symfony/merge_coverage.php'),
                                     str(args.unit.resolve()), str(scratch),
                                     str(args.database.resolve()), str(args.offline.resolve()), str(output)],
                                    capture_output=True, text=True, timeout=60)
            if result.returncode == 0 or expected not in result.stdout + result.stderr:
                raise RuntimeError(f'{case}: unexpected merge result: {result.stdout} {result.stderr}')
            if output.read_text() != 'previous report':
                raise RuntimeError(f'{case}: invalid measurements replaced the previous report')
            print('PASS ' + case, flush=True)

    database_manifest = json.loads((args.database / 'observations.json').read_text())
    database_paths = [prefix + 'src/IdentityAccess/Infrastructure/Legacy/' + name + '.php'
                      for name in ('AuthenticationDatabaseSessionHandler', 'ReadOnlyDatabaseSessionHandler')]
    database_paths.append(prefix + 'include/session.php')
    with tempfile.TemporaryDirectory(prefix='symfony-database-authentication-negative-') as directory:
        scratch = Path(directory)
        (scratch / 'raw').mkdir()
        output = scratch / 'result.xml'
        (scratch / 'observations.json').write_text(json.dumps(database_manifest))
        for source in database_paths:
            for mutation in ('unmeasured', 'stale'):
                prepare_database_failure_reports(args.database, scratch, source, mutation)
                if mutation == 'unmeasured':
                    expected = 'Missing measured execution: ' + source.removeprefix(prefix)
                else:
                    expected = 'Covered source differs'
                output.write_text('previous report')
                result = subprocess.run([args.php, str(ROOT / 'tests/Symfony/merge_coverage.php'),
                                         str(args.unit.resolve()), str(args.files.resolve()),
                                         str(scratch), str(args.offline.resolve()), str(output)],
                                        capture_output=True, text=True, timeout=60)
                if result.returncode == 0 or expected not in result.stdout + result.stderr:
                    raise RuntimeError(f'{mutation} {source}: unexpected merge result: {result.stdout} {result.stderr}')
                if output.read_text() != 'previous report':
                    raise RuntimeError('Invalid database measurements replaced the previous report')
                print('PASS database-' + mutation + '-' + source.rsplit('/', 1)[-1], flush=True)


    runner_source = prefix + 'src/Platform/Infrastructure/Legacy/NativeReferenceWriteTransactionRunner.php'
    runner_registrations = ['src/Platform/Contract/ReferenceWriteTransactionRunner.php',
                            'src/Platform/Infrastructure/Legacy/NativeReferenceWriteTransactionRunner.php']
    for handler, directory in [('files', args.files), ('database', args.database)]:
        with tempfile.TemporaryDirectory(prefix='symfony-selected-runner-negative-') as temporary:
            scratch = Path(temporary)
            (scratch / 'raw').mkdir()
            original_manifest = json.loads((directory / 'observations.json').read_text())
            mutations = [('measurement', mutation, runner_source) for mutation in ('unmeasured', 'stale')]
            mutations += [('registration', mutation, source) for source in runner_registrations
                          for mutation in ('missing', 'stale')]
            mutations += [('marker', 'missing', 'selected PDO runner preserves primary and collector identities and caller-owned work')]
            for kind, mutation, source in mutations:
                evidence = copy.deepcopy(original_manifest)
                if kind == 'measurement':
                    prepare_database_failure_reports(directory, scratch, source, mutation)
                    expected = 'Missing measured execution' if mutation == 'unmeasured' else 'Covered source differs'
                else:
                    for path in (directory / 'raw').glob('coverage-*.json'):
                        shutil.copyfile(path, scratch / 'raw' / path.name)
                    if kind == 'registration':
                        if mutation == 'missing':
                            evidence['source_sha256'].pop(source)
                        else:
                            evidence['source_sha256'][source] = '0' * 64
                        expected = 'Integration test source differs'
                    else:
                        evidence['checks'].remove(source)
                        expected = 'Incomplete Symfony integration'
                (scratch / 'observations.json').write_text(json.dumps(evidence))
                output = scratch / 'result.xml'
                output.write_text('previous report')
                files = scratch if handler == 'files' else args.files.resolve()
                database = scratch if handler == 'database' else args.database.resolve()
                result = subprocess.run([args.php, str(ROOT / 'tests/Symfony/merge_coverage.php'),
                                         str(args.unit.resolve()), str(files), str(database),
                                         str(args.offline.resolve()), str(output)],
                                        capture_output=True, text=True, timeout=60)
                if result.returncode == 0 or expected not in result.stdout + result.stderr:
                    raise RuntimeError(f'{handler} runner {kind} {mutation}: unexpected result: {result.stdout} {result.stderr}')
                if output.read_text() != 'previous report':
                    raise RuntimeError('Invalid runner evidence replaced the previous report')
                print('PASS ' + handler + '-runner-' + kind + '-' + mutation + '-' + source.rsplit('/', 1)[-1], flush=True)

    for handler, directory in [('files', args.files), ('database', args.database)]:
        with tempfile.TemporaryDirectory(prefix='symfony-physical-wrapper-negative-') as temporary:
            scratch = Path(temporary)
            (scratch / 'raw').mkdir()
            shutil.copyfile(directory / 'observations.json', scratch / 'observations.json')
            prepare_wrapper_line_failure_reports(directory, scratch, wrapper_line)
            output = scratch / 'result.xml'
            output.write_text('previous report')
            files = scratch if handler == 'files' else args.files.resolve()
            database = scratch if handler == 'database' else args.database.resolve()
            result = subprocess.run([args.php, str(ROOT / 'tests/Symfony/merge_coverage.php'),
                                     str(args.unit.resolve()), str(files), str(database),
                                     str(args.offline.resolve()), str(output)],
                                    capture_output=True, text=True, timeout=60)
            expected = 'Missing physical buffered-cache caller execution: lib/utility.php'
            if result.returncode == 0 or expected not in result.stdout + result.stderr:
                raise RuntimeError(f'{handler} physical caller omission: unexpected merge result: {result.stdout} {result.stderr}')
            if output.read_text() != 'previous report':
                raise RuntimeError('Missing physical caller replaced the previous report')
            print('PASS ' + handler + '-missing-physical-buffered-cache-caller', flush=True)


if __name__ == '__main__':
    main()
