<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\AggregateTemplateEdit;

use Kadupul\Graphing\Application\AggregateTemplateEditing;
use Kadupul\Graphing\Application\Port\AggregateTemplateEditorAccess;
use Kadupul\Graphing\Application\Port\AggregateTemplateEditorGateway;
use Kadupul\Graphing\Application\Query\AggregateTemplateAccessDenied;
use Kadupul\Graphing\Domain\AggregateTemplateEdit;
use Kadupul\Graphing\Domain\AggregateTemplateRejected;
use Kadupul\Graphing\Domain\AggregateTemplateSaved;
use Kadupul\Graphing\Domain\AggregateTemplateSelection;
use Kadupul\IdentityAccess\Contract\Actor;

/** @return array<string, mixed> */
function data(): array
{
    return ['name' => ' Edge ', 'graph_template_id' => 1, 'gprint_prefix' => ' pre ', 'gprint_format' => true, 'graph_type' => 8, 'total' => 2, 'total_type' => 1, 'total_prefix' => 'Total', 'order_type' => 1,
        'parameters' => ['height' => ['override' => true, 'value' => '120'], 'slope_mode' => ['override' => true, 'value' => true], 'width' => ['override' => false, 'value' => 'ignored']],
        'items' => ['5' => ['color_template' => 0, 'skip' => false, 'total' => true]]];
}

test('an edit keeps what the form posted and round trips through the payload', function (): void {
    $edit = AggregateTemplateEdit::fromArray(data());
    // The name is trimmed; a prefix may end in a space that its legend needs.
    expect([$edit->name, $edit->gprintPrefix])->toBe(['Edge', ' pre ']);
    // A value that is not overridden is not kept.
    expect($edit->parameters['width'])->toBe(['override' => false])
        ->and(array_keys($edit->items))->toBe([5])
        ->and(AggregateTemplateEdit::fromArray($edit->toArray()))->toEqual($edit);
});

test('a malformed or out of grammar edit is refused with its field', function (array $override, ?string $field): void {
    expect(fn() => AggregateTemplateEdit::fromArray($override + data()))->toThrow(function (AggregateTemplateRejected $error) use (&$field): void {
        expect($error->field)->toBe($field);
    }, message: 'A malformed edit was accepted.');
})->with('refused edits');

dataset('refused edits', function (): iterable {
    yield 'name not text' => [['name' => 5], 'name'];
    yield 'prefix not text' => [['gprint_prefix' => null], 'gprint_prefix'];
    yield 'blank name' => [['name' => " \t "], 'name'];
    yield 'name with a control character' => [['name' => "a\x00b"], 'name'];
    yield 'name not UTF-8' => [['name' => "a\xffb"], 'name'];
    yield 'name too long' => [['name' => str_repeat('é', 65)], 'name'];
    yield 'prefix too long' => [['total_prefix' => str_repeat('p', 65)], 'total_prefix'];
    yield 'graph template as text' => [['graph_template_id' => '1'], 'graph_template_id'];
    yield 'no graph template' => [['graph_template_id' => 0], 'graph_template_id'];
    yield 'graph template beyond the column' => [['graph_template_id' => 4294967296], 'graph_template_id'];
    yield 'choice as text' => [['total' => '2'], 'total'];
    yield 'negative choice' => [['order_type' => -1], 'order_type'];
    yield 'choice beyond the column' => [['graph_type' => 4294967296], 'graph_type'];
    yield 'format not a flag' => [['gprint_format' => 'on'], null];
    yield 'parameters not a map' => [['parameters' => 'x'], null];
    yield 'items not a map' => [['items' => 'x'], null];
    yield 'parameter name not text' => [['parameters' => [0 => ['override' => true, 'value' => 'x']]], null];
    yield 'parameter name outside its grammar' => [['parameters' => ['Height' => ['override' => true, 'value' => 'x']]], null];
    yield 'parameter not an object' => [['parameters' => ['height' => 'x']], null];
    yield 'override not a flag' => [['parameters' => ['height' => ['override' => 'on', 'value' => 'x']]], null];
    yield 'parameter with another key' => [['parameters' => ['height' => ['override' => true, 'value' => 'x', 'extra' => 1]]], null];
    yield 'value of another type' => [['parameters' => ['height' => ['override' => true, 'value' => 5]]], null];
    yield 'value with a line break' => [['parameters' => ['height' => ['override' => true, 'value' => "1\n2"]]], 'height'];
    yield 'value too long' => [['parameters' => ['height' => ['override' => true, 'value' => str_repeat('1', 256)]]], 'height'];
    yield 'too many parameters' => [['parameters' => array_fill_keys(array_map(static fn(int $i): string => 'field_' . chr(97 + $i % 26) . chr(97 + intdiv($i, 26)), range(0, 64)), ['override' => false])], null];
    yield 'item not an object' => [['items' => ['5' => 'x']], null];
    yield 'item with another key' => [['items' => ['5' => ['color_template' => 0, 'skip' => false, 'total' => true, 'extra' => 1]]], null];
    yield 'item color as text' => [['items' => ['5' => ['color_template' => '0', 'skip' => false, 'total' => true]]], null];
    yield 'item flag as text' => [['items' => ['5' => ['color_template' => 0, 'skip' => 'on', 'total' => true]]], null];
    yield 'item id with a leading zero' => [['items' => ['05' => ['color_template' => 0, 'skip' => false, 'total' => true]]], null];
    yield 'item color beyond the column' => [['items' => ['5' => ['color_template' => 4294967296, 'skip' => false, 'total' => true]]], null];
    yield 'too many items' => [['items' => array_fill(1, 501, ['color_template' => 0, 'skip' => false, 'total' => true])], null];
});

