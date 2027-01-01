<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Grpc;

use Kadupul\Graph\Rpc\V1 as Wire;
use Kadupul\Graph\Rpc\V1\ReadWarning\Code;
use Kadupul\Graph\Rpc\V1\SourceStatus\Phase;
use Kadupul\ResourceGraph\Application\Error\GraphInternal;
use Kadupul\ResourceGraph\Domain\AdvertisedModel;
use Kadupul\ResourceGraph\Domain\Alias;
use Kadupul\ResourceGraph\Domain\Facet;
use Kadupul\ResourceGraph\Domain\GraphTime;
use Kadupul\ResourceGraph\Domain\Lifecycle;
use Kadupul\ResourceGraph\Domain\PropertyState;
use Kadupul\ResourceGraph\Domain\PropertyType;
use Kadupul\ResourceGraph\Domain\Property;
use Kadupul\ResourceGraph\Domain\Provenance;
use Kadupul\ResourceGraph\Domain\ReadMetadata;
use Kadupul\ResourceGraph\Domain\Resource;
use Kadupul\ResourceGraph\Domain\ResourceType;
use Kadupul\ResourceGraph\Domain\Scope;
use Kadupul\ResourceGraph\Domain\Source;
use Kadupul\ResourceGraph\Domain\SourceDefinition;
use Kadupul\ResourceGraph\Domain\SourcePhase;
use Kadupul\ResourceGraph\Domain\SourceStatus;
use Kadupul\ResourceGraph\Domain\UnsignedDecimal;
use Kadupul\ResourceGraph\Domain\Warning;

/** Protobuf answers to domain objects. An answer outside the contract is an error, never a guess. */
final class MessageMapper
{
    public static function resource(?Wire\Resource $resource): Resource
    {
        $resource ?? throw self::violation();
        $properties = $aliases = [];
        foreach ($resource->getProperties() as $property) {
            $properties[] = self::property($property);
        }
        foreach ($resource->getAliases() as $alias) {
            $aliases[] = new Alias(
                $alias->getProvider(),
                $alias->getAuthority(),
                $alias->getScopeId(),
                $alias->getResourceType(),
                $alias->getKind(),
                $alias->getValue(),
                $alias->getIncarnation(),
                self::time($alias->getValidFromNs()),
                self::time($alias->getValidToNs()),
                self::time($alias->getRecordedAtNs()),
            );
        }

        return new Resource(
            $resource->getId(),
            $resource->getType(),
            $resource->getSchemaVersion(),
            $resource->getScopeId(),
            $resource->getParentId(),
            $resource->getName(),
            $resource->getPath(),
            match ($resource->getLifecycle()) {
                Wire\Lifecycle::LIFECYCLE_ACTIVE => Lifecycle::Active,
                Wire\Lifecycle::LIFECYCLE_DELETED => Lifecycle::Deleted,
                Wire\Lifecycle::LIFECYCLE_RETIRED => Lifecycle::Retired,
                Wire\Lifecycle::LIFECYCLE_CONTESTED => Lifecycle::Contested,
                default => throw self::violation(),
            },
            UnsignedDecimal::fromWire($resource->getRevision()),
            $properties,
            $aliases,
        );
    }

    public static function scope(?Wire\Scope $scope): Scope
    {
        $scope ?? throw self::violation();

        return new Scope($scope->getId(), $scope->getParentId(), $scope->getName(), $scope->getKind(), $scope->getPath(), UnsignedDecimal::fromWire($scope->getRevision()));
    }

    public static function metadata(?Wire\ReadMetadata $metadata): ReadMetadata
    {
        $metadata ?? throw self::violation();
        $warnings = [];
        foreach ($metadata->getWarnings() as $warning) {
            // The daemon's warning text is dropped; the code is the contract.
            $warnings[] = match ($warning->getCode()) {
                Code::CODE_HISTORY_UNAVAILABLE => Warning::HistoryUnavailable,
                Code::CODE_TRUNCATED => Warning::Truncated,
                Code::CODE_STALE => Warning::Stale,
                // A warning added later still says the answer is not the whole one.
                default => Warning::Incomplete,
            };
        }

        return new ReadMetadata(
            UnsignedDecimal::fromWire($metadata->getPosition()),
            self::time($metadata->getEffectiveTimeNs()),
            self::time($metadata->getKnownAtNs()),
            $warnings,
        );
    }

