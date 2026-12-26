<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\Alerting\Infrastructure\AlertingPagesRoutes;

use Kadupul\Alerting\Application\AlertingConfiguration;
use Kadupul\Alerting\Application\Port\AlertingSettings;
use Kadupul\Alerting\Application\Port\IncidentAccess;
use Kadupul\Alerting\Application\Port\IncidentCatalog;
use Kadupul\Alerting\Application\Port\IncidentStore;
use Kadupul\Alerting\Application\Port\RateSource;
use Kadupul\Alerting\Application\Port\RuleAccess;
use Kadupul\Alerting\Application\Port\RuleCatalog;
use Kadupul\Alerting\Application\Port\RuleStore;
use Kadupul\Alerting\Application\Query\AcknowledgeOutcome;
use Kadupul\Alerting\Application\Query\AlertingAccessDenied;
use Kadupul\Alerting\Application\ReadModel\IncidentDetail;
use Kadupul\Alerting\Application\ReadModel\IncidentPage;
use Kadupul\Alerting\Application\ReadModel\IncidentView;
use Kadupul\Alerting\Application\ReadModel\NotificationView;
use Kadupul\Alerting\Application\ReadModel\RulePage;
use Kadupul\Alerting\Application\ReadModel\RuleView;
use Kadupul\Alerting\Application\ReadModel\SeriesView;
use Kadupul\Alerting\Application\Rule\RuleDefinition;
use Kadupul\Alerting\Application\Rule\RuleSubmissionRefused;
use Kadupul\Alerting\Domain\Incident\Incident;
use Kadupul\Alerting\Domain\Incident\IncidentStatus;
use Kadupul\Alerting\Domain\Rule\BaselineDirection;
use Kadupul\Alerting\Domain\Rule\BaselineRule;
use Kadupul\Alerting\Domain\Rule\Comparator;
use Kadupul\Alerting\Domain\Rule\ThresholdRule;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\IdentityAccess\Contract\LocalePreference;
use Kadupul\Kernel;
use Kadupul\Platform\Contract\DatabaseConnection;
use Kadupul\Platform\Contract\LegacyConfiguration;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

// The rule and incident routes through the kernel with their ports replaced.
// Every catalog and store call is recorded, so a refusal can be shown to
// have happened before any of them.

const NOW = 1_800_000_000;
/** A valid threshold rule on the visible series, as the form posts it. */
const RULE = ['kind' => 'threshold', 'local_data_id' => '101', 'rrd_name' => 'traffic_in', 'for_cycles' => '1', 'comparator' => 'gt', 'trigger_threshold' => '90', 'clear_threshold' => '80', 'baseline_direction' => 'both', 'baseline_min_samples' => '4'];

