<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\DataTemplateRoutes;

use Kadupul\Graphing\Application\Port\DataTemplateAccess;
use Kadupul\Graphing\Application\Port\DataTemplateEditorGateway;
use Kadupul\Graphing\Application\Query\DataTemplateAccessDenied;
use Kadupul\Graphing\Domain\DataTemplateConflict;
use Kadupul\Graphing\Domain\DataTemplateEdit;
use Kadupul\Graphing\Domain\DataTemplateNotFound;
use Kadupul\Graphing\Domain\DataTemplateRejected;
use Kadupul\Graphing\Domain\DataTemplateSelection;
use Kadupul\IdentityAccess\Application\Port\AuthenticatedSession;
use Kadupul\IdentityAccess\Application\Port\RealmAccessChecker;
use Kadupul\IdentityAccess\Contract\Actor;
use Kadupul\IdentityAccess\Contract\ConsoleAccess;
use Kadupul\Kernel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

const REVISION = 'dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd';

beforeEach(function (): void {
    $this->actor = null;
    $this->denied = false;
    $this->inUse = false;
    $this->conflict = false;
    $this->usageCount = 0;
    $this->accessFailure = null;
    $this->failure = null;
    $this->profiles = ['1' => '5 Minute Collection', '2' => '1 Minute Collection'];
    $this->inputs = ['2' => 'Get SNMP Data'];
    $this->templateRemoved = false;
    $this->secretField = true;
    $this->written = [];
    $this->saves = [];
    $this->operations = [];
    $this->kernel = new Kernel('test', true);
    $this->kernel->boot();
    $container = $this->kernel->getContainer()->get('test.service_container');
    $this->actor = new Actor(42, 'operator');

    $console = new class (fn(): ?Actor => $this->actor) implements AuthenticatedSession, ConsoleAccess {
        /** @param \Closure(): ?Actor $actor */
        public function __construct(private readonly \Closure $actor) {}

        public function consoleActor(): ?Actor
        {
            return ($this->actor)();
        }

        public function canManageDevices(Actor $actor): bool
        {
            return true;
        }
    };
    $container->set(ConsoleAccess::class, $console);

    $realms = $this->createMock(RealmAccessChecker::class);
    $realms->method('hasRealm')->willReturnCallback(fn(int $actor, int $realm): bool => !$this->denied && $actor === 42 && in_array($realm, [8, 11], true));
    $container->set(RealmAccessChecker::class, $realms);

    $access = $this->createMock(DataTemplateAccess::class);
    $access->method('authorize')->willReturnCallback(fn(): Actor => match (true) {
        $this->accessFailure !== null => throw $this->accessFailure,
        $this->actor === null => throw new DataTemplateAccessDenied(true),
        $this->denied => throw new DataTemplateAccessDenied(false),
        default => $this->actor,
    });
    $container->set(DataTemplateAccess::class, $access);

    $gateway = $this->createMock(DataTemplateEditorGateway::class);
    $gateway->method('find')->willReturnCallback(function (int $actorId, int $id, int $viewRrd): array {
        if ($id === 999) {
            throw new DataTemplateNotFound('Data Template not found.');
        }
        if ($viewRrd === 999) {
            throw new DataTemplateNotFound('Data Template item not found.');
        }

        return [
            'template' => $id === 0 || $this->templateRemoved ? null : ['id' => $id, 'name' => 'Interface - Traffic <in>'],
            'data_template_data_id' => $id === 0 ? 0 : 30,
            'data_template_rrd_id' => $id === 0 ? 0 : ($viewRrd > 0 ? $viewRrd : 70),
            'view_rrd' => $id === 0 ? 0 : ($viewRrd > 0 ? $viewRrd : 70),
            'in_use' => $this->inUse,
            'data_sources' => $this->inUse ? 3 : 0,
            'is_snmp_get' => false,
            'nonsystem_data_input_id' => 2,
            'data_input_name' => 'Get SNMP Data <script>',
            'has_output_field_selector' => true,
            'revision' => $id === 0 ? '' : REVISION,
            'rrd_tabs' => $id === 0 ? [] : [
                ['id' => 70, 'name' => 'traffic_in'],
                ['id' => 71, 'name' => 'traffic_out'],
            ],
            'values' => [
                'data_input_id' => 2,
                't_name' => false,
                'name' => '|host_description| - Traffic',
                't_active' => false,
                'active' => true,
                't_data_source_profile_id' => false,
                'data_source_profile_id' => 1,
                't_rrd_maximum' => false,
                'rrd_maximum' => '|query_ifSpeed|',
                't_rrd_minimum' => false,
                'rrd_minimum' => '0',
                't_data_source_type_id' => false,
                'data_source_type_id' => 2,
                't_data_source_name' => false,
                'data_source_name' => 'traffic_in',
                't_data_input_field_id' => false,
                'data_input_field_id' => 5,
            ],
            'custom_fields' => $id === 0 ? [] : [
                [
                    'id' => 101,
                    'data_name' => 'snmp_password',
                    'name' => 'SNMP Password',
                    'help' => 'SNMP v3 password',
                    'secret' => $this->secretField,
                    'has_stored_secret' => true,
                    'disabled' => false,
                    'override' => true,
                    'value' => 'TOP_SECRET_MUST_NEVER_RENDER',
                    'derived_hint' => false,
                ],
            ],
            'choices' => [
                'data_inputs' => $this->inputs,
                'profiles' => ['1' => '5 Minute Collection'],
                'source_types' => ['1' => 'GAUGE', '2' => 'COUNTER'],
                'output_fields' => ['5' => 'octets - Octets'],
            ],
            'missing_output_warnings' => [],
        ];
    });
    $gateway->method('save')->willReturnCallback(function (int $actorId, int $id, DataTemplateEdit $edit, ?string $revision): array {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        if ($this->conflict) {
            throw new DataTemplateConflict();
        }
        $this->saves[] = [$id, $edit, $revision];

        return ['id' => $id > 0 ? $id : 12, 'rrd_id' => $id > 0 ? $edit->dataTemplateRrdId : 88];
    });
    $gateway->method('addRrdItem')->willReturnCallback(function (): int {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        $this->operations[] = 'rrd_add';

        return 72;
    });
    $gateway->method('removeRrdItem')->willReturnCallback(function (): void {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        $this->operations[] = 'rrd_remove';
    });
    $gateway->method('select')->willReturnCallback(fn(int $actorId, array $ids): array => in_array(999, $ids, true) ? throw new DataTemplateNotFound('gone') : [
        'templates' => array_map(fn(int $tid): array => [
            'id' => $tid,
            'name' => "Template $tid <tag>",
            'usage' => $this->usageCount,
            'revision' => REVISION,
        ], $ids),
        'profiles' => $this->profiles,
    ]);
    $gateway->method('delete')->willReturnCallback(function (): void {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        $this->operations[] = 'delete';
    });
    $gateway->method('duplicate')->willReturnCallback(function (int $actorId, DataTemplateSelection $selection, string $titleFormat): array {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        $this->operations[] = 'duplicate';
        $this->written[] = $titleFormat;

        return [101];
    });
    $gateway->method('changeProfile')->willReturnCallback(function (int $actorId, DataTemplateSelection $selection, int $profile): void {
        if ($this->failure !== null) {
            throw $this->failure;
        }
        $this->operations[] = 'change_profile';
        $this->written[] = $profile;
    });
    $container->set(DataTemplateEditorGateway::class, $gateway);
});

