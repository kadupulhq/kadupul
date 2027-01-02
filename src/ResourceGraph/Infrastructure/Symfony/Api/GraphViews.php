<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Symfony\Api;

use Kadupul\ResourceGraph\Domain\Alias;
use Kadupul\ResourceGraph\Domain\Lifecycle;
use Kadupul\ResourceGraph\Domain\PropertyType;
use Kadupul\ResourceGraph\Domain\Property;
use Kadupul\ResourceGraph\Domain\PropertyValue;
use Kadupul\ResourceGraph\Domain\ReadMetadata;
use Kadupul\ResourceGraph\Domain\Resource;
use Kadupul\ResourceGraph\Domain\ResourceType;
use Kadupul\ResourceGraph\Domain\Scope;
use Kadupul\ResourceGraph\Domain\Warning;

/** Domain objects to the API's fields. */
final class GraphViews
{
    public static function node(Resource $resource, bool $aliases): GraphNode
    {
        return new GraphNode(...self::nodeFields($resource, $aliases));
    }

    public static function nodeDetail(Resource $resource, bool $aliases, ReadMetadata $metadata): GraphNodeDetail
    {
        return new GraphNodeDetail(...self::nodeFields($resource, $aliases), readMetadata: self::metadata($metadata));
    }

    public static function scope(Scope $scope): GraphScopeView
    {
        return new GraphScopeView(...self::scopeFields($scope));
    }

    public static function scopeDetail(Scope $scope, ReadMetadata $metadata): GraphScopeDetail
    {
        return new GraphScopeDetail(...self::scopeFields($scope), readMetadata: self::metadata($metadata));
    }

    public static function metadata(ReadMetadata $metadata): GraphReadMetadata
    {
        return new GraphReadMetadata(
            $metadata->position,
            $metadata->effectiveTime,
            $metadata->knownAt,
            array_map(static fn(Warning $warning): string => $warning->value, $metadata->warnings),
        );
    }

    public static function resourceType(ResourceType $type): GraphResourceTypeView
    {
        return new GraphResourceTypeView(
            $type->type,
            $type->schemaVersion,
            $type->collection,
            $type->parentType === '' ? null : $type->parentType,
            array_map(static fn(PropertyType $property): GraphPropertyTypeView => new GraphPropertyTypeView(
                $property->name,
                $property->valueType,
                $property->facets,
                $property->unit,
                $property->enumValues,
                $property->schemaPath,
                $property->binding,
                $property->description,
            ), $type->properties),
            $type->aliasKinds,
            $type->description,
            $type->deprecated,
        );
    }

    /** @return array{name: string, id: string, type: string, schemaVersion: string, scope: string, parent: ?string, displayName: string, path: string, lifecycle: Lifecycle, revision: string, properties: list<GraphPropertyView>, aliases: ?list<GraphAliasView>} */
    private static function nodeFields(Resource $resource, bool $aliases): array
    {
        return [
            'name' => 'graph/resources/' . $resource->id,
            'id' => $resource->id,
            'type' => $resource->type,
            'schemaVersion' => $resource->schemaVersion,
            'scope' => 'graph/scopes/' . $resource->scopeId,
            'parent' => $resource->parentId === '' ? null : 'graph/resources/' . $resource->parentId,
            'displayName' => $resource->name,
            'path' => $resource->path,
            'lifecycle' => $resource->lifecycle,
            'revision' => $resource->revision,
            'properties' => array_map(self::property(...), $resource->properties),
            'aliases' => $aliases ? array_map(static fn(Alias $alias): GraphAliasView => new GraphAliasView(
                $alias->provider,
                $alias->authority,
                'graph/scopes/' . $alias->scopeId,
                $alias->resourceType,
                $alias->kind,
                $alias->value,
                $alias->incarnation,
                $alias->validFrom,
                $alias->validTo,
                $alias->recordTime,
            ), $resource->aliases) : null,
        ];
    }

    /** @return array{name: string, id: string, parent: ?string, displayName: string, kind: string, path: string, revision: string} */
    private static function scopeFields(Scope $scope): array
    {
        return [
            'name' => 'graph/scopes/' . $scope->id,
            'id' => $scope->id,
            'parent' => $scope->parentId === '' ? null : 'graph/scopes/' . $scope->parentId,
            'displayName' => $scope->name,
            'kind' => $scope->kind,
            'path' => $scope->path,
            'revision' => $scope->revision,
        ];
    }

    private static function property(Property $property): GraphPropertyView
    {
        $provenance = $property->provenance;

        return new GraphPropertyView(
            $property->name,
            $property->facet,
            $property->state,
            $property->value === null ? null : self::value($property->value),
            $property->value?->type,
            $property->effectiveTime,
            $property->recordTime,
            $provenance === null ? null : new GraphProvenanceView(
                $provenance->sourceId === '' ? null : $provenance->sourceId,
                $provenance->observationId === '' ? null : $provenance->observationId,
                $provenance->schemaPath === '' ? null : $provenance->schemaPath,
                $provenance->sourceTime,
            ),
        );
    }

    private static function value(PropertyValue $value): mixed
    {
        // A list keeps each item's type, so a uint64 stays distinct from a string.
        return is_array($value->value)
            ? array_map(static fn(PropertyValue $item): array => ['valueType' => $item->type->value, 'value' => self::value($item)], $value->value)
            : $value->value;
    }

    private function __construct() {}
}