beforeEach(function (): void {
    $this->actor = null;
    $this->denial = null;
    $this->readFailure = null;
    $this->reads = [];
    $this->writes = [];
    $this->enabled = true;
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    $this->actor = new Actor(42, 'operator');
    $console = $this->createStub(ConsoleAccess::class);
    $console->method('consoleActor')->willReturnCallback(fn(): ?Actor => $this->actor);
    $container->set(ConsoleAccess::class, $console);
    foreach ([RuleAccess::class, IncidentAccess::class] as $port) {
        $access = $this->createStub($port);
        $access->method('authorize')->willReturnCallback(fn(): Actor => $this->denial !== null ? throw $this->denial : $this->actor);
        $container->set($port, $access);
    }

    $rule = new RuleView(7, 101, 'traffic_in', true, 'Core <router>', new ThresholdRule(Comparator::GreaterThan, 90.0, 80.0, 2), null, 'rev-7', 3);
    $rules = $this->createStub(RuleCatalog::class);
    $rules->method('page')->willReturnCallback(function (int $actor, int $page) use ($rule): RulePage {
        $this->reads[] = 'rules.page';
        failRead();
        return new RulePage([$rule], 1, $page, 25);
    });
    $rules->method('find')->willReturnCallback(function (int $actor, int $id) use ($rule): ?RuleView {
        $this->reads[] = 'rules.find';
        failRead();
        return match ($id) {
            7 => $rule,
            9 => new RuleView(9, 101, 'traffic_in', true, null, new BaselineRule(3.0, 2.5, 0.25, 2, BaselineDirection::Above, 6), null, 'rev-9', null),
            // A stored row the domain refuses: it can still be opened, corrected or deleted.
            10 => new RuleView(10, 101, 'traffic_in', true, null, null, 'alert_rule 10: comparator is not one the rule form writes.', 'rev-10', null),
            default => null,
        };
    });
    $container->set(RuleCatalog::class, $rules);
    $incident = new IncidentView(3, new Incident(3, 7, IncidentStatus::Open, NOW - 600), new SeriesView($rule->localDataId, $rule->rrdName, $rule->seriesExists, $rule->device), 7, $rule, null);
    $incidents = $this->createStub(IncidentCatalog::class);
    $incidents->method('page')->willReturnCallback(function (int $actor, bool $active, int $page) use ($incident): IncidentPage {
        $this->reads[] = 'incidents.page';
        failRead();
        return new IncidentPage([$incident], 1, $page, 25, $active);
    });
    $incidents->method('find')->willReturnCallback(function (int $actor, int $id, int $now) use ($incident): ?IncidentDetail {
        $this->reads[] = 'incidents.find';
        failRead();
        if ($id === 5) {
            // Opened on data source 101 of a rule since moved where the actor cannot see.
            return new IncidentDetail(new IncidentView(5, new Incident(5, 8, IncidentStatus::Orphaned, NOW - 900, NOW - 60), new SeriesView(101, 'traffic_in', false, null), 8, null, null), []);
        }
        return $id === 3 ? new IncidentDetail($incident, [NotificationView::fromStored(1, 'opened', 'sending', 2, NOW - 600, NOW - 1, null, 'Mail server <refused>', NOW)]) : null;
    });
    $container->set(IncidentCatalog::class, $incidents);
    $this->ruleStore = $this->createMock(RuleStore::class);
    $container->set(RuleStore::class, $this->ruleStore);
    $this->incidentStore = $this->createMock(IncidentStore::class);
    $container->set(IncidentStore::class, $this->incidentStore);
    $settings = $this->createStub(AlertingSettings::class);
    $settings->method('current')->willReturnCallback(fn(): AlertingConfiguration => new AlertingConfiguration($this->enabled));
    $container->set(AlertingSettings::class, $settings);
    $rates = $this->createStub(RateSource::class);
    $rates->method('available')->willReturn(true);
    $container->set(RateSource::class, $rates);
    $configuration = $this->createStub(LegacyConfiguration::class);
    $configuration->method('values')->willReturn(['collector_id' => 1, 'url_path' => '/kadupul/']);
    $container->set(LegacyConfiguration::class, $configuration);
});

afterEach(function (): void {
    $this->kernel->shutdown();
});

dataset('routes', function (): iterable {
    yield 'rule list' => ['GET', '/alerting/rules'];
    yield 'rule create' => ['GET', '/alerting/rules/new'];
    yield 'rule create submit' => ['POST', '/alerting/rules/new'];
    yield 'rule edit' => ['GET', '/alerting/rules/7/edit'];
    yield 'rule edit submit' => ['POST', '/alerting/rules/7/edit'];
    yield 'rule delete' => ['GET', '/alerting/rules/7/delete'];
    yield 'rule delete submit' => ['POST', '/alerting/rules/7/delete'];
    yield 'incident list' => ['GET', '/alerting/incidents'];
    yield 'incident detail' => ['GET', '/alerting/incidents/3'];
    yield 'incident acknowledge' => ['POST', '/alerting/incidents/3/acknowledge'];
});

