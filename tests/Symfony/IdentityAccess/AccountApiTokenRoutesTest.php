<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\IdentityAccess\AccountApiTokenRoutes;

use Kadupul\IdentityAccess\Application\Command\ApiTokenRefusal;
use Kadupul\IdentityAccess\Application\Command\ConfirmPassword;
use Kadupul\IdentityAccess\Application\Port\AccountLockoutFailure;
use Kadupul\IdentityAccess\Application\Port\AccountLockoutStatus;
use Kadupul\IdentityAccess\Application\Port\ApiTokenStore;
use Kadupul\IdentityAccess\Application\Port\LocalPasswordAccount;
use Kadupul\IdentityAccess\Application\Port\PasswordCredentialStore;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\AuditTrail;
use Kadupul\IdentityAccess\Contract\AuthenticatedAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\IdentityAccess\Domain\ApiToken\ApiToken;
use Kadupul\IdentityAccess\Domain\ApiToken\ApiTokenSecret;
use Kadupul\IdentityAccess\Domain\CredentialGeneration;
use Kadupul\IdentityAccess\Domain\User;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

// The account page for API tokens, through the kernel, with its ports replaced.

const USER = 19;
const PASSWORD = 'correct horse';
const PAGE = '/account/api-tokens';
const REVOKE = '/account/api-tokens/41/revoke';

beforeEach(function (): void {
    $this->actor = new Actor(USER, 'viewer_alice');
    $this->hasRealm = true;
    $this->accountRealm = 0;
    $this->storedHash = password_hash(PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]);
    $this->added = [];
    $this->revoked = [];
    $this->failures = 0;
    $this->generation = str_repeat('c', 64);
    $this->lockoutLimit = 5;
    $this->afterRead = null;
    $this->address = null;
    $this->storeResult = 41;
    $this->storeFailure = null;
    $this->listed = [];
    $this->locale = null;
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');

    $access = $this->createStub(AuthenticatedAccess::class);
    $access->method('authenticatedActor')->willReturnCallback(fn(): ?Actor => $this->actor);
    $container->set(AuthenticatedAccess::class, $access);
    $realms = $this->createStub(RealmAccessChecker::class);
    $realms->method('hasRealm')->willReturnCallback(fn(int $actorId, int $realm): bool => $actorId === USER && $realm === 20 && $this->hasRealm);
    $container->set(RealmAccessChecker::class, $realms);

    $accounts = $this->createStub(PasswordCredentialStore::class);
    $accounts->method('findAccountById')->willReturnCallback(function (int $id): LocalPasswordAccount {
        $generation = CredentialGeneration::fromHex($this->generation);
        $account = new LocalPasswordAccount(new User(id: $id, username: 'viewer_alice', accountRealm: $this->accountRealm, credentialGeneration: $generation), $this->storedHash, false, $generation);
        if ($this->afterRead !== null) {
            ($this->afterRead)();
        }

        return $account;
    });
    $container->set(PasswordCredentialStore::class, $accounts);
    $status = $this->createStub(AccountLockoutStatus::class);
    $status->method('failureLimit')->willReturnCallback(fn(): int => $this->lockoutLimit);
    $container->set(AccountLockoutStatus::class, $status);
    $failure = $this->createStub(AccountLockoutFailure::class);
    $failure->method('find')->willReturn(['id' => USER, 'enabled' => 'on', 'locked' => '']);
    $failure->method('increment')->willReturnCallback(function (): void {
        ++$this->failures;
    });
    $failure->method('recordAudit')->willReturnCallback(function (string $username, mixed $id, string $address): void {
        $this->address = $address;
    });
    $container->set(AccountLockoutFailure::class, $failure);
    $container->set(AuditTrail::class, $this->createStub(AuditTrail::class));
    $container->get('cache.login_rate_limiter')->clear();

    $tokens = $this->createStub(ApiTokenStore::class);
    $tokens->method('add')->willReturnCallback(function (int $userId, string $name, string $hash, CredentialGeneration $generation, int $now, int $expires): int|ApiTokenRefusal {
        if (is_int($this->storeResult)) {
            $this->added[] = [$userId, $name, $hash, $expires - $now];
        }

        return $this->storeResult;
    });
    $tokens->method('forUser')->willReturnCallback(fn(int $userId): array => $this->storeFailure !== null ? throw $this->storeFailure : ($userId === USER ? $this->listed : []));
    $tokens->method('revoke')->willReturnCallback(function (int $userId, int $tokenId): bool {
        if ($this->storeFailure !== null) {
            throw $this->storeFailure;
        }
        $this->revoked[] = [$userId, $tokenId];

        return $tokenId === 41;
    });
    $container->set(ApiTokenStore::class, $tokens);

    // The page layout reads its settings here.
    $settings = new \PDO('sqlite::memory:');
    $settings->exec('CREATE TABLE settings (name TEXT PRIMARY KEY, value TEXT)');
    $settings->exec('CREATE TABLE plugin_config (id INTEGER PRIMARY KEY, directory TEXT)');
    $settings->exec("INSERT INTO settings VALUES ('i18n_language_support', '1'), ('i18n_default_language', 'en-US')");
    $database = $this->createStub(DatabaseConnection::class);
    $database->method('get')->willReturn($settings);
    $container->set(DatabaseConnection::class, $database);
    $locale = $this->createStub(LocalePreference::class);
    $locale->method('preferredLocale')->willReturnCallback(fn(): ?string => $this->locale);
    $container->set(LocalePreference::class, $locale);
    $configuration = $this->createStub(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1, 'url_path' => '/', 'proxy_headers' => ['HTTP_X_FORWARDED_FOR'], 'proxy_trusted_addresses' => ['192.0.2.10']]);
    $container->set(LegacyConfiguration::class, $configuration);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

