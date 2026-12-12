<?php

$globalPath = __DIR__ . '/../../include/global.php';

test('global.php GET deny-list covers state-mutating actions', function () use ($globalPath) {
    $source = file_get_contents($globalPath);
    $actions = array('save', 'delete', 'remove', 'purge', 'disable', 'enable',
        'install', 'uninstall', 'moveup', 'movedown', 'kill', 'clear');
    foreach ($actions as $action) {
        expect($source)->toContain("'" . $action . "'");
    }
});
