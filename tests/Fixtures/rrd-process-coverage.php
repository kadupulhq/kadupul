<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

// Loaded only when the parent PHPUnit run is collecting real coverage.
$coverageRoot = dirname(__DIR__, 2);
if (defined('RRD_TEST_PARENT_COVERAGE_STACK')) {
    require_once $coverageRoot . '/tests/Symfony/NativeCoverageStack.php';
    if (!is_array(RRD_TEST_PARENT_COVERAGE_STACK)) throw new RuntimeException('Invalid parent coverage stack.');
    $testVendorPath = Kadupul\Tests\NativeCoverageStack::bootstrap($coverageRoot, RRD_TEST_PARENT_COVERAGE_STACK);
} elseif (defined('POLLER_OUTPUT_TYPE_TEST_COVERAGE') || defined('LEGACY_COMMAND_OUTPUT_TEST_COVERAGE') || defined('AUDIT_TRAIL_TEST_COVERAGE') || defined('SYMFONY_SESSION_TEST_COVERAGE') || defined('DATA_INPUT_LIST_TEST_COVERAGE') || defined('UTILITY_LOG_TEST_COVERAGE') || defined('MEMBERSHIP_EPOCH_TEST_COVERAGE') || (defined('GROUP_COPY_TEST_COVERAGE') && !defined('GROUP_COPY_UNIT_TEST_COVERAGE')) || defined('USER_COPY_TEST_COVERAGE') || defined('CONSOLE_HANDOFF_TEST_COVERAGE') || defined('BROWSER_REALM_DENIAL_TEST_COVERAGE')) {
    require_once $coverageRoot . '/include/vendor/autoload.php';
    // Symfony's module suite uses the application's coverage stack. Child
    // reports are serialized into that parent process, so they
    // must use the same class versions instead of tests/' PHPUnit 12 stack.
    $testVendorPath = $coverageRoot . '/include/vendor';
} else {
    require_once $coverageRoot . '/tests/vendor/autoload.php';
    $testVendorPath = $coverageRoot . '/tests/vendor';
}
$testLoader = Composer\Autoload\ClassLoader::getRegisteredLoaders()[$testVendorPath] ?? null;
if (!$testLoader instanceof Composer\Autoload\ClassLoader) {
    throw new RuntimeException('Unable to locate the coverage dependency autoloader');
}
// Load the selected stack's RawCodeCoverageData class before application
// bootstrap code changes Composer loader priority.
if (!class_exists(SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData::class)) {
    class_exists(SebastianBergmann\CodeCoverage\RawCodeCoverageData::class);
}
$coveragePackageVersion = defined('RRD_TEST_PARENT_COVERAGE_STACK')
    ? RRD_TEST_PARENT_COVERAGE_STACK['version']
    : Composer\InstalledVersions::getVersion('phpunit/php-code-coverage');
if (!is_string($coveragePackageVersion)) {
    throw new RuntimeException('Unable to determine the active code-coverage version');
}
$coverageFilter = new SebastianBergmann\CodeCoverage\Filter();
if (defined('SNMP_RECEIVER_DELIVERY_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/snmpagent.php');
}

if (defined('PERMISSION_CLI_NATIVE_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/api_automation_tools.php');
}

if (defined('SNMP_QUERY_NATIVE_TEST_COVERAGE')) {
    foreach (array('lib/data_query.php', 'lib/data_query_runtime.php', 'src/Platform/Infrastructure/Legacy/LegacyDatabaseFailureScope.php',
        'src/Platform/Infrastructure/Legacy/LegacyConnectionRegistry.php', 'lib/xml.php') as $file) $coverageFilter->includeFile($coverageRoot . '/' . $file);
}
if (defined('LEGACY_DATABASE_RUNTIME_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/database.php');
}
if (defined('UPGRADE_BOUNDARY_TEST_COVERAGE') || defined('INSTALLER_VERSION_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/installer.php');
    $coverageFilter->includeFile($coverageRoot . '/src/Platform/Infrastructure/Persistence/InstallerVersionWriter.php');
}
if (defined('DATA_SOURCE_CONTROLLER_TEST_COVERAGE')) {
    foreach (array('lib/auth.php', 'lib/html_utility.php', 'data_sources.php', 'graphs.php') as $file) $coverageFilter->includeFile($coverageRoot . '/' . $file);
}

if (defined('DEVICE_ROUTE_TEST_COVERAGE')) {
    require_once $coverageRoot . '/tests/Helpers/DeviceRouteCoverageRegistration.php';
    foreach (DeviceRouteCoverageRegistration::MEASURED as $file) $coverageFilter->includeFile($coverageRoot . '/' . $file);
    $coverageFilter->includeFile($coverageRoot . '/host.php');
    if (defined('RRD_TEST_CLI_COVERAGE_COPY')) $coverageFilter->includeFile(RRD_TEST_CLI_COVERAGE_COPY);
}

if (defined('DEVICE_GRAPH_CALLER_TEST_COVERAGE')) {
    foreach (array('lib/auth.php', 'lib/html_utility.php', 'graphs_new.php', 'host.php', 'graphs.php', 'lib/api_graph.php', 'lib/api_device.php', 'src/Inventory/Infrastructure/Legacy/LegacyDeviceSiteWriter.php') as $file) $coverageFilter->includeFile($coverageRoot . '/' . $file);
}

