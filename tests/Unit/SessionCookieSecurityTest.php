<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
// SPDX-License-Identifier: GPL-3.0-or-later

use Kadupul\IdentityAccess\Infrastructure\Legacy\SessionCookieSecurity;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/src/IdentityAccess/Infrastructure/Legacy/SessionCookieSecurity.php';

/**
 * The image states its cookie policy in KADUPUL_SESSION_COOKIE_SECURE. "1"
 * forces the Secure flag, any other value or none leaves it to the request.
 * The session and remember-me cookies of both the legacy pages and the
 * Symfony authentication code take their flag from this one class; the
 * second test reads the Set-Cookie headers the two stacks really send.
 */
final class SessionCookieSecurityTest extends TestCase
{
    private string|false $previous;

    protected function setUp(): void
    {
        $this->previous = getenv(SessionCookieSecurity::VARIABLE);
    }

    protected function tearDown(): void
    {
        $this->previous === false ? putenv(SessionCookieSecurity::VARIABLE) : putenv(SessionCookieSecurity::VARIABLE . '=' . $this->previous);
    }

    private function setPolicy(?string $value): void
    {
        $value === null ? putenv(SessionCookieSecurity::VARIABLE) : putenv(SessionCookieSecurity::VARIABLE . '=' . $value);
    }

    /** @return array<string, array{?string, bool, bool}> policy, request is HTTPS, expected flag */
    public static function states(): array
    {
        return [
            'forced, plain request' => ['1', false, true],
            'forced, HTTPS request' => ['1', true, true],
            'not forced, plain request' => ['0', false, false],
            'not forced, HTTPS request' => ['0', true, true],
            'unset (source install), plain request' => [null, false, false],
            'unset (source install), HTTPS request' => [null, true, true],
            'unrecognised value is not forced' => ['yes', false, false],
        ];
    }

    #[DataProvider('states')]
    public function testFlagFollowsThePolicyAndTheRequest(?string $policy, bool $https, bool $expected): void
    {
        $this->setPolicy($policy);
        self::assertSame($expected, SessionCookieSecurity::isSecure($https));
        self::assertSame($expected, SessionCookieSecurity::forServer($https ? ['HTTPS' => 'on'] : []));
    }

    public function testServerVariablesAreReadTheWayTheLegacyCodeDid(): void
    {
        $this->setPolicy(null);
        self::assertFalse(SessionCookieSecurity::forServer(['HTTPS' => 'off']));
        self::assertFalse(SessionCookieSecurity::forServer(['HTTPS' => '']));
        self::assertTrue(SessionCookieSecurity::forServer(['HTTPS' => '1']));
    }

    /** @return array<string, string> the Set-Cookie header of each cookie, by name */
    private function cookies(string $stack, ?string $policy, bool $https): array
    {
        $root = dirname(__DIR__, 2);
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($probe);
        $port = (int) substr(stream_socket_get_name($probe, false), strrpos(stream_socket_get_name($probe, false), ':') + 1);
        fclose($probe);
        $environment = array_filter(getenv(), static fn(string $name): bool => $name !== SessionCookieSecurity::VARIABLE, ARRAY_FILTER_USE_KEY);
        if ($policy !== null) {
            $environment[SessionCookieSecurity::VARIABLE] = $policy;
        }
        $server = proc_open(
            [PHP_BINARY, '-d', 'output_buffering=4096', '-S', '127.0.0.1:' . $port, $root . '/tests/Fixtures/session-cookie-security-router.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            $root,
            $environment,
        );
        self::assertIsResource($server);
        try {
            $context = stream_context_create(['http' => ['header' => $https ? "X-Fixture-Https: on\r\n" : '', 'ignore_errors' => true, 'timeout' => 5]]);
            $body = false;
            for ($attempt = 0; $attempt < 50 && $body === false; $attempt++) {
                $body = @file_get_contents('http://127.0.0.1:' . $port . '/?stack=' . $stack, false, $context);
                $body === false && usleep(100000);
            }
            self::assertSame('done', $body, 'the router answered');
            $cookies = [];
            foreach ($http_response_header as $header) {
                if (stripos($header, 'Set-Cookie:') === 0) {
                    $cookies[explode('=', trim(substr($header, 11)), 2)[0]] = $header;
                }
            }

            return $cookies;
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
    }

    /** @return array<string, array{string, list<string>, ?string, bool, bool}> */
    public static function stacks(): array
    {
        $cases = [];
        foreach (['legacy' => ['Cacti', 'cacti_remembers'], 'symfony' => ['Cacti']] as $stack => $names) {
            foreach (self::states() as $label => [$policy, $https, $expected]) {
                if ($label === 'unrecognised value is not forced') {
                    continue;
                }
                $cases[$stack . ': ' . $label] = [$stack, $names, $policy, $https, $expected];
            }
        }

        return $cases;
    }

    /** @param list<string> $names */
    #[DataProvider('stacks')]
    public function testEachStackSendsItsCookiesWithTheExpectedFlag(string $stack, array $names, ?string $policy, bool $https, bool $expected): void
    {
        $cookies = $this->cookies($stack, $policy, $https);
        foreach ($names as $name) {
            self::assertArrayHasKey($name, $cookies, implode(' | ', $cookies));
            self::assertSame($expected, (bool) preg_match('/;\s*secure(;|$)/i', $cookies[$name]), $cookies[$name]);
            self::assertStringContainsString('HttpOnly', $cookies[$name]);
        }
    }
}
