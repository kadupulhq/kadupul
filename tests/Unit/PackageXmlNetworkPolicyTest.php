<?php

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

test('every package XML parse site explicitly denies network access', function () {
    $parser = (new PhpParser\ParserFactory())->createForNewestSupportedVersion();
    $calls = array();
    // lib/import.php reads packages through the verifier, which parses them only after the signature verifies.
    foreach (array('/lib/import.php', '/src/Platform/Infrastructure/Package/VerifiedPackage.php') as $file) {
        $nodes = $parser->parse(file_get_contents(dirname(__DIR__, 2) . $file));
        $calls = array_merge($calls, (new PhpParser\NodeFinder())->find($nodes, static function ($node) {
            return $node instanceof PhpParser\Node\Expr\FuncCall && $node->name instanceof PhpParser\Node\Name && strtolower($node->name->toString()) === 'simplexml_load_string';
        }));
    }
    expect($calls)->not->toBeEmpty();
    foreach ($calls as $call) {
        expect($call->args)->toHaveCount(3)
            ->and($call->args[2]->value)->toBeInstanceOf(PhpParser\Node\Expr\ConstFetch::class)
            ->and($call->args[2]->value->name->toString())->toBe('LIBXML_NONET');
    }
});

// Signed DOCTYPE and malformed packages are covered by tests/Symfony/PackageVerifierTest.php.
test('production package details refuse unsigned valid malformed and external DTD documents without parsing or network access', function ($xml) {
    $listener = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
    expect($listener)->not->toBeFalse();
    $address = stream_socket_get_name($listener, false);
    $xml = str_replace('LISTENER', $address, $xml);
    $dir = sys_get_temp_dir() . '/package-xml-native-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    file_put_contents($dir . '/package.xml.gz', gzencode($xml));
    try {
        $report = packageXmlNativeRun('xml', $this->getTestResultObject()->getCodeCoverage(), $dir, $dir . '/package.xml.gz');
        $read = array($listener);
        $write = $except = null;
        expect($report['result'])->toBe(array())
            ->and(stream_select($read, $write, $except, 0))->toBe(0)
            ->and($report['logs'])->toContain('FATAL: The package signature line is missing, repeated or malformed.');
    } finally {
        fclose($listener);
        foreach (glob($dir . '/*') as $file) {
            unlink($file);
        } rmdir($dir);
    }
})->with(array(
    '<package><info><name>Fixture</name></info></package>',
    '<package><info>',
    '<!DOCTYPE package SYSTEM "http://LISTENER/external.dtd"><package><info><name>Fixture</name></info></package>',
));