if (defined('POLLER_RESULT_HELPERS_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/functions.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/path_helpers.php');
}
if (defined('POLLER_OUTPUT_TYPE_TEST_COVERAGE')) {
    foreach (['lib/utility.php', 'lib/database.php', 'lib/api_poller.php', 'lib/data_query.php', 'lib/xml.php',
        'src/Inventory/Infrastructure/Legacy/PollerCacheBufferWrite.php', 'src/Inventory/Infrastructure/Legacy/QueuedCollectorPurge.php',
        'src/Platform/Infrastructure/Legacy/NativeReferenceWriteTransactionRunner.php', 'src/Platform/Infrastructure/Legacy/LegacyReferenceWriteTransaction.php'] as $coverageFile) {
        $coverageFilter->includeFile($coverageRoot . '/' . $coverageFile);
    }
}
if (defined('USER_COPY_TEST_COVERAGE')) {
    foreach (array('lib/auth.php', 'lib/database.php', 'lib/html_validate.php') as $coverageFile) {
        $coverageFilter->includeFile($coverageRoot . '/' . $coverageFile);
    }
}
if (defined('GROUP_COPY_TEST_COVERAGE')) {
    foreach (array('lib/auth.php', 'lib/database.php', 'user_group_admin.php', 'src/IdentityAccess/Infrastructure/Legacy/PermissionAssociations.php') as $coverageFile) {
        $coverageFilter->includeFile($coverageRoot . '/' . $coverageFile);
    }
}
if (defined('MEMBERSHIP_EPOCH_TEST_COVERAGE')) {
    foreach (array('lib/auth.php', 'lib/database.php', 'user_group_admin.php') as $coverageFile) {
        $coverageFilter->includeFile($coverageRoot . '/' . $coverageFile);
    }
}
if (defined('HTML_RENDERER_NATIVE_TEST_COVERAGE') || defined('CLASSIC_TEXT_TABS_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/html.php');
}
if (defined('FONT_SETTINGS_NATIVE_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/settings.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/graph_fonts.php');
}
if (defined('GRAPH_TEMPLATE_RENDER_NATIVE_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/html_graph.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/html.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/html_form.php');
}
if (defined('PER_CS_REVIEW_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/rrdcleaner.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/clog_webapi.php');
}
if (defined('DATA_INPUT_LIST_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/data_input_worker.php');
    $coverageFilter->includeFile($coverageRoot . '/src/DataInput/Domain/DataInputState.php');
}
if (defined('INPUT_WHITELIST_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/input_whitelist.php');
    if (in_array('--audit', $_SERVER['argv'], true)) {
        $coverageFilter->includeFile($coverageRoot . '/lib/template.php');
        $coverageFilter->includeFile($coverageRoot . '/lib/graph_template_input.php');
        $coverageFilter->includeFile($coverageRoot . '/src/Graphing/Domain/GraphTemplateInputColumn.php');
    }
}
if (defined('INPUT_STRING_VALIDATOR_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/functions.php');
}
if (defined('CLOG_LINKS_NATIVE_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/clog_webapi.php');
}
if (defined('TREE_CONFIRMATION_TEST_COVERAGE')) {
    foreach (array('tree.php', 'lib/auth.php', 'lib/html_utility.php') as $coverageFile) {
        $coverageFilter->includeFile($coverageRoot . '/' . $coverageFile);
    }
}
if (defined('AUTH_POLICY_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Application/Command/ApplyLocalLoginPolicy.php');
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Infrastructure/Legacy/NativeLocalLoginPolicy.php');
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Domain/PasswordComplexity.php');
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Infrastructure/Legacy/NativePasswordComplexity.php');
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Application/Port/AccountLockoutStatus.php');
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Application/Query/IsAccountLocked.php');
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Infrastructure/Legacy/NativeAccountLockoutStatus.php');
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Infrastructure/Legacy/LegacyPasswordHasher.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/graph_item_choices.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/auth.php');
}
if (defined('GRAPH_DEVICE_CHANGE_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/api_graph.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/auth.php');
}
if (defined('MANAGEMENT_LIST_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/graphs.php');
    $coverageFilter->includeFile($coverageRoot . '/data_sources.php');
}
if (defined('GRAPH_CACHE_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/graph_image.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/html_utility.php');
}
if (defined('GRAPH_DATA_REMOVAL_TEST_COVERAGE')) {
    foreach (array('lib/graph_data_removal.php', 'lib/api_graph.php', 'lib/api_data_source.php',
        'src/Platform/Infrastructure/Legacy/LegacyReferenceWriteTransaction.php') as $coverageFile) {
        $coverageFilter->includeFile($coverageRoot . '/' . $coverageFile);
    }
}
if (defined('HTML_REPORT_RENDER_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/html.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/reports.php');
}
if (defined('UTILITY_LOG_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/utilities.php');
}
if (defined('UTILITY_VIEW_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/utilities.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/html.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/html_utility.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/functions.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/clog_webapi.php');
    $coverageFilter->includeFile($coverageRoot . '/src/Platform/Infrastructure/Legacy/UtilityRows.php');
}
if (defined('UTILITY_CACHE_POLICY_NATIVE_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/auth.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/html_validate.php');
}
if (defined('DATA_DEBUG_NATIVE_TEST_COVERAGE')) {
    if (defined('DEBUG_POLICY_TEST_COVERAGE')) $coverageFilter->includeFile($coverageRoot . '/lib/html_validate.php');
    $coverageFilter->includeFile($coverageRoot . '/data_debug.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/auth.php');
    $coverageFilter->includeFile($coverageRoot . '/rrdcleaner.php');
}
if (defined('MANAGER_VIEW_NATIVE_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/managers.php');
}
if (defined('CSRF_CALLBACK_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/include/csrf.php');
}