test('unauthenticated requests are refused before any read', function (string $method, string $uri): void {
    $this->actor = null;
    expectNoWrites();
    $response = request($method, $uri);
    expect($response->getStatusCode())->toBe(401)
        ->and($this->reads)->toBe([]);
})->with('routes');

test('requests without the realm are refused before any read', function (string $method, string $uri): void {
    $this->denial = new AlertingAccessDenied(false);
    expectNoWrites();
    $response = request($method, $uri);
    expect($response->getStatusCode())->toBe(403)
        ->and($this->reads)->toBe([])
        ->and((string) $response->getContent())->not->toContain('Core');
})->with('routes');

dataset('pages', function (): iterable {
    yield 'rule list' => ['/alerting/rules'];
    yield 'rule create' => ['/alerting/rules/new'];
    yield 'rule edit' => ['/alerting/rules/7/edit'];
    yield 'rule delete' => ['/alerting/rules/7/delete'];
    yield 'incident list' => ['/alerting/incidents'];
    yield 'incident list, all' => ['/alerting/incidents?status=all'];
    yield 'incident detail' => ['/alerting/incidents/3'];
});

test('granted actors see the pages with stored text escaped', function (string $uri): void {
    expectNoWrites();
    $response = request('GET', $uri);
    expect($response->getStatusCode())->toBe(200, (string) $response->getContent())
        ->and($response->headers->get('Cache-Control'))->toBe('no-store, private');
    $content = (string) $response->getContent();
    expect($content)->not->toContain('<router>')
        ->not->toContain('<refused>');
})->with('pages');

test('rules and incidents outside the actors view are not found', function (): void {
    expectNoWrites();
    foreach (['GET /alerting/rules/8/edit', 'POST /alerting/rules/8/edit', 'GET /alerting/rules/8/delete', 'POST /alerting/rules/8/delete', 'GET /alerting/incidents/4', 'POST /alerting/incidents/4/acknowledge', 'GET /alerting/incidents/4294967296'] as $call) {
        [$method, $uri] = explode(' ', $call);
        expect(request($method, $uri, ['_token' => 'csrf-token'])->getStatusCode())->toBe(404, $call);
    }
    expect(request('GET', '/alerting/rules/0/edit')->getStatusCode())->toBe(404)
        ->and(request('GET', '/alerting/incidents/01')->getStatusCode())->toBe(404);
});

test('an untouched rule form is refused without a write', function (): void {
    expectNoWrites();
    // The defaults a GET renders, posted back unchanged.
    $xpath = xpath(request('GET', '/alerting/rules/new'));
    $fields = [];
    foreach ($xpath->query('//form//input[@name] | //form//select[@name]') as $input) {
        \assert($input instanceof \DOMElement);
        $name = $input->getAttribute('name');
        if ($input->tagName === 'select') {
            $selected = $xpath->query('option[@selected]', $input)->item(0) ?? $xpath->query('option', $input)->item(0);
            $value = $selected instanceof \DOMElement ? $selected->getAttribute('value') : '';
        } elseif ($input->getAttribute('type') === 'radio') {
            if (!$input->hasAttribute('checked')) {
                continue;
            }
            $value = $input->getAttribute('value');
        } else {
            $value = $input->getAttribute('value');
        }
        $fields[substr($name, strlen('alert_rule['), -1)] = $value;
    }
    unset($fields['_token']);
    expect($fields['kind'])->toBe('threshold')
        ->and($fields['baseline_direction'])->toBe('both')
        ->and($fields['baseline_min_samples'])->toBe('4');

    $response = request('POST', '/alerting/rules/new', $fields + ['_token' => 'csrf-token']);
    expect($response->getStatusCode())->toBe(422)
        ->and((string) $response->getContent())->toContain('Enter the data source ID as a whole number');
    // A POST with no form at all is not a submission either.
    expect($this->kernel->handle(Request::create('/alerting/rules/new', 'POST', [], server: ['HTTP_ORIGIN' => 'http://localhost']))->getStatusCode())->toBe(422);
});