test('the page lists the tokens of the account', function (): void {
    $generation = CredentialGeneration::fromHex(str_repeat('c', 64));
    $this->listed = [
        new ApiToken(41, USER, 'nightly <export>', $generation, 1_800_000_000, 1_800_086_400, null, null),
        new ApiToken(40, USER, 'backup', $generation, 1_700_000_000, 1_700_086_400, 1_700_000_060, null),
    ];

    $response = send('GET', PAGE);
    $page = page($response);

    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Cache-Control'))->toBe('no-store, private')
        ->and(texts($page, 'tbody th'))->toBe(['nightly <export>', 'backup'])
        ->and(array_map(static fn(\Dom\Element $form): ?string => $form->getAttribute('action'), iterator_to_array($page->querySelectorAll('tbody form'), false)))->toBe([REVOKE, '/account/api-tokens/40/revoke'])
        ->and(texts($page, 'tbody tr:first-child td:nth-child(4)'))->toBe(['Never'])
        ->and(texts($page, 'tbody tr:last-child td time'))->toHaveCount(3)
        ->and((string) send('HEAD', PAGE)->getContent())->toBe('');
});

test('a created token is shown once and only its hash is stored', function (): void {
    $response = create(['name' => ' backup ', 'days' => '30']);
    $value = texts(page($response), '#api-token')[0];

    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Cache-Control'))->toBe('no-store, private')
        ->and($this->added)->toBe([[USER, 'backup', ApiTokenSecret::tryParse($value)?->hash(), 30 * 86400]])
        ->and((string) send('GET', PAGE)->getContent())->not->toContain($value);
});

dataset('refused forms', function (): iterable {
    yield 'no name' => [['name' => ''], 'Enter a name of up to 100 characters.'];
    foreach (['none' => '', 'zero' => '0', 'too many' => '366', 'fraction' => '1.5', 'exponent' => '1e2', 'signed' => '+5', 'line end' => "5\n", 'huge' => '99999999999999999999'] as $case => $days) {
        yield 'days ' . $case => [['days' => $days], 'Enter a number of days from 1 to 365.'];
    }
    yield 'name in use' => [[], 'You already have a token with this name.', ApiTokenRefusal::NameTaken];
    yield 'too many tokens' => [[], 'You already have 20 active tokens. Revoke one first.', ApiTokenRefusal::Limit];
});

test('a refused form says why and creates nothing', function (array $fields, string $message, ?ApiTokenRefusal $refusal = null): void {
    $this->storeResult = $refusal ?? 41;
    $response = create($fields);
    $page = page($response);

    expect($response->getStatusCode())->toBe(422)
        ->and(texts($page, '[role=alert]'))->toBe([$message])
        ->and($page->querySelector('#api-token-name')?->getAttribute('value'))->toBe($fields['name'] ?? 'backup')
        ->and((string) $response->getContent())->not->toContain(PASSWORD)
        ->and($this->added)->toBe([]);
})->with('refused forms');