if (defined('STRING_PREDICATE_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/src/Platform/Infrastructure/Legacy/LegacyIncludePathResolver.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/ping.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/api_automation.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/ldap.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/functions.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/html_utility.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/database.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/path_helpers.php');
}
if (defined('ADMIN_PERMISSION_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Infrastructure/Legacy/PermissionMutation.php');
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Infrastructure/Legacy/PermissionAssociations.php');
    $coverageFilter->includeFile($coverageRoot . '/user_admin.php');
    $coverageFilter->includeFile($coverageRoot . '/user_group_admin.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/auth.php');
}
if (defined('PERMISSION_MUTATION_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Infrastructure/Legacy/PermissionMutation.php');
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Infrastructure/Legacy/PermissionAssociations.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/database.php');
}
if (defined('REPORT_PERSISTENCE_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/auth.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/reports.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/html_reports.php');
}
if (defined('AUTH_CONTROLLER_TEST_COVERAGE') || defined('AUTH_HARDENING_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Infrastructure/Legacy/LegacyPasswordHasher.php');
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Application/Command/VerifyLocalCredentials.php');
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Infrastructure/Legacy/NativeLocalCredentials.php');
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Application/Command/ApplyLocalLoginPolicy.php');
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Infrastructure/Legacy/NativeLocalLoginPolicy.php');
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Domain/PasswordComplexity.php');
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Infrastructure/Legacy/NativePasswordComplexity.php');
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Application/Port/AccountLockoutStatus.php');
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Application/Query/IsAccountLocked.php');
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Infrastructure/Legacy/NativeAccountLockoutStatus.php');
    foreach (['LegacyLogoutPage.php', 'NativeLogoutPage.php', 'Controller/LogoutMessageController.php'] as $logoutSource) {
        $coverageFilter->includeFile($coverageRoot . '/src/Platform/Infrastructure/Symfony/' . $logoutSource);
    }
}
if (defined('AUTH_CONTROLLER_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Infrastructure/Symfony/LoginPageRenderer.php');
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Application/Command/TransitionAuthenticationSession.php');
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Infrastructure/Legacy/NativeAuthenticationTransitionAccounts.php');
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Infrastructure/Legacy/NativeAuthenticationTransitionSession.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/auth.php');
    $coverageFilter->includeFile($coverageRoot . '/auth_login.php');
    $coverageFilter->includeFile($coverageRoot . '/auth_changepassword.php');
    $coverageFilter->includeFile($coverageRoot . '/logout.php');
}
if (defined('DB_UPDATE_TABLE_UNIQUE_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/database.php');
}
if (defined('DATA_INPUT_INDEX_UPGRADE_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/install/upgrades/1_2_33.php');
    $coverageFilter->includeFile($coverageRoot . '/include/global_arrays.php');
}
if (defined('SYMFONY_SESSION_TEST_COVERAGE')) {
    foreach (['lib/session_metadata.php', 'lib/auth.php', 'src/IdentityAccess/Infrastructure/Legacy/NativeSessionRevocation.php', 'src/IdentityAccess/Infrastructure/Legacy/LegacyPasswordHasher.php', 'src/IdentityAccess/Infrastructure/Legacy/LegacyAuthenticatedSession.php', 'src/IdentityAccess/Infrastructure/Legacy/SharedSession.php', 'src/IdentityAccess/Infrastructure/Legacy/ReadOnlyDatabaseSessionHandler.php', 'src/Navigation/Infrastructure/Legacy/LegacyLinkAccess.php', 'src/IdentityAccess/Infrastructure/Symfony/CompleteSessionRevocation.php', 'src/IdentityAccess/Infrastructure/Legacy/LegacyAboutAccess.php', 'src/IdentityAccess/Infrastructure/Legacy/LegacyBrowserAuthentication.php', 'src/IdentityAccess/Infrastructure/Legacy/BrowserAuthenticationSql.php', 'src/IdentityAccess/Infrastructure/Legacy/NativeAuthenticationSession.php', 'src/IdentityAccess/Infrastructure/Legacy/AuthenticationDatabaseSessionHandler.php', 'src/IdentityAccess/Infrastructure/Legacy/AuthenticationFileSessionHandler.php'] as $coverageFile) {
        $coverageFilter->includeFile($coverageRoot . '/' . $coverageFile);
    }
}
if (defined('AUDIT_TRAIL_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Infrastructure/Legacy/LegacyAuditTrail.php');
}
if (defined('REQUEST_CONTEXT_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/functions.php');
    $coverageFilter->includeFile($coverageRoot . '/src/Platform/Infrastructure/Legacy/LegacyRequestContext.php');
}
if (defined('FORM_RENDERER_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/html_form.php');
}
if (defined('SNMP_SECURITY_NATIVE_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/snmp.php');
}
if (defined('SNMP_BINARY_READ_NATIVE_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/src/Platform/Infrastructure/Legacy/LegacyCommandOutput.php');
}
if (defined('COLOR_DROPDOWN_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/html_form.php');
}
if (defined('PACKAGE_XML_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/import.php');
}
if (defined('PLUGIN_COMPAT_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/plugins.php');
}
if (defined('LEGACY_COMMAND_OUTPUT_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/src/Platform/Infrastructure/Legacy/LegacyCommandOutput.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/snmp.php');
}
if (defined('FORCE_HTTPS_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/html_utility.php');
}
if (defined('HOST_REINDEX_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/host.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/html_utility.php');
}
if (defined('GRAPH_ZOOM_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/graph_zoom.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/functions.php');
}
if (defined('REALTIME_EXEC_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/graph_realtime.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/html_utility.php');
}
if (defined('WHITELIST_EXEC_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/data_input.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/functions.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/html_utility.php');
}
if (defined('AGGREGATE_QUERY_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/api_aggregate.php');
}
if (defined('SPIKE_CSRF_TEST_COVERAGE')) {
    if (defined('SPIKE_CONTROLLER_VALIDATION_TEST_COVERAGE')) $coverageFilter->includeFile($coverageRoot . '/lib/html_validate.php');
    $coverageFilter->includeFile($coverageRoot . '/spikekill.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/html_utility.php');
}
if (defined('CDEF_INHERITANCE_NATIVE_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/cdef.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/vdef.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/export.php');
}

