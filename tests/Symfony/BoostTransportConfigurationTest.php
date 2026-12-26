<?php

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace Kadupul\Tests\BoostTransportConfiguration;

use Kadupul\Kernel;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

// The Doctrine transport connects to the installation database when it is
// built, so the default DSN is read from the compiled definition instead.

const DSN_VARIABLE = 'KADUPUL_BOOST_TRANSPORT_DSN';

beforeEach(function (): void {
    $this->kernel = null;
    $this->previousGetenv = false;
    $this->hadEnv = false;
    $this->previousEnv = null;
    $this->hadServer = false;
    $this->previousServer = null;
    $this->previousGetenv = getenv(DSN_VARIABLE);
    $this->hadEnv = array_key_exists(DSN_VARIABLE, $_ENV);
    $this->previousEnv = $_ENV[DSN_VARIABLE] ?? null;
    $this->hadServer = array_key_exists(DSN_VARIABLE, $_SERVER);
    $this->previousServer = $_SERVER[DSN_VARIABLE] ?? null;
    setDsn(null);
});

afterEach(function (): void {
    $this->kernel?->shutdown();
    if (false === $this->previousGetenv) {
        putenv(DSN_VARIABLE);
    } else {
        putenv(DSN_VARIABLE . '=' . $this->previousGetenv);
    }
    if ($this->hadEnv) {
        $_ENV[DSN_VARIABLE] = $this->previousEnv;
    } else {
        unset($_ENV[DSN_VARIABLE]);
    }
    if ($this->hadServer) {
        $_SERVER[DSN_VARIABLE] = $this->previousServer;
    } else {
        unset($_SERVER[DSN_VARIABLE]);
    }
});

test('boost transport defaults to doctrine and honours dsn', function (): void {
    $container = compiledContainer();

    $dsn = $container->resolveEnvPlaceholders(
        $container->getDefinition('messenger.transport.boost')->getArguments()[0],
        true,
    );
    expect($dsn)->toBe('doctrine://local?queue_name=boost&table_name=kadupul_messenger_messages&auto_setup=false&redeliver_timeout=15600');

    setDsn('in-memory://');
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    expect($this->kernel->getContainer()->get('test.service_container')->get('messenger.transport.boost'))->toBeInstanceOf(InMemoryTransport::class);
});

test('boost transport does not retry', function (): void {
    $retries = compiledContainer()
        ->getDefinition('messenger.retry.multiplier_retry_strategy.boost')
        ->getArguments()[0];

    expect($retries)->toBe(0);
});

function compiledContainer(): ContainerBuilder
{
    $kernel = new Kernel('test', true);
    (new \ReflectionMethod($kernel, 'initializeBundles'))->invoke($kernel);
    $container = (new \ReflectionMethod($kernel, 'buildContainer'))->invoke($kernel);
    $container->compile();

    return $container;
}

function setDsn(?string $dsn): void
{
    if (null === $dsn) {
        putenv(DSN_VARIABLE);
        unset($_ENV[DSN_VARIABLE], $_SERVER[DSN_VARIABLE]);

        return;
    }
    putenv(DSN_VARIABLE . '=' . $dsn);
    $_ENV[DSN_VARIABLE] = $dsn;
    $_SERVER[DSN_VARIABLE] = $dsn;
}