test('production package details need the package to declare the key that signed it', function () {
    $key = openssl_pkey_new(array('private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
    $other = openssl_pkey_new(array('private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA));
    expect($key)->not->toBeFalse()->and($other)->not->toBeFalse();
    $pem = static fn($pair) => trim(openssl_pkey_get_details($pair)['key']);
    // Signed the way kadupul:package:sign signs: over the document with its signature line blank.
    $package = static function ($declared) use ($key) {
        $document = "<xml>\n   <info><name>Fixture</name></info>\n   <publickey>" . base64_encode($declared . "\n") . "</publickey>\n   <signature></signature>\n</xml>\n";
        expect(openssl_sign($document, $signature, $key, OPENSSL_ALGO_SHA256))->toBeTrue();

        return gzencode(str_replace('<signature></signature>', '<signature>' . base64_encode($signature) . '</signature>', $document));
    };
    $dir = sys_get_temp_dir() . '/package-xml-native-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    file_put_contents($dir . '/anchor.pem', $pem($key));
    try {
        // With the signing key trusted and declared, the production reader returns the package's details.
        file_put_contents($dir . '/package.xml.gz', $package($pem($key)));
        $report = packageXmlNativeRun('xml', null, $dir, $dir . '/package.xml.gz', $dir . '/anchor.pem');
        expect($report['result']['name'])->toBe('Fixture')
            ->and($report['result']['public_key'])->toBe($pem($key) . "\n")
            ->and($report['logs'])->toBe(array('NOTE: File is Signed Correctly'));

        // The same trusted signature over a document that names another key is refused after it verified.
        file_put_contents($dir . '/package.xml.gz', $package($pem($other)));
        $report = packageXmlNativeRun('xml', $this->getTestResultObject()->getCodeCoverage(), $dir, $dir . '/package.xml.gz', $dir . '/anchor.pem');
        expect($report['result'])->toBe(array())
            ->and($report['logs'])->toBe(array('NOTE: File is Signed Correctly', 'FATAL: The package does not declare the key that signed it.'));

        // Without the test anchor the built-in keys do not verify either package.
        $report = packageXmlNativeRun('xml', null, $dir, $dir . '/package.xml.gz');
        expect($report['result'])->toBe(array())
            ->and($report['logs'])->toBe(array('FATAL: File has been Tampered with, or is not signed by a built-in trusted key.'));
    } finally {
        foreach (glob($dir . '/*') as $file) {
            unlink($file);
        } rmdir($dir);
    }
});

test('production package reader logs a package it cannot open and reads one within the limit', function () {
    $dir = sys_get_temp_dir() . '/package-xml-native-' . bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    file_put_contents($dir . '/package.xml.gz', gzencode('<package/>'));
    try {
        $report = packageXmlNativeRun('read', $this->getTestResultObject()->getCodeCoverage(), $dir, $dir . '/missing.xml.gz');
        expect($report['result'])->toBeFalse()
            ->and($report['logs'])->toBe(array('FATAL: Unable to open Kadupul Package ' . $dir . '/missing.xml.gz'));
        $report = packageXmlNativeRun('read', null, $dir, $dir . '/package.xml.gz');
        expect($report['result'])->toBe('<package/>')->and($report['logs'])->toBe(array());
    } finally {
        foreach (glob($dir . '/*') as $file) {
            unlink($file);
        } rmdir($dir);
    }
});

test('production friendly-name lookup preserves each table column type label and escaping', function () {
    $report = packageXmlNativeRun('names', $this->getTestResultObject()->getCodeCoverage());
    foreach ($report['result'] as $type => $names) {
        if (!is_array($names)) {
            continue;
        }
        expect($names)->toBe(array('&lt;' . $type . '&gt;', '(<em>' . $type . '</em>) &lt;' . $type . '&gt;'));
    }
    expect($report['result']['archive'])->toBe('')->and($report['result']['invalid'])->toBe('Unknown Field')->and($report['result']['custom'])->toBe('&lt;custom&gt;');
});

test('production host-template import preserves both associations and rejection preview and cache boundaries', function ($mode) {
    $report = packageXmlNativeRun($mode, $this->getTestResultObject()->getCodeCoverage());
    $expected = $mode === 'host' ? array(array(7, 11)) : array();
    expect($report['result']['returned'])->toBe($mode !== 'invalid')
        ->and($report['result']['graphs'])->toBe($expected)
        ->and($report['result']['queries'])->toBe($mode === 'host' ? array(array(7, 12)) : array());
})->with(array('host', 'preview', 'invalid', 'uncached', 'empty'));

function packageXmlNativeRun($mode, $coverage, $directory = null, $package = '', $anchor = '')
{
    $owned = $directory === null;
    $directory = $directory ?? sys_get_temp_dir() . '/package-native-coverage-' . bin2hex(random_bytes(8));
    if ($owned) {
        mkdir($directory, 0700);
    }
    try {
        $environment = getenv();
        if ($coverage !== null) {
            $environment['PACKAGE_XML_COVERAGE_DIRECTORY'] = $directory;
        }
        $process = proc_open(array(PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'pcov.directory=/', '-d', 'pcov.exclude=~/(include/vendor|tests)/~', dirname(__DIR__) . '/Fixtures/package-xml-native.php', $mode, $package, $anchor), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, null, $environment);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        expect(proc_close($process))->toBe(0)->and($stderr)->toBe('');
        if ($coverage !== null) {
            $reports = glob($directory . '/*.coverage');
            expect($reports)->toHaveCount(1);
            $coverage->merge(unserialize(file_get_contents($reports[0])));
        }
        return json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
    } finally {
        if ($owned) {
            foreach (glob($directory . '/*') as $file) {
                unlink($file);
            } rmdir($directory);
        }
    }
}