test('the password is asked for and a wrong one counts toward the lockout', function (string $password, int $failures): void {
    $response = create(['current_password' => $password]);

    expect($response->getStatusCode())->toBe(422)
        ->and(texts(page($response), '[role=alert]'))->toBe(['Your current password is not correct. Please try again.'])
        ->and($this->failures)->toBe($failures)
        ->and($this->added)->toBe([]);
})->with(['wrong' => ['guess', 1], 'not filled in' => ['', 0]]);

test('an account without a local password asks an administrator', function (int $realm, string $hash): void {
    $token = csrf(PAGE);
    $this->accountRealm = $realm;
    $this->storedHash = $hash;
    $page = send('GET', PAGE);
    $response = create([], $token);

    expect((string) $page->getContent())->toContain('Ask your administrator to create a token for this account.')
        ->and(page($page)->querySelector('#api-token-password'))->toBeNull()
        ->and($response->getStatusCode())->toBe(422)
        ->and([$this->added, $this->failures])->toBe([[], 0]);
})->with(['directory account' => [3, 'x'], 'no stored password' => [0, '']]);

test('an account that loses its local password while it answers is refused', function (): void {
    $confirm = $this->kernel->getContainer()->get('test.service_container')->get(ConfirmPassword::class);
    $this->accountRealm = 3;

    expect($confirm(USER, PASSWORD, '192.0.2.1'))->toBeNull()
        ->and($this->failures)->toBe(0);
});

test('a password that is replaced while it is confirmed issues nothing', function (): void {
    $token = csrf(PAGE);
    $reads = 0;
    // The second read is the one the password is checked against.
    $this->afterRead = function () use (&$reads): void {
        if (++$reads === 2) {
            $this->generation = str_repeat('d', 64);
        }
    };
    $response = create([], $token);

    expect($response->getStatusCode())->toBe(422)
        ->and(texts(page($response), '[role=alert]'))->toBe(['Your current password is not correct. Please try again.'])
        ->and($reads)->toBeGreaterThan(2)
        ->and($this->added)->toBe([]);
});

test('an old password read together with a new generation issues nothing', function (): void {
    $token = csrf(PAGE);
    $reads = 0;
    $this->afterRead = function () use (&$reads): void {
        // The confirming read finds the old hash and the new generation; every later read finds both new.
        match (++$reads) {
            1 => $this->generation = str_repeat('d', 64),
            2 => $this->storedHash = 'replaced',
            default => null,
        };
    };
    $response = create([], $token);

    expect($response->getStatusCode())->toBe(422)
        ->and([$this->added, $this->failures])->toBe([[], 0]);
});

test('guesses are limited when the lockout is turned off', function (): void {
    $this->lockoutLimit = 0;
    for ($guess = 1; $guess <= 5; ++$guess) {
        expect(create(['current_password' => 'guess'])->getStatusCode())->toBe(422);
    }
    $response = create([]);

    expect($response->getStatusCode())->toBe(429)
        ->and(texts(page($response), '[role=alert]')[0])->toStartWith('Too many login attempts. Wait ')
        ->and([$this->added, $this->failures])->toBe([[], 0]);
});

test('the right password starts the count again', function (): void {
    for ($round = 1; $round <= 2; ++$round) {
        for ($guess = 1; $guess <= 4; ++$guess) {
            create(['current_password' => 'guess']);
        }
        expect(create([])->getStatusCode())->toBe(200);
    }
});

test('a wrong password is recorded with the address behind the proxy', function (): void {
    $token = csrf(PAGE);
    send('POST', PAGE, ['_token' => $token, 'name' => 'backup', 'days' => '30', 'current_password' => 'guess'], ['REMOTE_ADDR' => '192.0.2.10', 'HTTP_X_FORWARDED_FOR' => '198.51.100.7']);

    expect($this->address)->toBe('198.51.100.7');
});

test('revoking is confirmed only for a token that was revoked', function (int $id, string $location): void {
    $this->listed = [new ApiToken(41, USER, 'backup', CredentialGeneration::fromHex(str_repeat('c', 64)), 1_800_000_000, 1_800_086_400, null, null)];
    $response = send('POST', '/account/api-tokens/' . $id . '/revoke', ['_token' => csrf(REVOKE)]);

    expect($response->getStatusCode())->toBe(303)
        ->and($response->headers->get('Location'))->toBe($location)
        ->and($this->revoked)->toBe([[USER, $id]]);
})->with(['own' => [41, PAGE . '?revoked=1'], 'any other' => [42, PAGE]]);