test('invalid fields are refused before the store', function (): void {
    expectNoWrites();
    $valid = ['kind' => 'threshold', 'local_data_id' => '101', 'rrd_name' => 'traffic_in', 'for_cycles' => '1', 'comparator' => 'gt', 'trigger_threshold' => '90', 'clear_threshold' => '80', 'baseline_direction' => 'both', 'baseline_min_samples' => '4', '_token' => 'csrf-token'];
    foreach ([
        ['local_data_id' => '1e3'], ['local_data_id' => '4294967296'], ['local_data_id' => ['1']], ['rrd_name' => 'traffic-in'],
        ['trigger_threshold' => 'INF'], ['trigger_threshold' => '1e999'], ['clear_threshold' => '95'], ['comparator' => 'eq'],
        ['kind' => 'other'], ['for_cycles' => '0'],
    ] as $change) {
        $response = request('POST', '/alerting/rules/new', $change + $valid);
        expect($response->getStatusCode())->toBe(422, json_encode($change, JSON_THROW_ON_ERROR));
    }
});

test('a valid rule is created for the actor', function (): void {
    $this->ruleStore->expects($this->once())->method('create')->with(42, $this->callback(static fn(RuleDefinition $rule): bool => $rule->series->localDataId === 101 && $rule->condition instanceof ThresholdRule && $rule->condition->trigger === 90.5))->willReturn(12);
    $response = request('POST', '/alerting/rules/new', ['kind' => 'threshold', 'local_data_id' => '101', 'rrd_name' => 'traffic_in', 'for_cycles' => '1', 'comparator' => 'gt', 'trigger_threshold' => '90.5', 'clear_threshold' => '80', 'baseline_direction' => 'both', 'baseline_min_samples' => '4', '_token' => 'csrf-token']);
    expect($response->getStatusCode())->toBe(303, (string) $response->getContent())
        ->and($response->headers->get('Location'))->toBe('/alerting/rules/12/edit?saved=1');
});

dataset('mutations', function (): iterable {
    $rule = ['kind' => 'threshold', 'local_data_id' => '101', 'rrd_name' => 'traffic_in', 'for_cycles' => '1', 'comparator' => 'gt', 'trigger_threshold' => '90', 'clear_threshold' => '80', 'revision' => 'rev-7'];
    yield 'create' => ['/alerting/rules/new', 'alert_rule', $rule];
    yield 'edit' => ['/alerting/rules/7/edit', 'alert_rule', $rule];
    yield 'delete' => ['/alerting/rules/7/delete', 'alert_rule_delete', ['revision' => 'rev-7']];
    yield 'acknowledge' => ['/alerting/incidents/3/acknowledge', 'alert_incident_acknowledge', []];
});

test('a missing or wrong csrf token is rejected', function (string $uri, string $prefix, array $fields): void {
    expectNoWrites();
    foreach ([null, 'wrong'] as $token) {
        $body = $token === null ? $fields : $fields + ['_token' => $token];
        $response = $this->kernel->handle(Request::create($uri, 'POST', [$prefix => $body === [] ? ['x' => ''] : $body], server: ['HTTP_ORIGIN' => 'http://localhost']));
        expect($response->getStatusCode())->toBe(422, $uri . ' ' . var_export($token, true));
    }
    // A foreign origin is refused even with the token.
    $response = $this->kernel->handle(Request::create($uri, 'POST', [$prefix => $fields + ['_token' => 'csrf-token']], server: ['HTTP_ORIGIN' => 'https://attacker.example']));
    expect($response->getStatusCode())->toBe(422);
})->with('mutations');