test('limit and name validation rules', function (): void {
    $valid = DataTemplateEdit::fromArray([
        'template_name' => 'Traffic',
        'name' => '|host_description|',
        'data_source_profile_id' => 1,
        'rrd_minimum' => '-2.5',
        'rrd_maximum' => '|query_ifSpeed|',
        'data_source_type_id' => 1,
        'data_source_name' => 'traffic_in',
    ]);
    expect([$valid->rrdMinimum, $valid->rrdMaximum])->toBe(['-2.5', '|query_ifSpeed|']);

    foreach ([
        ['rrd_minimum' => '5 x', 'rrd_maximum' => 'U'],
        ['rrd_minimum' => '0;x', 'rrd_maximum' => 'U'],
        ['rrd_minimum' => '|query_ifSpeed|', 'rrd_maximum' => 'U'],
        ['rrd_minimum' => '0', 'rrd_maximum' => '|query_ifHighSpeed|'],
        ['rrd_minimum' => '100', 'rrd_maximum' => '50'],
        ['rrd_minimum' => '0', 'rrd_maximum' => 'U', 'data_source_name' => 'bad name!'],
    ] as $invalid) {
        expect(fn() => DataTemplateEdit::fromArray($invalid + [
            'template_name' => 'Traffic',
            'name' => 'Traffic',
            'data_source_profile_id' => 1,
            'data_source_type_id' => 1,
            'data_source_name' => 'ds',
        ]))->toThrow(DataTemplateRejected::class, message: 'Expected DataTemplateRejected for ' . json_encode($invalid));
    }
});