test('the page confirms a revoked token', function (): void {
    expect((string) send('GET', PAGE . '?revoked=1')->getContent())->toContain('<output>The token was revoked.</output>')
        ->and((string) send('GET', PAGE . '?revoked[]=1')->getContent())->not->toContain('The token was revoked.');
});

test('a change needs a form of this site, the account and its realm', function (string $uri, int $refused): void {
    $this->listed = [new ApiToken(41, USER, 'backup', CredentialGeneration::fromHex(str_repeat('c', 64)), 1_800_000_000, 1_800_086_400, null, null)];
    $fields = ['name' => 'backup', 'days' => '30', 'current_password' => PASSWORD];
    $token = csrf($uri);

    expect(send('POST', $uri, $fields)->getStatusCode())->toBe($refused, 'missing token')
        ->and(send('POST', $uri, ['_token' => [$token]] + $fields)->getStatusCode())->toBe($refused, 'array token')
        ->and(send('POST', $uri, ['_token' => $token] + $fields, ['HTTP_ORIGIN' => 'https://other.example.test', 'HTTP_SEC_FETCH_SITE' => 'cross-site'])->getStatusCode())->toBe($refused, 'other site');
    $this->hasRealm = false;
    expect(send('POST', $uri, ['_token' => $token] + $fields)->getStatusCode())->toBe(403)
        ->and(send('GET', PAGE)->getStatusCode())->toBe(403);
    $this->actor = null;
    expect(send('POST', $uri, ['_token' => $token] + $fields)->getStatusCode())->toBe(401)
        ->and(send('GET', PAGE)->getStatusCode())->toBe(401)
        ->and([$this->added, $this->revoked, $this->failures])->toBe([[], [], 0]);
})->with(['create' => [PAGE, 422], 'revoke' => [REVOKE, 403]]);

test('array fields are refused', function (string $field): void {
    expect(create([$field => ['x']])->getStatusCode())->toBe(400)
        ->and([$this->added, $this->failures])->toBe([[], 0]);
})->with(['name', 'days', 'current_password']);

test('a store that is down is a 503 without detail', function (): void {
    $this->listed = [new ApiToken(41, USER, 'backup', CredentialGeneration::fromHex(str_repeat('c', 64)), 1_800_000_000, 1_800_086_400, null, null)];
    $token = csrf(REVOKE);
    $this->storeFailure = new \RuntimeException('private detail');

    foreach ([send('GET', PAGE), send('POST', REVOKE, ['_token' => $token])] as $response) {
        expect([$response->getStatusCode(), $response->headers->get('Retry-After'), $response->getContent()])->toBe([503, '30', 'API tokens are unavailable. Try again later.']);
    }
});

test('the page follows the language of the account', function (): void {
    $this->locale = 'fr-FR';

    expect((string) send('GET', PAGE, cookies: ['Cacti' => 'test-session-cookie-value-123456'])->getContent())->toContain("Jetons d&#039;API");
});

/**
 * @param array<string, mixed> $parameters
 * @param array<string, string> $server
 * @param array<string, string> $cookies
 */
function send(string $method, string $uri, array $parameters = [], array $server = [], array $cookies = []): Response
{
    $server += ['HTTP_HOST' => 'example.test'] + ($method === 'POST' ? ['HTTP_ORIGIN' => 'https://example.test', 'HTTP_SEC_FETCH_SITE' => 'same-origin'] : []);

    return test()->kernel->handle(Request::create('https://example.test' . $uri, $method, $parameters, $cookies, [], $server));
}

/** @param array<string, mixed> $fields */
function create(array $fields, ?string $token = null): Response
{
    return send('POST', PAGE, $fields + ['_token' => $token ?? csrf(PAGE), 'name' => 'backup', 'days' => '30', 'current_password' => PASSWORD]);
}

function csrf(string $action): string
{
    return page(send('GET', PAGE))->querySelector('form[action="' . $action . '"] input[name=_token]')?->getAttribute('value') ?? test()->fail('No form for ' . $action);
}

function page(Response $response): \Dom\HTMLDocument
{
    return \Dom\HTMLDocument::createFromString((string) $response->getContent(), LIBXML_NOERROR);
}

/** @return list<string> */
function texts(\Dom\HTMLDocument $page, string $selector): array
{
    return array_map(static fn(\Dom\Element $element): string => trim((string) $element->textContent), iterator_to_array($page->querySelectorAll($selector), false));
}