test('acknowledging redirects and an ended incident is reported', function (): void {
    $this->incidentStore->expects($this->exactly(2))->method('acknowledge')->with(42, 3, NOW)
        ->willReturnOnConsecutiveCalls(AcknowledgeOutcome::Acknowledged, AcknowledgeOutcome::Ended);
    $this->kernel->getContainer()->get('test.service_container')->set(\Kadupul\Alerting\Application\Port\Clock::class, new \Kadupul\Tests\Alerting\Fakes\MockClockAdapter(new \Symfony\Component\Clock\MockClock('@' . NOW)));
    $response = request('POST', '/alerting/incidents/3/acknowledge', ['_token' => 'csrf-token']);
    expect($response->getStatusCode())->toBe(303)
        ->and($response->headers->get('Location'))->toBe('/alerting/incidents/3?acknowledged=1');
    $ended = request('POST', '/alerting/incidents/3/acknowledge', ['_token' => 'csrf-token']);
    expect($ended->getStatusCode())->toBe(409)
        ->and((string) $ended->getContent())->toContain('This incident has ended and cannot be acknowledged.');
});

test('the incident page shows an expired claim as retrying', function (): void {
    $xpath = xpath(request('GET', '/alerting/incidents/3'));
    expect(trim($xpath->query('//section[@aria-labelledby="incident-notifications"]//tbody/tr/td[2]')->item(0)?->textContent ?? ''))->toBe('Retrying')
        ->and($xpath->query('//form[contains(@action, "/alerting/incidents/3/acknowledge")]//button')->length)->toBe(1);
});

test('the incident page names its recorded series and hides an invisible rule', function (): void {
    $response = request('GET', '/alerting/incidents/5');
    expect($response->getStatusCode())->toBe(200);
    $xpath = xpath($response);
    $details = trim(preg_replace('/\s+/', ' ', $xpath->query('//main/dl')->item(0)?->textContent ?? '') ?? '');
    expect($details)->toContain('Rule 8')
        ->toContain('Data source 101 (traffic_in) Series gone')
        ->and($xpath->query('//a[contains(@href, "/alerting/rules/8")]')->length)->toBe(0, 'no link to a rule the viewer cannot see')
        ->and($xpath->query('//form[contains(@action, "/acknowledge")]')->length)->toBe(0);
});

test('the pages explain why nothing is evaluated when alerting is off', function (): void {
    $this->enabled = false;
    foreach (['/alerting/rules', '/alerting/incidents', '/alerting/rules/new'] as $uri) {
        $response = request('GET', $uri);
        expect($response->getStatusCode())->toBe(200)
            ->and((string) $response->getContent())->toInclude('Alerting is turned off', $uri);
    }
});

test('the rule list states that a rate at the clear value does not clear', function (): void {
    // ThresholdRule clears only strictly past the clear value, so the label
    // must not say "at or below".
    $content = (string) request('GET', '/alerting/rules')->getContent();
    expect($content)->toContain('Rate greater than 90, clears below 80')
        ->not->toContain('at or below 80');
});

test('the rule list is rendered in the users saved french locale', function (): void {
    $container = $this->kernel->getContainer()->get('test.service_container');
    $pdo = new \PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE settings(name TEXT, value TEXT)');
    $pdo->exec("INSERT INTO settings VALUES ('i18n_language_support', '1'), ('i18n_auto_detection', '0')");
    $pdo->exec('CREATE TABLE plugin_config(id INTEGER, directory TEXT)');
    $database = $this->createStub(DatabaseConnection::class);
    $database->method('get')->willReturn($pdo);
    $container->set(DatabaseConnection::class, $database);
    $locale = $this->createStub(LocalePreference::class);
    $locale->method('preferredLocale')->willReturn('fr-FR');
    $container->set(LocalePreference::class, $locale);

    $response = $this->kernel->handle(Request::create('/alerting/rules', 'GET', [], ['Cacti' => 'session'], server: ['HTTP_ACCEPT_LANGUAGE' => 'en-US']));
    expect($response->getStatusCode())->toBe(200);
    $content = (string) $response->getContent();
    expect($content)->toContain('<html lang="fr">')
        ->toContain('<h1>Règles d’alerte</h1>')
        ->toContain('Débit supérieur à 90, rétabli sous 80')
        ->toContain('Source de données 101 (traffic_in) sur Core &lt;router&gt;');

    // The shared confirmation template's buttons come from this domain too.
    $delete = (string) $this->kernel->handle(Request::create('/alerting/rules/7/delete', 'GET', [], ['Cacti' => 'session']))->getContent();
    expect($delete)->toContain('>Continuer</button>')
        ->toContain('>Annuler</a>');
});

