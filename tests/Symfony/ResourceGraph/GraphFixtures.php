<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ResourceGraph;

use Kadupul\ResourceGraph\Domain\Alias;
use Kadupul\ResourceGraph\Domain\Facet;
use Kadupul\ResourceGraph\Domain\Lifecycle;
use Kadupul\ResourceGraph\Domain\Property;
use Kadupul\ResourceGraph\Domain\PropertyState;
use Kadupul\ResourceGraph\Domain\PropertyType;
use Kadupul\ResourceGraph\Domain\PropertyValue;
use Kadupul\ResourceGraph\Domain\Provenance;
use Kadupul\ResourceGraph\Domain\ReadMetadata;
use Kadupul\ResourceGraph\Domain\Resource;
use Kadupul\ResourceGraph\Domain\ResourceType;
use Kadupul\ResourceGraph\Domain\Scope;
use Kadupul\ResourceGraph\Domain\ValueType;
use Kadupul\ResourceGraph\Domain\Warning;

/** Graph objects the fake ports answer with. */
final class GraphFixtures
{
    public const string RESOURCE = 'kr_00000000000000000000000001';
    public const string PARENT = 'kr_00000000000000000000000002';
    public const string ROOT = 'ks_00000000000000000000000000';
    public const string SCOPE = 'ks_00000000000000000000000001';
    public const string OTHER_SCOPE = 'ks_00000000000000000000000002';
    public const string SOURCE = 'kc_00000000000000000000000001';

    public static function metadata(): ReadMetadata
    {
        return new ReadMetadata('18446744073709551615', '2027-01-01T00:00:00Z', null, [Warning::Truncated]);
    }

    public static function resource(string $id = self::RESOURCE): Resource
    {
        $provenance = new Provenance(self::SOURCE, 'obs-1', '/interfaces/interface/state', '2026-12-31T23:59:59.5Z');
        $property = static fn(string $name, PropertyState $state, ?PropertyValue $value): Property => new Property($name, Facet::ObservedState, $state, $value, $provenance, '2026-12-31T23:59:59.5Z', '2027-01-01T00:00:00Z');

        return new Resource(
            $id,
            'openconfig.interfaces/Interface',
            '1',
            self::SCOPE,
            self::PARENT,
            'Ethernet1',
            'lab/switch1/Ethernet1',
            Lifecycle::Active,
            '9007199254740993',
            [
                $property('counter', PropertyState::Present, new PropertyValue(ValueType::Uint64, '18446744073709551615')),
                $property('mtu', PropertyState::Stale, new PropertyValue(ValueType::Int, '-9223372036854775808')),
                $property('load', PropertyState::Present, new PropertyValue(ValueType::Double, 0.5)),
                $property('enabled', PropertyState::Present, new PropertyValue(ValueType::Bool, false)),
                $property('description', PropertyState::Present, new PropertyValue(ValueType::String, '')),
                $property('speed', PropertyState::Unknown, null),
                $property('duplex', PropertyState::Unsupported, null),
                $property('alias', PropertyState::Deleted, null),
                $property('loopback-mode', PropertyState::Unmodeled, null),
            ],
            [new Alias('gnmi', 'switch1', self::SCOPE, 'openconfig.interfaces/Interface', 'name', 'Ethernet1', '1', '2027-01-01T00:00:00Z', null, '2027-01-01T00:00:00Z')],
        );
    }

    public static function scope(string $id = self::SCOPE, string $parent = self::ROOT, string $name = 'lab'): Scope
    {
        return new Scope($id, $parent, $name, 'site', $name, '3');
    }

    public static function resourceType(): ResourceType
    {
        return new ResourceType('ietf.network/Node', '1', 'nodes', '', [
            new PropertyType('name', 'string', ['OBSERVED_STATE'], '', [], '/nodes/node/name', '', 'The node name.'),
        ], ['name'], 'A node.', false);
    }
}