test('editor never echoes secrets and enforces csrf and item operations', function (): void {
    $this->actor = null;
    expect(get('/templates/data-sources/new')->getStatusCode())->toBe(401);
    $this->actor = new Actor(42, 'operator');
    $this->denied = true;
    expect(get('/templates/data-sources/new')->getStatusCode())->toBe(403);
    $this->denied = false;

    $editPage = get('/templates/data-sources/4/edit');
    expect($editPage->getStatusCode())->toBe(200);
    $html = (string) $editPage->getContent();
    expect($html)->toContain('Interface - Traffic &lt;in&gt;')
        ->not->toContain('Interface - Traffic <in>')
        ->not->toContain('TOP_SECRET_MUST_NEVER_RENDER')
        ->toContain('A value is currently stored. Leave blank to keep it.');

    $dom = new \DOMDocument();
    expect(@$dom->loadHTML($html))->toBeTrue();
    $xpath = new \DOMXPath($dom);
    expect($xpath->query('//script[not(@src)] | //@*[starts-with(name(), "on")]')->length)->toBe(0);
    $token = (string) $xpath->query('//input[@name="data_template_edit[_token]"]')->item(0)?->attributes?->getNamedItem('value')?->nodeValue;
    $addToken = (string) $xpath->query('//input[@name="data_template_rrd_action[_token]"]')->item(0)?->attributes?->getNamedItem('value')?->nodeValue;
    expect($token)->not->toBe('')
        ->and($addToken)->not->toBe('');
    // The name of a removal link is its visible text followed by the item's.
    foreach (['70' => '1: traffic_in', '71' => '2: traffic_out'] as $item => $name) {
        $labels = explode(' ', $xpath->evaluate('string(//a[@href="/templates/data-sources/4/items/' . $item . '/remove"]/@aria-labelledby)'));
        expect(array_map(static fn(string $id): string => trim((string) $dom->getElementById($id)?->textContent), $labels))->toBe(['Remove', $name]);
    }

    $saveResponse = post('/templates/data-sources/4/edit', [
        'data_template_edit' => [
            'template_name' => 'Updated Template',
            'name' => '|host_description| - Traffic',
            'data_input_id' => '2',
            'data_source_profile_id' => '1',
            'active' => '1',
            'data_source_name' => 'traffic_in',
            'rrd_minimum' => '0',
            'rrd_maximum' => '|query_ifSpeed|',
            'data_source_type_id' => '2',
            'data_input_field_id' => '5',
            't_custom_snmp_password' => '1',
            'custom_snmp_password' => '',
            'data_template_data_id' => '30',
            'data_template_rrd_id' => '70',
            'revision' => REVISION,
            '_token' => $token,
        ],
    ]);
    expect($saveResponse->getStatusCode())->toBe(303)
        ->and($saveResponse->headers->get('Location'))->toBe('/templates/data-sources/4/edit?view_rrd=70&saved=1')
        ->and($this->saves)->toHaveCount(1);

    $addResponse = post('/templates/data-sources/4/items/new', [
        'data_template_rrd_action' => [
            'revision' => REVISION,
            '_token' => $addToken,
        ],
    ]);
    expect($addResponse->getStatusCode())->toBe(303)
        ->and($addResponse->headers->get('Location'))->toBe('/templates/data-sources/4/edit?view_rrd=72&item=added');

    $removeConfirm = get('/templates/data-sources/4/items/71/remove');
    expect($removeConfirm->getStatusCode())->toBe(200);
    $removeDom = new \DOMDocument();
    expect(@$removeDom->loadHTML((string) $removeConfirm->getContent()))->toBeTrue();
    $removeToken = (string) (new \DOMXPath($removeDom))->query('//input[@name="data_template_rrd_action[_token]"]')->item(0)?->attributes?->getNamedItem('value')?->nodeValue;
    $removed = post('/templates/data-sources/4/items/71/remove', [
        'data_template_rrd_action' => [
            'revision' => REVISION,
            '_token' => $removeToken,
        ],
    ]);
    expect($removed->getStatusCode())->toBe(303)
        ->and($removed->headers->get('Location'))->toBe('/templates/data-sources/4/edit?item=removed')
        ->and($this->operations)->toBe(['rrd_add', 'rrd_remove']);
});