    public static function resourceType(Wire\ResourceType $type): ResourceType
    {
        $properties = [];
        foreach ($type->getProperties() as $property) {
            $properties[] = new PropertyType(
                $property->getName(),
                $property->getValueType(),
                self::strings($property->getFacets()),
                $property->getUnit(),
                self::strings($property->getEnumValues()),
                $property->getSchemaPath(),
                $property->getBinding(),
                $property->getDescription(),
            );
        }

        return new ResourceType(
            $type->getType(),
            $type->getSchemaVersion(),
            $type->getCollection(),
            $type->getParentType(),
            $properties,
            self::strings($type->getAliasKinds()),
            $type->getDescription(),
            $type->getDeprecated(),
        );
    }

    public static function source(?Wire\Source $source): Source
    {
        $source ?? throw self::violation();
        $settings = [];
        foreach ($source->getSettings() as $name => $value) {
            if (!is_string($name) && !is_int($name) || !is_string($value)) {
                throw self::violation();
            }
            $settings[(string) $name] = $value;
        }
        ksort($settings);

        return new Source(
            $source->getId(),
            new SourceDefinition($source->getName(), $source->getConnector(), $source->getScopeId(), $source->getEndpoint(), $source->getCredentialRef(), $settings, $source->getEnabled()),
            UnsignedDecimal::fromWire($source->getRevision()),
        );
    }

    public static function sourceStatus(Wire\SourceStatus $status): SourceStatus
    {
        $models = [];
        foreach ($status->getAdvertisedModels() as $model) {
            $models[] = new AdvertisedModel($model->getName(), $model->getOrganization(), $model->getVersion());
        }

        return new SourceStatus(
            $status->getSourceId(),
            match ($status->getPhase()) {
                Phase::PHASE_DISABLED => SourcePhase::Disabled,
                Phase::PHASE_CONNECTING => SourcePhase::Connecting,
                Phase::PHASE_SYNCHRONIZING => SourcePhase::Synchronizing,
                Phase::PHASE_LIVE => SourcePhase::Live,
                Phase::PHASE_DEGRADED => SourcePhase::Degraded,
                default => throw self::violation(),
            },
            self::time($status->getLastSuccessNs()),
            self::time($status->getLastFullSyncNs()),
            UnsignedDecimal::fromWire($status->getLastAppliedPosition()),
            $status->getLastError(),
            UnsignedDecimal::fromWire($status->getResourcesObserved()),
            UnsignedDecimal::fromWire($status->getUnmodeledProperties()),
            $status->getLastRefusal(),
            $models,
            self::time($status->getAdvertisedAtNs()),
        );
    }

    /**
     * @param iterable<mixed> $values
     * @return list<string>
     */
    public static function strings(iterable $values): array
    {
        $strings = [];
        foreach ($values as $value) {
            $strings[] = is_string($value) ? $value : throw self::violation();
        }

        return $strings;
    }

    private static function property(Wire\Property $property): Property
    {
        $state = match ($property->getState()) {
            Wire\PropertyState::PROPERTY_STATE_PRESENT => PropertyState::Present,
            Wire\PropertyState::PROPERTY_STATE_UNKNOWN => PropertyState::Unknown,
            Wire\PropertyState::PROPERTY_STATE_STALE => PropertyState::Stale,
            Wire\PropertyState::PROPERTY_STATE_UNSUPPORTED => PropertyState::Unsupported,
            Wire\PropertyState::PROPERTY_STATE_DELETED => PropertyState::Deleted,
            // Carries no value: only PRESENT and STALE do, whatever was sent.
            Wire\PropertyState::PROPERTY_STATE_UNMODELED => PropertyState::Unmodeled,
            default => throw self::violation(),
        };
        $value = null;
        if ($state === PropertyState::Present || $state === PropertyState::Stale) {
            $value = ValueMapper::map($property->getValue() ?? throw self::violation());
        }
        $provenance = $property->getProvenance();

        return new Property(
            $property->getName(),
            match ($property->getFacet()) {
                Wire\Facet::FACET_DESIRED_CONFIG => Facet::DesiredConfig,
                Wire\Facet::FACET_REPORTED_CONFIG => Facet::ReportedConfig,
                Wire\Facet::FACET_OBSERVED_STATE => Facet::ObservedState,
                Wire\Facet::FACET_DERIVED => Facet::Derived,
                default => throw self::violation(),
            },
            $state,
            $value,
            $provenance === null ? null : new Provenance($provenance->getSourceId(), $provenance->getObservationId(), $provenance->getSchemaPath(), self::time($provenance->getSourceTimeNs())),
            self::time($property->getEffectiveFromNs()),
            self::time($property->getRecordedAtNs()),
        );
    }

    private static function time(int|string $nanos): ?string
    {
        return GraphTime::format((int) $nanos);
    }

    private static function violation(): GraphInternal
    {
        return new GraphInternal('The graph daemon sent an answer outside the contract.');
    }

    private function __construct() {}
}