if (defined('DEBUG_FILE_NATIVE_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/database.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/utility.php');
}
if (defined('LDAP_SEARCH_PASSWORD_NATIVE_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/user_domains.php');
}
if (defined('IMPORT_PREVIEW_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/package_import.php');
    $coverageFilter->includeFile($coverageRoot . '/templates_import.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/import.php');
}
if (defined('HTML_AUTOMATION_LABEL_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/api_automation.php');
}
if (defined('HTML_RENDERER_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/html.php');
}
if (defined('BULK_CSRF_CONTROLLER')) {
    $coverageFilter->includeFile(BULK_CSRF_CONTROLLER);
    $coverageFilter->includeFile($coverageRoot . '/lib/html_utility.php');
}
if (defined('ADMIN_MUTATION_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/plugins.php');
    $coverageFilter->includeFile($coverageRoot . '/user_admin.php');
    $coverageFilter->includeFile($coverageRoot . '/user_group_admin.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/html_utility.php');
}
if (defined('GRAPH_INPUT_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/graph_template_input.php');
    $coverageFilter->includeFile($coverageRoot . '/src/Graphing/Domain/GraphTemplateInputColumn.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/import.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/api_graph.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/html_form_template.php');
    $coverageFilter->includeFile($coverageRoot . '/graphs.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/template.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/html_utility.php');
}
if (defined('INSTALLER_CSRF_BOOTSTRAP_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/include/csrf.php');
}
if (defined('GRAPH_TEMPLATE_SECURITY_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/graph_templates.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/html_utility.php');
}
if (defined('DATA_SOURCE_LIMIT_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/data_sources.php');
    $coverageFilter->includeFile($coverageRoot . '/data_templates.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/functions.php');
}
if (defined('DOMAINS_LOGIN_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Infrastructure/Symfony/LoginPageRenderer.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/auth.php');
    $coverageFilter->includeFile($coverageRoot . '/auth_login.php');
}
if (defined('REALTIME_AUTH_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/graph_realtime.php');
}
if (defined('BASIC_AUTH_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/include/auth.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/auth.php');
    $coverageFilter->includeFile($coverageRoot . '/user_admin.php');
}
if (defined('CLIENT_ADDR_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/functions.php');
}
if (defined('DATA_INPUT_SUBSTITUTION_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/src/DataInput/Domain/InputStringSubstitution.php');
}
if (defined('PAGE_FLAG_TEST_COVERAGE_SOURCE')) {
    $coverageFilter->includeFile(PAGE_FLAG_TEST_COVERAGE_SOURCE);
}
if (defined('AUTH_HARDENING_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/html_utility.php');
    foreach (array('include/csrf.php', 'lib/csrf_rotation.php', 'include/auth.php', 'include/global_session.php', 'lib/auth.php', 'lib/functions.php', 'lib/clog_webapi.php', 'logout.php', 'data_debug.php', 'managers.php', 'utilities.php', 'rrdcleaner.php', 'cli/refresh_csrf.php', 'auth_changepassword.php', 'lib/ldap.php', 'install/functions.php', 'install/upgrades/1_2_31.php', 'install/upgrades/1_2_35.php', 'install/upgrades/1_2_36.php', 'install/upgrades/1_2_37.php', 'lib/schema_repair_integrity.php') as $coverageFile) {
        $coverageFilter->includeFile($coverageRoot . '/' . $coverageFile);
    }
}
if (defined('LEGACY_RUNTIME_LIBRARY_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/aggregate.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/functions.php');
}
if (defined('MIB_CACHE_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/mib_cache.php');
}
$coverageFilter->includeFile($coverageRoot . '/lib/rrd.php');
$coverageFilter->includeFile($coverageRoot . '/src/Graphing/Infrastructure/Rrd/ProxyCipher.php');
$coverageFilter->includeFile($coverageRoot . '/lib/dsdebug.php');
$coverageFilter->includeFile($coverageRoot . '/lib/rrd_maintenance.php');
$coverageFilter->includeFile($coverageRoot . '/lib/poller.php');
$coverageFilter->includeFile($coverageRoot . '/lib/boost.php');
$coverageFilter->includeFile($coverageRoot . '/lib/api_data_source.php');
$coverageFilter->includeFile($coverageRoot . '/lib/rrdcheck.php');
$coverageFilter->includeFile($coverageRoot . '/lib/dsstats.php');
if (defined('RRD_TEST_INSTALLER_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/installer.php');
    $coverageFilter->includeFile($coverageRoot . '/install/upgrades/1_1_6.php');
    $coverageFilter->includeFile($coverageRoot . '/install/upgrades/1_2_31.php');
    $coverageFilter->includeFile($coverageRoot . '/install/upgrades/1_2_35.php');
    $coverageFilter->includeFile($coverageRoot . '/install/upgrades/1_2_36.php');
    $coverageFilter->includeFile($coverageRoot . '/install/upgrades/1_2_37.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/schema_repair_integrity.php');
}
if (defined('REPORT_SECURITY_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/auth.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/html_reports.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/reports.php');
}
if (defined('SHARED_HELPER_BINDING_TEST_COVERAGE')) {
    foreach (array('api_automation_tools', 'api_data_source', 'api_device', 'auth', 'html', 'html_graph', 'html_reports', 'html_tree', 'html_validate', 'template') as $library) {
        $coverageFilter->includeFile($coverageRoot . '/lib/' . $library . '.php');
    }
}
if (defined('PROFILE_SECURITY_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/auth_profile.php');
    $coverageFilter->includeFile($coverageRoot . '/auth_changepassword.php');
    $coverageFilter->includeFile($coverageRoot . '/auth_login.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/html_utility.php');
}
if (defined('GRAPH_ITEM_EDITOR_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/graph_item_editor.php');
}
if (defined('AUDIT_PLUGIN_LIFECYCLE_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/src/Platform/Infrastructure/Legacy/LegacyUpgradePluginLifecycle.php');
}
$copiedCliSources = array();
if (defined('RRD_TEST_CLI_COVERAGE_COPY')) {
    $copiedCliSources[RRD_TEST_CLI_COVERAGE_COPY] = RRD_TEST_CLI_COVERAGE_SOURCE;
}
if (defined('WORKER_IO_COPY_TEST_COVERAGE')) {
    require_once $coverageRoot . '/tests/Symfony/WorkerIoCoverage.php';
    $copiedCliSources = Kadupul\Tests\WorkerIoCoverage::copies($coverageRoot, RRD_TEST_CLI_COVERAGE_COPY, WORKER_IO_COPY_TEST_COVERAGE);
}
foreach ($copiedCliSources as $copiedCliSource => $canonicalCliSource) {
    $coverageFilter->includeFile($copiedCliSource);
}
if (defined('THEME_SELECTION_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/functions.php');
}
if (defined('MAILER_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/functions.php');
}
if (defined('RESOURCE_CACHE_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/lib/poller.php');
}
if (defined('SYMFONY_SESSION_TEST_COVERAGE')) {
    require_once $coverageRoot . '/tests/Helpers/NativeChildCoverageEvidence.php';
    $sessionSources = array_merge(['composer.lock', 'tests/composer.lock', 'tests/Symfony/SessionCredentialBindingTest.php', 'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php'], array_map(static fn($file) => substr($file, strlen($coverageRoot) + 1), $coverageFilter->files()));
    $sessionCoverageEvidence = NativeChildCoverageEvidence::snapshot($coverageRoot, 'tests/Fixtures/symfony-credential-session-native.php', $argv[1] . ':' . $argv[3], $sessionSources);
}
if (defined('PERMISSION_FILTER_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Infrastructure/Legacy/PermissionMutation.php');
    $coverageFilter->includeFile($coverageRoot . '/user_admin.php');
    $coverageFilter->includeFile($coverageRoot . '/user_group_admin.php');
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Infrastructure/Legacy/PermissionFilter.php');
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Infrastructure/Legacy/PermissionAssociations.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/html.php');
}
if (defined('PERMISSION_REQUEST_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/user_admin.php');
    $coverageFilter->includeFile($coverageRoot . '/user_group_admin.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/html_utility.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/functions.php');
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Infrastructure/Legacy/PermissionRequests.php');
}
if (defined('ADMIN_LIST_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/src/Platform/Contract/IconRegistry.php');
    $coverageFilter->includeFile($coverageRoot . '/user_admin.php');
    $coverageFilter->includeFile($coverageRoot . '/user_group_admin.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/html.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/html_form.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/html_utility.php');
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Infrastructure/Legacy/PermissionTemplateGrid.php');
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Infrastructure/Legacy/PermissionFilter.php');
}
if (defined('REALM_RENDER_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/user_admin.php');
    $coverageFilter->includeFile($coverageRoot . '/user_group_admin.php');
    $coverageFilter->includeFile($coverageRoot . '/src/IdentityAccess/Infrastructure/Legacy/PermissionRealms.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/html.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/html_form.php');
    $coverageFilter->includeFile($coverageRoot . '/lib/auth.php');
}
if (defined('INPUT_WHITELIST_TEST_COVERAGE')) {
    require_once $coverageRoot . '/tests/Helpers/NativeChildCoverageEvidence.php';
    $whitelistSources = array('composer.lock', 'tests/composer.lock', 'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php', 'tests/Unit/InputWhitelistNativeTest.php');
    foreach ($coverageFilter->files() as $file) {
        $source = $file === realpath(RRD_TEST_CLI_COVERAGE_COPY) ? RRD_TEST_CLI_COVERAGE_SOURCE : $file;
        $whitelistSources[] = substr($source, strlen($coverageRoot) + 1);
    }
    $whitelistCoverageEvidence = NativeChildCoverageEvidence::snapshot($coverageRoot, 'tests/Fixtures/input-whitelist-native.php', INPUT_WHITELIST_NATIVE_SCENARIO, $whitelistSources);
}
if (defined('DATA_INPUT_LIST_TEST_COVERAGE')) {
    require_once $coverageRoot . '/tests/Helpers/NativeChildCoverageEvidence.php';
    $listSources = ['composer.lock', 'tests/composer.lock', 'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php', 'tests/Symfony/DataInputStorageNativeTest.php'];
    foreach ($coverageFilter->files() as $file) {
        $source = $file === realpath(RRD_TEST_CLI_COVERAGE_COPY) ? RRD_TEST_CLI_COVERAGE_SOURCE : $file;
        $listSources[] = substr($source, strlen($coverageRoot) + 1);
    }
    $dataInputListEvidence = NativeChildCoverageEvidence::snapshot($coverageRoot, 'tests/Fixtures/data-input-list-native.php', DATA_INPUT_LIST_NATIVE_SCENARIO, $listSources);
}
// String predicates use their complete producer-specific receipt below.
if (defined('MAINTENANCE_PURGE_TEST_COVERAGE') || defined('HTML_RENDERER_NATIVE_TEST_COVERAGE') || defined('PER_CS_REVIEW_TEST_COVERAGE') || defined('UTILITY_VIEW_TEST_COVERAGE') || defined('UTILITY_LOG_TEST_COVERAGE') || defined('HELPER_UNION_TEST_COVERAGE') || defined('PHP80_STRING_NATIVE_TEST_COVERAGE') || defined('CLOG_LINKS_NATIVE_TEST_COVERAGE')) {
    require_once $coverageRoot . '/tests/Helpers/NativeChildCoverageEvidence.php';
    $nativeSources = array('composer.lock', 'tests/composer.lock', 'tests/Fixtures/rrd-process-coverage.php', 'tests/Helpers/NativeChildCoverageEvidence.php');
    foreach ($coverageFilter->files() as $file) {
        // Preserve copied-source attribution only after the existing byte identity check.
        $source = defined('RRD_TEST_CLI_COVERAGE_COPY') && $file === realpath(RRD_TEST_CLI_COVERAGE_COPY) ? RRD_TEST_CLI_COVERAGE_SOURCE : $file;
        $nativeSources[] = substr($source, strlen($coverageRoot) + 1);
    }
    if (defined('HTML_RENDERER_NATIVE_TEST_COVERAGE') || defined('UTILITY_VIEW_TEST_COVERAGE')) {
        $nativeSources = array_merge($nativeSources, array('config/icons.json', 'src/Platform/Contract/IconRegistry.php'));
        $coverageFilter->includeFile($coverageRoot . '/src/Platform/Contract/IconRegistry.php');
    }
    $nativeScenario = defined('MAINTENANCE_PURGE_TEST_COVERAGE') ? MAINTENANCE_PURGE_NATIVE_SCENARIO : $argv[1];
    if (defined('MAINTENANCE_PURGE_TEST_COVERAGE')) {
        $nativeProducer = 'tests/Unit/Core/Rrd/MaintenancePurgeNativeTest.php';
        $nativeSources[] = $nativeProducer;
        $nativeScenario = MAINTENANCE_PURGE_NATIVE_SCENARIO;
    } elseif (defined('CLOG_LINKS_NATIVE_TEST_COVERAGE')) {
        $nativeSources = array_merge($nativeSources, array('tests/Unit/ClogLinksNativeCoverageTest.php', 'tests/Helpers/PhpSource.php', 'lib/functions.php', 'lib/html.php'));
        $nativeProducer = 'tests/Fixtures/clog-links-native.php';
    } elseif (defined('HTML_RENDERER_NATIVE_TEST_COVERAGE')) {
        $nativeSources = array_merge($nativeSources, array('tests/Unit/HtmlRendererNativeCoverageTest.php', 'include/global_constants.php', 'lib/functions.php', 'lib/html_utility.php', 'lib/headers_secure.php'));
        $nativeProducer = 'tests/Fixtures/html-renderer-native.php';
        $nativeScenario = $argv[1];
    } elseif (defined('PER_CS_REVIEW_TEST_COVERAGE')) {
        $nativeSources[] = 'tests/Unit/PerCsReviewRegressionTest.php';
        $nativeProducer = 'tests/Fixtures/per-cs-review-native.php';
        $nativeScenario = json_encode(array($argv[1], $argv[3]), JSON_THROW_ON_ERROR);
    } elseif (defined('UTILITY_VIEW_TEST_COVERAGE')) {
        $nativeSources = array_merge($nativeSources, array('tests/Unit/UtilityViewNativeCoverageTest.php', 'include/global_constants.php', 'lib/html_form.php', 'lib/variables.php', 'src/Platform/Infrastructure/Legacy/HostDataSubstitution.php', 'lib/utility.php'));
        $nativeProducer = 'tests/Fixtures/utility-view-native.php';
        if (defined('DATA_DEBUG_NATIVE_TEST_COVERAGE')) {
            $nativeSources = array_merge($nativeSources, array('tests/Unit/DataDebugNativeCoverageTest.php', 'tests/Fixtures/data-debug-records.php', 'include/global_session.php', 'tests/Fixtures/debug-purge-policy.php', 'lib/auth.php', 'include/csrf.php', 'tests/Helpers/PhpSource.php', 'lib/html_validate.php', 'cacti.sql', 'tests/Fixtures/debug-denial-native-router.php'));
        }
        if (defined('UTILITY_CACHE_POLICY_NATIVE_TEST_COVERAGE')) {
            $nativeSources = array_merge($nativeSources, array('tests/Fixtures/debug-purge-policy.php', 'tests/Fixtures/data-debug-records.php', 'lib/auth.php', 'include/csrf.php', 'tests/Helpers/PhpSource.php', 'lib/html_validate.php', 'cacti.sql'));
        }
        if (defined('MANAGER_VIEW_NATIVE_TEST_COVERAGE')) {
            $nativeSources = array_merge($nativeSources, array('tests/Unit/ManagerNativeCoverageTest.php', 'include/global_session.php'));
        }
    } elseif (defined('UTILITY_LOG_TEST_COVERAGE')) {
        $nativeSources = array_merge($nativeSources, array('tests/Symfony/UtilityLogPersistenceTest.php', 'lib/html_utility.php', 'tests/Helpers/PhpSource.php'));
        $nativeProducer = 'tests/Fixtures/utility-log-native.php';
    } elseif (defined('PHP80_STRING_NATIVE_TEST_COVERAGE')) {
        $nativeSources = array_merge($nativeSources, array('tests/Unit/Core/Helpers/Php80StringNativeTest.php', 'include/global_constants.php'));
        $nativeProducer = 'tests/Fixtures/php80-string-native.php';
        $nativeScenario = 'native-string-selectors';
    } else {
        $nativeSources = array_merge($nativeSources, array('tests/Unit/Core/Helpers/HelperUnionNativeTest.php', 'src/Platform/Infrastructure/Legacy/LegacyComponentAutoloader.php'));
        $nativeProducer = 'tests/Fixtures/helper-union-native.php';
    }
    $nativeCoverageEvidence = NativeChildCoverageEvidence::snapshot($coverageRoot, $nativeProducer, $nativeScenario, $nativeSources);
}
if (defined('AUDIT_PLUGIN_LIFECYCLE_TEST_COVERAGE')) {
    // This producer executes the byte-identical CLI copy and the real shared
    // lifecycle through Composer. The parent suite retains its complete filter.
    $coverageFilter = new SebastianBergmann\CodeCoverage\Filter();
    $coverageFilter->includeFile(RRD_TEST_CLI_COVERAGE_COPY);
    $coverageFilter->includeFile($coverageRoot . '/src/Platform/Infrastructure/Legacy/LegacyUpgradePluginLifecycle.php');
}
if (defined('CONSOLE_HANDOFF_TEST_COVERAGE')) {
    // Only the console worker under test; its stand-in bootstrap is not measured.
    $coverageFilter = new SebastianBergmann\CodeCoverage\Filter();
    $coverageFilter->includeFile(defined('RRD_TEST_CLI_COVERAGE_COPY') ? RRD_TEST_CLI_COVERAGE_COPY : $coverageRoot . '/' . CONSOLE_HANDOFF_TEST_COVERAGE);
}
if (defined('FUNCTIONS_INVENTORY_TEST_COVERAGE')) {
    $coverageFilter = new SebastianBergmann\CodeCoverage\Filter();
    $coverageFilter->includeFile($coverageRoot . '/tools/functions-inventory.php');
}
if (defined('INPUT_WHITELIST_RUNTIME_TEST_COVERAGE')) {
    // The runtime producer measures the actual predicate, with no copied or
    // evaluated source and no unrelated RRD execution claim.
    $coverageFilter = new SebastianBergmann\CodeCoverage\Filter();
    $coverageFilter->includeFile($coverageRoot . '/lib/utility.php');
}
if (defined('RRD_PROXY_DEADLINE_TEST_COVERAGE')) {
    // This producer measures the real client and cipher; the forked peer emits no report.
    $coverageFilter = new SebastianBergmann\CodeCoverage\Filter();
    foreach (RrdProxyDeadlineCoverageRegistration::HITS as $file) {
        $coverageFilter->includeFile($coverageRoot . '/' . $file);
    }
}
if (defined('RRD_NO_SHELL_TEST_COVERAGE')) {
    $coverageFilter->includeFile($coverageRoot . '/src/Graphing/Infrastructure/Legacy/LegacyRrdWebContext.php');
}
if (defined('RRD_ONE_SHOT_TEST_COVERAGE')) {
    $coverageFilter = new SebastianBergmann\CodeCoverage\Filter();
    foreach (RrdOneShotCoverageRegistration::HITS as $file) {
        $coverageFilter->includeFile($coverageRoot . '/' . $file);
    }
}
if (defined('RRD_OBSERVED_WINDOW_TEST_COVERAGE')) {
    $coverageFilter = new SebastianBergmann\CodeCoverage\Filter();
    foreach (RrdObservedWindowCoverageRegistration::HITS as $file) {
        $coverageFilter->includeFile($coverageRoot . '/' . $file);
    }
}
if (defined('NATIVE_SESSION_PERSISTENCE_TEST_COVERAGE')) {
    require_once $coverageRoot . '/tests/Symfony/NativeSessionCoverageRegistration.php';
    $coverageFilter = new SebastianBergmann\CodeCoverage\Filter();
    foreach (Kadupul\Tests\NativeSessionCoverageRegistration::MEASURED as $file) $coverageFilter->includeFile($coverageRoot . '/' . $file);
    $coverageFilter->includeFile($coverageRoot . '/' . NATIVE_SESSION_PERSISTENCE_TEST_COVERAGE);
}
if (defined('BROWSER_REALM_DENIAL_TEST_COVERAGE')) {
    $coverageFilter = new SebastianBergmann\CodeCoverage\Filter();
}
if (defined('WORKER_IO_COPY_TEST_COVERAGE')) {
    $coverageFilter = new SebastianBergmann\CodeCoverage\Filter();
    foreach ($copiedCliSources as $copy => $source) $coverageFilter->includeFile($copy);
}
if (defined('RRD_TEST_ADDITIONAL_COVERAGE_COPIES')) {
    foreach (RRD_TEST_ADDITIONAL_COVERAGE_COPIES as $additionalCoverageCopy => $additionalCoverageSource) {
        if (!is_string($additionalCoverageCopy) || !is_string($additionalCoverageSource) || !is_file($additionalCoverageCopy) || !is_file($additionalCoverageSource)) {
            throw new RuntimeException('Additional native source path is unavailable');
        }
        $additionalCopyHash = hash_file('sha256', $additionalCoverageCopy);
        $additionalSourceHash = hash_file('sha256', $additionalCoverageSource);
        if ($additionalCopyHash === false || $additionalSourceHash === false || !hash_equals($additionalSourceHash, $additionalCopyHash)) {
            throw new RuntimeException('Additional native source copy differs before measurement');
        }
        $coverageFilter->includeFile($additionalCoverageCopy);
    }
    unset($additionalCoverageCopy, $additionalCoverageSource, $additionalCopyHash, $additionalSourceHash);
}
$childCoverage = new SebastianBergmann\CodeCoverage\CodeCoverage(
    (new SebastianBergmann\CodeCoverage\Driver\Selector())->forLineCoverage($coverageFilter),
    $coverageFilter
);
// PIDs repeat across independent runners and later invocations in one bundle.
// Preserve the PID for diagnosis while identifying this collection invocation.
/** @return array{id: string, report: string} */
function rrd_test_coverage_invocation(string $directory, int $pid): array
{
    $invocation = $pid . '-' . bin2hex(random_bytes(16));
    return ['id' => 'native RRD child ' . $invocation, 'report' => $directory . '/child-' . $invocation . '.coverage'];
}
$childInvocation = rrd_test_coverage_invocation(RRD_TEST_COVERAGE_DIRECTORY, getmypid());
$childCoverage->start($childInvocation['id']);
$childCoverageFile = $childInvocation['report'];
register_shutdown_function(function () use ($childCoverage, $childCoverageFile, $coveragePackageVersion, $testLoader, $copiedCliSources) {
    // Append collection after application shutdown handlers so implicit pipe
    // close/drain is measured too, not just the main body of the child script.
    register_shutdown_function(function () use ($childCoverage, $childCoverageFile, $coveragePackageVersion, $testLoader, $copiedCliSources) {
        // Application bootstrap prepends its Composer loader. Restore the test
        // loader as first choice before PHPUnit 12 lazily creates its analyser.
        $testLoader->unregister();
        $testLoader->register(true);
        $childCoverage->stop();
        if (defined('FUNCTIONS_INVENTORY_TEST_COVERAGE')) {
            Kadupul\Tests\FunctionsInventoryCoverage::verifyInputs(dirname(__DIR__, 2), FUNCTIONS_INVENTORY_COVERAGE_SCENARIO);
        }
        if (defined('RRD_TEST_CLI_COVERAGE_COPY')) {
            // Measure the real copied CLI, then map only its filename. Refuse
            // attribution unless every source byte (and thus line) is identical.
            $canonicalCliSources = array();
            foreach ($copiedCliSources as $copy => $source) {
                $copyHash = is_file($copy) ? hash_file('sha256', $copy) : false;
                $sourceHash = is_file($source) ? hash_file('sha256', $source) : false;
                if ($copyHash === false || $sourceHash === false || !hash_equals($sourceHash, $copyHash)) {
                    throw new RuntimeException('Copied CLI changed while measuring coverage');
                }
                $canonicalCliSources[realpath($copy)] = realpath($source);
                // A helper copy the request never reached has no lines to map;
                // the consumer's required hit sources still reject a scenario
                // that should have run it.
                if (array_key_exists(realpath($copy), $childCoverage->getData(true)->lineCoverage())) {
                    $childCoverage->getData(true)->renameFile(realpath($copy), realpath($source));
                }
            }
            // Preserve canonical measured paths and support both installed filter APIs.
            if (method_exists($childCoverage->filter(), 'excludeFile')) {
                foreach ($canonicalCliSources as $copy => $source) {
                    $childCoverage->filter()->excludeFile($copy);
                    $childCoverage->filter()->includeFile($source);
                }
            } else {
                // The newer allowlist cannot remove a copy. Rebuild it with the
                // canonical path so getData() cannot rediscover the old copy as
                // uncovered after its measured lines have been renamed.
                $canonicalFilter = new SebastianBergmann\CodeCoverage\Filter();
                foreach ($childCoverage->filter()->files() as $file) {
                    $canonicalFilter->includeFile($canonicalCliSources[$file] ?? $file);
                }
                $canonicalCoverage = new SebastianBergmann\CodeCoverage\CodeCoverage(
                    (new SebastianBergmann\CodeCoverage\Driver\Selector())->forLineCoverage($canonicalFilter),
                    $canonicalFilter
                );
                $canonicalCoverage->setData($childCoverage->getData(true));
                $canonicalCoverage->setTests($childCoverage->getTests());
                $childCoverage = $canonicalCoverage;
            }

            // Both filter APIs now report only canonical paths. No global
            // temporary manifest or deferred source restoration is needed.

        }
        if (defined('RRD_TEST_ADDITIONAL_COVERAGE_COPIES')) {
            $mapping = array();
            foreach (RRD_TEST_ADDITIONAL_COVERAGE_COPIES as $copy => $source) {
                $copyHash = hash_file('sha256', $copy);
                $sourceHash = hash_file('sha256', $source);
                if ($copyHash === false || $sourceHash === false || !hash_equals($sourceHash, $copyHash)) {
                    throw new RuntimeException('Additional native source copy changed while measuring coverage');
                }
                $copyPath = realpath($copy);
                $sourcePath = realpath($source);
                if ($copyPath === false || $sourcePath === false) {
                    throw new RuntimeException('Additional native source path is unavailable');
                }
                $mapping[$copyPath] = $sourcePath;
                // Optional copies remain in the canonical filter even when
                // this request did not include them. renameFile() requires an
                // existing raw entry and otherwise creates null coverage,
                // potentially replacing measured data for the same source.
                if (array_key_exists($copyPath, $childCoverage->getData(true)->lineCoverage())) {
                    $childCoverage->getData(true)->renameFile($copyPath, $sourcePath);
                }
            }
            // Both installed filter APIs preserve the complete filter. Only
            // hash-verified native copies change their canonical filenames.
            $canonicalFilter = new SebastianBergmann\CodeCoverage\Filter();
            foreach ($childCoverage->filter()->files() as $file) {
                $canonicalFilter->includeFile($mapping[$file] ?? $file);
            }
            $canonicalCoverage = new SebastianBergmann\CodeCoverage\CodeCoverage(
                (new SebastianBergmann\CodeCoverage\Driver\Selector())->forLineCoverage($canonicalFilter),
                $canonicalFilter
            );
            $canonicalCoverage->setData($childCoverage->getData(true));
            $canonicalCoverage->setTests($childCoverage->getTests());
            $childCoverage = $canonicalCoverage;
        }
        $serializedCoverage = serialize($childCoverage);
        if (file_put_contents($childCoverageFile, $serializedCoverage) !== strlen($serializedCoverage)) {
            throw new RuntimeException('Unable to preserve child process coverage');
        }
        if (defined('SYMFONY_SESSION_TEST_COVERAGE')) {
            if (!defined('SYMFONY_SESSION_NATIVE_COMPLETED')) {
                throw new RuntimeException('Native session scenario did not complete.');
            }
            NativeChildCoverageEvidence::write($childCoverageFile, dirname(__DIR__, 2), $GLOBALS['sessionCoverageEvidence'], SYMFONY_SESSION_NATIVE_COMPLETED);
        }
        if (defined('LEGACY_COMMAND_OUTPUT_TEST_COVERAGE')
            && file_put_contents($childCoverageFile . '.version', $coveragePackageVersion . PHP_EOL) === false) {
            throw new RuntimeException('Unable to preserve child coverage version');
        }
        if (isset($GLOBALS['whitelistCoverageEvidence'])) {
            if (!defined('INPUT_WHITELIST_NATIVE_COMPLETED')) {
                throw new RuntimeException('Whitelist CLI completion evidence missing');
            }
            NativeChildCoverageEvidence::write($childCoverageFile, dirname(__DIR__, 2), $GLOBALS['whitelistCoverageEvidence'], INPUT_WHITELIST_NATIVE_COMPLETED);
        }
        if (isset($GLOBALS['dataInputListEvidence'])) {
            if (!defined('DATA_INPUT_LIST_NATIVE_COMPLETED')) {
                throw new RuntimeException('List worker completion evidence missing');
            }
            NativeChildCoverageEvidence::write($childCoverageFile, dirname(__DIR__, 2), $GLOBALS['dataInputListEvidence'], DATA_INPUT_LIST_NATIVE_COMPLETED);
        }
        if (isset($GLOBALS['nativeChildCoverageSnapshot'])) {
            require_once dirname(__DIR__) . '/Helpers/NativeChildCoverageEvidence.php';
            NativeChildCoverageEvidence::write($childCoverageFile, dirname(__DIR__, 2), $GLOBALS['nativeChildCoverageSnapshot'], $GLOBALS['nativeChildCoverageMarkers'] ?? array());
        }
        if (isset($GLOBALS['nativeCoverageEvidence'])) {
            if (!defined('NATIVE_COVERAGE_COMPLETED')) {
                throw new RuntimeException('Native coverage production scenario did not complete.');
            }
            NativeChildCoverageEvidence::write($childCoverageFile, dirname(__DIR__, 2), $GLOBALS['nativeCoverageEvidence'], NATIVE_COVERAGE_COMPLETED);
        }
        if (defined('STRING_PREDICATE_TEST_COVERAGE')) {
            // This producer has its own runtime, PCRE, result and coverage receipt.
            $root = dirname(__DIR__, 2);
            require_once $root . '/tests/Helpers/PredicateNativeEvidence.php';
            $result = file_get_contents(RRD_TEST_COVERAGE_DIRECTORY . '/result.json');
            if ($result === false) {
                throw new RuntimeException('Predicate coverage assertions missing');
            }
            $receipt = PredicateNativeEvidence::capture($root, $result);
            $receipt['artifact'] = hash('sha256', $serializedCoverage);
            $json = json_encode($receipt, JSON_THROW_ON_ERROR);
            if (file_put_contents($childCoverageFile . '.json', $json) !== strlen($json)) {
                throw new RuntimeException('Predicate coverage evidence missing');
            }
        }
        if (defined('CSRF_ROTATION_TEST_COVERAGE')) {
            require_once dirname(__DIR__) . '/Helpers/CsrfRotationCoverage.php';
            CsrfRotationCoverage::record($childCoverageFile, dirname(__DIR__, 2));
        }
    });
});