test('the constructor applies the same rules to an edit built in code', function (): void {
    $this->expectException(AggregateTemplateRejected::class);
    new AggregateTemplateEdit('Edge', 1, '', false, 8, 1, 1, '', 1, [], [0 => ['color_template' => 0, 'skip' => false, 'total' => true]]);
});

test('a revision changes with the template its parameters and its items only', function (): void {
    $row = ['id' => '1', 'name' => 'A', 'graph_template_id' => '1', 'gprint_prefix' => '', 'gprint_format' => '', 'graph_type' => '0', 'total' => '0', 'total_type' => '0', 'total_prefix' => '', 'order_type' => '0', 'user_id' => '9', 'created' => 'x'];
    $parameters = ['aggregate_template_id' => '1', 'height' => '120', 'width' => null];
    $items = [['aggregate_template_id' => '1', 'graph_templates_item_id' => '9', 'color_template' => '0'], ['aggregate_template_id' => '1', 'graph_templates_item_id' => '5', 'color_template' => '0']];
    $revision = AggregateTemplateEdit::revision($row, $parameters, $items);
    expect($revision)->toMatch('/\A[a-f0-9]{64}\z/D');
    // The order the rows were read in does not matter; the columns the revision does not cover do not either.
    expect(AggregateTemplateEdit::revision(['created' => 'y'] + $row, array_reverse($parameters, true), array_reverse($items)))->toBe($revision);
    foreach ([[['name' => 'B'] + $row, $parameters, $items], [$row, ['height' => '121'] + $parameters, $items], [$row, $parameters, [['color_template' => '1'] + $items[0], $items[1]]], [$row, $parameters, [$items[0]]]] as $changed) {
        expect(AggregateTemplateEdit::revision(...$changed))->not->toBe($revision);
    }
});

test('a saved template no aggregate graph uses has nothing to regenerate', function (): void {
    expect((new AggregateTemplateSaved(3, true, 0))->nothingToRegenerate())->toBeTrue()
        ->and((new AggregateTemplateSaved(3, false, 0))->nothingToRegenerate())->toBeFalse()
        ->and((new AggregateTemplateSaved(3, true, 2))->nothingToRegenerate())->toBeFalse();
});

test('every use case authorizes before the gateway is asked', function (): void {
    $calls = [];
    $gateway = $this->createMock(AggregateTemplateEditorGateway::class);
    $gateway->method('find')->willReturnCallback(static function (int $actor, int $id, int $graphTemplate) use (&$calls): array {
        $calls[] = ['find', $actor, $id, $graphTemplate];

        return [];
    });
    $gateway->method('save')->willReturnCallback(static function (int $actor, int $id, AggregateTemplateEdit $edit, ?string $revision) use (&$calls): AggregateTemplateSaved {
        $calls[] = ['save', $actor, $id, $revision];

        return new AggregateTemplateSaved(3, true, 0);
    });
    $access = $this->createMock(AggregateTemplateEditorAccess::class);
    $access->method('authorize')->willReturn(new Actor(9, 'operator'));
    $editing = new AggregateTemplateEditing($access, $gateway);
    $editing->find(3, 1);
    $editing->save(3, AggregateTemplateEdit::fromArray(data()), 'rev');
    expect($calls)->toBe([['find', 9, 3, 1], ['save', 9, 3, 'rev']]);

    $denied = $this->createMock(AggregateTemplateEditorAccess::class);
    $denied->method('authorize')->willThrowException(new AggregateTemplateAccessDenied(false));
    $untouched = $this->createMock(AggregateTemplateEditorGateway::class);
    $untouched->expects($this->never())->method($this->anything());
    foreach ([static fn(AggregateTemplateEditing $e) => $e->find(3), static fn(AggregateTemplateEditing $e) => $e->save(3, AggregateTemplateEdit::fromArray(data()), null),
        static fn(AggregateTemplateEditing $e) => $e->select([3]), static fn(AggregateTemplateEditing $e) => $e->delete(new AggregateTemplateSelection([3 => str_repeat('a', 64)]))] as $use) {
        expect(fn() => $use(new AggregateTemplateEditing($denied, $untouched)))->toThrow(AggregateTemplateAccessDenied::class, message: 'An unauthorized use case reached the gateway.');
    }
});