dataset('malformed queries', function (): iterable {
    yield 'rule list, unknown parameter' => ['/alerting/rules?sort=name'];
    yield 'rule list, flag other than 1' => ['/alerting/rules?saved=2'];
    yield 'rule list, page zero' => ['/alerting/rules?page=0'];
    yield 'rule list, page as a list' => ['/alerting/rules?page[]=1'];
    yield 'incident list, unknown filter' => ['/alerting/incidents?status=closed'];
    yield 'incident list, filter as a list' => ['/alerting/incidents?status[]=all'];
    yield 'incident list, unknown parameter' => ['/alerting/incidents?saved=1'];
    yield 'incident detail, unknown parameter' => ['/alerting/incidents/3?page=1'];
    yield 'incident detail, flag other than 1' => ['/alerting/incidents/3?acknowledged=yes'];
});

test('a malformed query is refused before any read', function (string $uri): void {
    expectNoWrites();
    $response = request('GET', $uri);

    expect($response->getStatusCode())->toBe(400)
        ->and($response->headers->get('Cache-Control'))->toBe('no-store, private')
        ->and((string) $response->getContent())->toMatch('/\AInvalid alert (rule list|incident list|incident) request\.\z/')
        ->and($this->reads)->toBe([]);
})->with('malformed queries');

dataset('failed reads', function (): iterable {
    yield 'rule list' => ['GET', '/alerting/rules', 'Unable to load alert rules. Reload before retrying.'];
    yield 'rule edit' => ['GET', '/alerting/rules/7/edit', 'Unable to load the alert rule. Reload before retrying.'];
    yield 'rule edit submit' => ['POST', '/alerting/rules/7/edit', 'Unable to load the alert rule. Reload before retrying.'];
    yield 'rule delete' => ['GET', '/alerting/rules/7/delete', 'Unable to load the alert rule. Reload before retrying.'];
    yield 'incident list' => ['GET', '/alerting/incidents', 'Unable to load alert incidents. Reload before retrying.'];
    yield 'incident detail' => ['GET', '/alerting/incidents/3', 'Unable to load the alert incident. Reload before retrying.'];
    yield 'incident acknowledge' => ['POST', '/alerting/incidents/3/acknowledge', 'Unable to load the alert incident. Reload before retrying.'];
});

test('a failed read answers 502 without the error or a write', function (string $method, string $uri, string $message): void {
    expectNoWrites();
    $this->readFailure = new \RuntimeException('SQLSTATE[HY000] mysql:host=db.example;password=hunter2');

    $response = request($method, $uri, ['_token' => 'csrf-token']);

    expect($response->getStatusCode())->toBe(502)
        ->and((string) $response->getContent())->toBe($message)
        ->and($response->headers->get('Cache-Control'))->toBe('no-store, private');
})->with('failed reads');

test('a failed authorization read answers 502 before the rule form', function (): void {
    expectNoWrites();
    $this->denial = new \RuntimeException('SQLSTATE[HY000] mysql:host=db.example;password=hunter2');

    foreach (['GET', 'POST'] as $method) {
        $response = request($method, '/alerting/rules/new', ['_token' => 'csrf-token']);
        expect($response->getStatusCode())->toBe(502, $method)
            ->and((string) $response->getContent())->toBe('Unable to authorize alert rule access.');
    }
    expect($this->reads)->toBe([]);
});