test('bulk actions and legacy shim compatibility', function (): void {
    $confirm = get('/templates/data-sources/actions/delete?ids[]=4');
    expect($confirm->getStatusCode())->toBe(200);
    $dom = new \DOMDocument();
    expect(@$dom->loadHTML((string) $confirm->getContent()))->toBeTrue();
    $xpath = new \DOMXPath($dom);
    expect($xpath->evaluate('string(//main//ul/li)'))->toBe('Template 4 <tag> (References: 0)')
        ->and((string) get('/templates/data-sources/actions/duplicate?ids[]=4')->getContent())->toContain('<li>Template 4 &lt;tag&gt;</li>');
    $token = (string) $xpath->query('//input[@name="data_template_action[_token]"]')->item(0)?->attributes?->getNamedItem('value')?->nodeValue;
    $selection = (string) $xpath->query('//input[@name="data_template_action[selection]"]')->item(0)?->attributes?->getNamedItem('value')?->nodeValue;
    $revisions = (string) $xpath->query('//input[@name="data_template_action[revisions]"]')->item(0)?->attributes?->getNamedItem('value')?->nodeValue;

    $this->usageCount = 2;
    $blockedDelete = post('/templates/data-sources/actions/delete?ids[]=4', [
        'data_template_action' => [
            'selection' => $selection,
            'revisions' => $revisions,
            '_token' => $token,
        ],
    ]);
    expect($blockedDelete->getStatusCode())->toBe(422)
        ->and($this->operations)->toBe([]);

    $this->usageCount = 0;
    $deleted = post('/templates/data-sources/actions/delete?ids[]=4', [
        'data_template_action' => [
            'selection' => $selection,
            'revisions' => $revisions,
            '_token' => $token,
        ],
    ]);
    expect($deleted->getStatusCode())->toBe(303)
        ->and($deleted->headers->get('Location'))->toBe('/templates/data-sources')
        ->and($this->operations)->toBe(['delete']);

    // Legacy forwarding endpoint checks.
    expect(post('/templates/data-sources/legacy', ['action' => 'actions'])->getStatusCode())->toBe(409)
        ->and(get('/templates/data-sources/legacy?action=rrd_remove&id=71&data_template_id=4')->getStatusCode())->toBe(405)
        ->and(get('/templates/data-sources/legacy')->headers->get('Location'))->toBe('/templates/data-sources')
        ->and(get('/templates/data-sources/legacy?action=template_edit')->headers->get('Location'))->toBe('/templates/data-sources/new')
        ->and(get('/templates/data-sources/legacy?action=template_edit&id=4&view_rrd=71')->headers->get('Location'))->toBe('/templates/data-sources/4/edit?view_rrd=71');
});

