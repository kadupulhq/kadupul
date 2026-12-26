<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

require_once __DIR__ . '/../Helpers/ProfileDeletionContract.php';

abstract class ProfileDeletionNativeFixture extends ProfileDeletionContract {}

pest()->extend(ProfileDeletionNativeFixture::class);

registerProfileDeletionContract();

test('collector copies whole table groups through the native entry point', function (): void {
    foreach (array('all', 'auth', 'plugins', 'data') as $class) {
        $state = $this->runNative(array('collector' => 'bulk', 'entrypoint' => true, 'class' => $class));
        expect($state['result'])->toBeTrue();
        $queries = array_column($state['calls'], 1);
        foreach (array('automation_graph_rule_items' => 'all', 'plugin_config' => 'plugins', 'user_auth' => 'auth') as $table => $group) {
            expect(in_array('SELECT * FROM ' . $table, $queries, true))->toBe($class === 'all' || $class === $group, $class . ':' . $table);
        }
    }
    $failed = $this->runNative(array('collector' => 'bulk', 'entrypoint' => true, 'class' => 'plugins', 'failure' => 'read-plugin_config'));
    expect($failed['result'])->toBeFalse();
    self::assertContains('on', $failed['sync']);
});