test('a post without a form is not a submission', function (): void {
    expectNoWrites();
    foreach (['/alerting/rules/7/edit', '/alerting/rules/7/delete', '/alerting/incidents/3/acknowledge'] as $uri) {
        $response = request('POST', $uri);
        expect($response->getStatusCode())->toBe(422, $uri)
            ->and((string) $response->getContent())->toInclude('The form was not submitted. Reload before retrying.', $uri);
    }
});

test('a valid edit is saved with the revision the form showed', function (): void {
    $this->ruleStore->expects($this->once())->method('update')->with(42, 7, 'rev-7', $this->callback(static fn(RuleDefinition $rule): bool => $rule->condition instanceof ThresholdRule && $rule->condition->trigger === 95.0));

    $response = request('POST', '/alerting/rules/7/edit', ['trigger_threshold' => '95', 'revision' => 'rev-7', '_token' => 'csrf-token'] + RULE);

    expect($response->getStatusCode())->toBe(303, (string) $response->getContent())
        ->and($response->headers->get('Location'))->toBe('/alerting/rules/7/edit?saved=1');
});

test('a valid delete removes the revision the form showed', function (): void {
    $this->ruleStore->expects($this->once())->method('delete')->with(42, 7, 'rev-7');

    $response = request('POST', '/alerting/rules/7/delete', ['revision' => 'rev-7', '_token' => 'csrf-token']);

    expect($response->getStatusCode())->toBe(303, (string) $response->getContent())
        ->and($response->headers->get('Location'))->toBe('/alerting/rules?deleted=1');
});

dataset('store outcomes', function (): iterable {
    yield 'revoked while saving' => [new AlertingAccessDenied(false), 403, null];
    yield 'signed out while saving' => [new AlertingAccessDenied(true), 401, null];
    yield 'changed since the form was shown' => [new RuleSubmissionRefused(\Kadupul\Alerting\Application\Port\RuleStore::STALE), 409, \Kadupul\Alerting\Application\Port\RuleStore::STALE];
    yield 'deleted since the form was shown' => [new RuleSubmissionRefused(\Kadupul\Alerting\Application\Port\RuleStore::NOT_FOUND), 404, \Kadupul\Alerting\Application\Port\RuleStore::NOT_FOUND];
    yield 'series no longer available' => [new RuleSubmissionRefused(\Kadupul\Alerting\Application\Port\RuleStore::SERIES_UNAVAILABLE), 422, \Kadupul\Alerting\Application\Port\RuleStore::SERIES_UNAVAILABLE];
    yield 'database failure' => [new \RuntimeException('SQLSTATE[40001] password=hunter2'), 502, null];
});

test('a refused or failed rule write is answered with its outcome', function (\Throwable $error, int $code, ?string $message): void {
    $this->ruleStore->method('update')->willThrowException($error);
    $this->ruleStore->method('delete')->willThrowException($error);

    foreach ([
        '/alerting/rules/7/edit' => [RULE + ['revision' => 'rev-7', '_token' => 'csrf-token'], 'Save outcome is uncertain. Reload before retrying.'],
        '/alerting/rules/7/delete' => [['revision' => 'rev-7', '_token' => 'csrf-token'], 'Delete outcome is uncertain. Check the alert rule list before retrying.'],
    ] as $uri => [$fields, $uncertain]) {
        $response = request('POST', $uri, $fields);
        $content = (string) $response->getContent();
        expect($response->getStatusCode())->toBe($code, $uri)
            ->and($response->headers->get('Cache-Control'))->toBe('no-store, private')
            ->and($content)->not->toContain('hunter2');
        if ($error instanceof AlertingAccessDenied) {
            expect($content)->toBe('Access denied.', $uri);
        } else {
            expect($content)->toInclude(htmlspecialchars($message ?? $uncertain, ENT_QUOTES), $uri);
        }
    }
})->with('store outcomes');