/** @return iterable<string, array{string, string, array<string, string>}> the path, the form's name and the fields without the token */
function changes(): iterable
{
    $revision = ['revision' => REVISION];
    $template = [
        'template_name' => 'Updated Template',
        'name' => '|host_description| - Traffic',
        'data_input_id' => '2',
        'data_source_profile_id' => '1',
        'active' => '1',
        'data_source_name' => 'traffic_in',
        'rrd_minimum' => '0',
        'rrd_maximum' => '|query_ifSpeed|',
        'data_source_type_id' => '2',
        'data_input_field_id' => '5',
    ];
    yield 'create' => ['/templates/data-sources/new', 'data_template_edit', $template + ['data_template_data_id' => '0', 'data_template_rrd_id' => '0', 'revision' => '']];
    yield 'edit' => ['/templates/data-sources/4/edit', 'data_template_edit', $template + ['t_custom_snmp_password' => '1', 'custom_snmp_password' => '', 'data_template_data_id' => '30', 'data_template_rrd_id' => '70'] + $revision];
    yield 'item add' => ['/templates/data-sources/4/items/new', 'data_template_rrd_action', $revision];
    yield 'item remove' => ['/templates/data-sources/4/items/71/remove', 'data_template_rrd_action', $revision];
    yield 'bulk action' => ['/templates/data-sources/actions/delete?ids[]=4', 'data_template_action', [
        'selection' => '[4]',
        'revisions' => '{"4":"' . REVISION . '"}',
    ]];
}

test('a change with a missing or wrong token is refused', function (string $path, string $form, array $fields): void {
    foreach (['missing' => [], 'wrong' => ['_token' => 'forged']] as $case => $token) {
        expect(post($path, [$form => $fields + $token])->getStatusCode())->toBe(422, $case)
            ->and(count($this->saves) + count($this->operations))->toBe(0, $case);
    }
    // With its token the same request is a change, so the token alone was refused above.
    expect(post($path, [$form => $fields + ['_token' => 'csrf-token']])->getStatusCode())->toBe(303)
        ->and(count($this->saves) + count($this->operations))->toBe(1);
})->with(changes(...));

dataset('editor refusals', function (): iterable {
    yield 'session ended' => [new DataTemplateAccessDenied(true), 401];
    yield 'not permitted' => [new DataTemplateAccessDenied(false), 403];
    yield 'permission check unavailable' => [new \RuntimeException('private database detail'), 503];
});

test('the editors own permission check stops every page', function (\Throwable $refusal, int $status): void {
    $this->accessFailure = $refusal;

    foreach (changes() as $case => [$path, $form, $fields]) {
        $response = post($path, [$form => $fields + ['_token' => 'csrf-token']]);
        expect($response->getStatusCode())->toBe($status, $case)
            ->and((string) $response->getContent())->not->toInclude('private database detail', $case);
    }
    expect(count($this->saves) + count($this->operations))->toBe(0);
})->with('editor refusals');

dataset('refused requests', function (): iterable {
    yield 'edit: unknown template' => ['/templates/data-sources/999/edit', 404, 'Data Template not found.'];
    yield 'edit: unknown item' => ['/templates/data-sources/4/edit?view_rrd=999', 404, 'Data Template item not found.'];
    yield 'edit: id beyond the column' => ['/templates/data-sources/16777216/edit', 404, 'Data Template not found.'];
    yield 'edit: item id not a number' => ['/templates/data-sources/4/edit?view_rrd=abc', 400, 'Invalid Data Template request.'];
    yield 'edit: item id beyond the column' => ['/templates/data-sources/4/edit?view_rrd=4294967296', 400, 'Invalid Data Template request.'];
    yield 'remove: id beyond the column' => ['/templates/data-sources/16777216/items/71/remove', 404, 'Data Template item not found.'];
    yield 'remove: item beyond the column' => ['/templates/data-sources/4/items/4294967296/remove', 404, 'Data Template item not found.'];
    yield 'remove: unknown item' => ['/templates/data-sources/4/items/999/remove', 404, 'Data Template item not found.'];
    yield 'bulk: malformed selection' => ['/templates/data-sources/actions/delete?ids[]=abc', 400, 'Invalid Data Template selection.'];
    yield 'bulk: unknown template' => ['/templates/data-sources/actions/delete?ids[]=999', 404, 'One or more selected Data Templates no longer exist.'];
});

test('a request for something the page does not offer is refused', function (string $path, int $status, string $message): void {
    $response = get($path);

    expect($response->getStatusCode())->toBe($status)
        ->and($response->getContent())->toBe($message);
})->with('refused requests');

test('an item of a template that no longer exists cannot be added or removed', function (): void {
    $this->templateRemoved = true;
    expect(get('/templates/data-sources/4/items/71/remove')->getStatusCode())->toBe(404);

    $added = post('/templates/data-sources/16777216/items/new', ['data_template_rrd_action' => ['revision' => REVISION, '_token' => 'csrf-token']]);
    expect($added->getStatusCode())->toBe(404)
        ->and($added->getContent())->toBe('Data Template not found.')
        ->and($this->operations)->toBe([]);
});

dataset('unrevised changes', function (): iterable {
    yield 'edit' => ['edit', 422, true];
    yield 'item add' => ['item add', 400, false];
    yield 'item remove' => ['item remove', 422, true];
});

test('a change without the revision it was drawn from is not made', function (string $change, int $status, bool $onPage): void {
    [$path, $form, $fields] = iterator_to_array(changes())[$change];

    $response = post($path, [$form => ['revision' => 'old', '_token' => 'csrf-token'] + $fields]);

    expect($response->getStatusCode())->toBe($status)
        ->and((string) $response->getContent())->toContain('Invalid Data Template request.')
        ->and(str_contains((string) $response->getContent(), '<form'))->toBe($onPage)
        ->and(count($this->saves) + count($this->operations))->toBe(0);
})->with('unrevised changes');

dataset('failed changes', function (): iterable {
    $broken = new \RuntimeException('private database detail');
    yield 'item remove: stale' => ['item remove', new DataTemplateConflict(), 409, 'The Data Template changed since you opened this page. Reload before retrying.'];
    yield 'item remove: unknown outcome' => ['item remove', $broken, 502, 'Remove outcome is uncertain. Reload before retrying.'];
    yield 'item add: unknown outcome' => ['item add', $broken, 502, 'Item creation outcome is uncertain. Reload before retrying.'];
    yield 'item add: refused' => ['item add', new DataTemplateRejected('Invalid Data Template request.'), 409, 'Invalid Data Template request.'];
    yield 'delete: unknown outcome' => ['bulk action', $broken, 502, 'Delete outcome is uncertain. Check the Data Template list before retrying.'];
});

test('a failed change says whether it may have happened', function (string $change, \Throwable $failure, int $status, string $message): void {
    [$path, $form, $fields] = iterator_to_array(changes())[$change];
    $this->failure = $failure;

    $response = post($path, [$form => $fields + ['_token' => 'csrf-token']]);

    expect($response->getStatusCode())->toBe($status)
        ->and((string) $response->getContent())->toContain($message)
        ->and((string) $response->getContent())->not->toContain('private database detail')
        ->and($response->headers->get('Location'))->toBeNull();
})->with('failed changes');

dataset('confirmed selections', function (): iterable {
    yield 'duplicate' => ['duplicate', ['title_format' => '<template_title> (copy)'], '<template_title> (copy)'];
    yield 'change profile' => ['change-profile', ['data_source_profile_id' => '2'], 2];
});