dataset('acknowledgement outcomes', function (): iterable {
    yield 'gone since the page was shown' => [AcknowledgeOutcome::NotFound, 404, 'Alert incident not found.'];
    yield 'already acknowledged by another' => [AcknowledgeOutcome::AlreadyAcknowledged, 303, ''];
    yield 'revoked while saving' => [new AlertingAccessDenied(false), 403, 'Access denied.'];
    yield 'database failure' => [new \RuntimeException('SQLSTATE[40001] password=hunter2'), 502, 'Acknowledgement outcome is uncertain. Reload the incident before retrying.'];
});

test('each acknowledgement outcome is answered with its status', function (\Throwable|AcknowledgeOutcome $outcome, int $code, string $message): void {
    $call = $this->incidentStore->expects($this->once())->method('acknowledge')->with(42, 3, $this->anything());
    $outcome instanceof AcknowledgeOutcome ? $call->willReturn($outcome) : $call->willThrowException($outcome);

    $response = request('POST', '/alerting/incidents/3/acknowledge', ['_token' => 'csrf-token']);
    $content = (string) $response->getContent();

    expect($response->getStatusCode())->toBe($code)
        ->and($content)->not->toContain('hunter2');
    if ($code === 303) {
        expect($response->headers->get('Location'))->toBe('/alerting/incidents/3?acknowledged=1');
    } else {
        expect($content)->toContain($message);
    }
})->with('acknowledgement outcomes');

test('the edit form shows a baseline rule and an unusable row as stored', function (): void {
    expectNoWrites();
    $baseline = xpath(request('GET', '/alerting/rules/9/edit'));
    $value = static fn(\DOMXPath $xpath, string $field): string => ($xpath->query('//input[@name="alert_rule[' . $field . ']"]')->item(0) ?? new \DOMElement('x'))->getAttribute('value');
    expect(array_map(static fn(string $field): string => $value($baseline, $field), ['baseline_deviations', 'baseline_clear_deviations', 'baseline_floor', 'baseline_min_samples', 'for_cycles', 'revision']))->toBe(['3', '2.5', '0.25', '6', '2', 'rev-9'])
        ->and($baseline->query('//input[@name="alert_rule[kind]"][@checked]')->item(0)?->getAttribute('value'))->toBe('baseline')
        ->and($baseline->query('//select[@name="alert_rule[baseline_direction]"]/option[@selected]')->item(0)?->getAttribute('value'))->toBe('above');

    // An unusable row keeps its series and revision; the condition fields start from the defaults.
    $unusable = xpath(request('GET', '/alerting/rules/10/edit'));
    expect(array_map(static fn(string $field): string => $value($unusable, $field), ['local_data_id', 'rrd_name', 'trigger_threshold', 'clear_threshold', 'revision']))->toBe(['101', 'traffic_in', '', '', 'rev-10']);
});

function failRead(): void
{
    if (test()->readFailure !== null) {
        throw test()->readFailure;
    }
}

function expectNoWrites(): void
{
    foreach (['create', 'update', 'delete'] as $method) {
        test()->ruleStore->expects(test()->never())->method($method);
    }
    test()->incidentStore->expects(test()->never())->method('acknowledge');
}

/** @param array<string, mixed> $fields */
function request(string $method, string $uri, array $fields = []): Response
{
    if ($method === 'GET') {
        return test()->kernel->handle(Request::create($uri));
    }
    $prefix = match (true) {
        str_ends_with($uri, '/delete') => 'alert_rule_delete',
        str_ends_with($uri, '/acknowledge') => 'alert_incident_acknowledge',
        default => 'alert_rule',
    };

    return test()->kernel->handle(Request::create($uri, 'POST', $fields === [] ? [] : [$prefix => $fields], server: ['HTTP_ORIGIN' => 'http://localhost']));
}

function xpath(Response $response): \DOMXPath
{
    $document = new \DOMDocument();
    expect(@$document->loadHTML((string) $response->getContent()))->toBeTrue();

    return new \DOMXPath($document);
}