test('a confirmed selection sends the chosen value', function (string $operation, array $fields, string|int $written): void {
    $response = confirm($operation, $fields);

    expect($response->getStatusCode())->toBe(303, (string) $response->getContent())
        ->and($response->headers->get('Location'))->toBe('/templates/data-sources')
        ->and($this->written)->toBe([$written]);
})->with('confirmed selections');

dataset('refused selections', function (): iterable {
    yield 'another selection was posted' => ['duplicate', ['title_format' => 'x', 'selection' => '[5]'], [], 'Invalid Data Template selection.'];
    yield 'no profile to choose' => ['change-profile', [], [], 'Choose one of the offered values.'];
    yield 'duplicate outcome unknown' => ['duplicate', ['title_format' => 'x'], ['failure' => true], 'Duplicate outcome is uncertain.'];
    yield 'profile outcome unknown' => ['change-profile', ['data_source_profile_id' => '2'], ['failure' => true], 'Change Profile outcome is uncertain.'];
});

test('a refused selection changes nothing and says why', function (string $operation, array $fields, array $case, string $message): void {
    if ($message === 'Choose one of the offered values.') {
        $this->profiles = [];
    }
    $this->failure = isset($case['failure']) ? new \RuntimeException('private database detail') : null;

    $response = confirm($operation, $fields);

    expect($response->getStatusCode())->toBe(isset($case['failure']) ? 502 : 422)
        ->and((string) $response->getContent())->toContain($message)
        ->and($this->written)->toBe([]);
})->with('refused selections');

test('choices with the same name are told apart by their id', function (): void {
    $this->profiles = ['1' => 'Collection', '2' => 'Collection'];
    $this->inputs = ['2' => 'Get SNMP Data', '3' => 'Get SNMP Data'];

    foreach ([
        '/templates/data-sources/actions/change-profile?ids[]=4' => ['data_template_action[data_source_profile_id]', ['1' => 'Collection (#1)', '2' => 'Collection (#2)']],
        '/templates/data-sources/4/edit' => ['data_template_edit[data_input_id]', ['2' => 'Get SNMP Data (#2)', '3' => 'Get SNMP Data (#3)']],
    ] as $path => [$select, $expected]) {
        $dom = new \DOMDocument();
        expect(@$dom->loadHTML((string) get($path)->getContent()))->toBeTrue();
        $labels = [];
        foreach ((new \DOMXPath($dom))->query('//select[@name="' . $select . '"]/option[@value!=""]') as $option) {
            expect($option)->toBeInstanceOf(\DOMElement::class);
            $labels[$option->getAttribute('value')] = trim($option->textContent);
        }
        expect($labels)->toBe($expected, $path);
    }
});

test('a custom field that is not secret shows its value', function (): void {
    $this->secretField = false;

    $dom = new \DOMDocument();
    expect(@$dom->loadHTML((string) get('/templates/data-sources/4/edit')->getContent()))->toBeTrue();
    $xpath = new \DOMXPath($dom);

    $input = '//input[@name="data_template_edit[custom_snmp_password]"]';
    expect($xpath->evaluate('string(' . $input . '/@type)'))->toBe('text')
        ->and($xpath->evaluate('string(' . $input . '/@value)'))->toBe('TOP_SECRET_MUST_NEVER_RENDER')
        ->and($xpath->query('//input[@name="data_template_edit[clear_custom_snmp_password]"]')->length)->toBe(0);
});

/** @param array<string, string> $fields */
function confirm(string $operation, array $fields): Response
{
    return post('/templates/data-sources/actions/' . $operation . '?ids[]=4', ['data_template_action' => $fields + [
        'selection' => '[4]',
        'revisions' => '{"4":"' . REVISION . '"}',
        '_token' => 'csrf-token',
    ]]);
}

function get(string $uri): Response
{
    return test()->kernel->handle(Request::create($uri));
}

/** @param array<string, mixed> $fields */
function post(string $uri, array $fields): Response
{
    return test()->kernel->handle(Request::create($uri, 'POST', $fields, server: ['HTTP_ORIGIN' => 'http://localhost']));
}
