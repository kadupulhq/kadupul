<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\GraphContract;

use Kadupul\Graph\Rpc\V1\AccessContext;
use Kadupul\Graph\Rpc\V1\Alias;
use Kadupul\Graph\Rpc\V1\Effect;
use Kadupul\Graph\Rpc\V1\Facet;
use Kadupul\Graph\Rpc\V1\Lifecycle;
use Kadupul\Graph\Rpc\V1\ListResourcesResponse;
use Kadupul\Graph\Rpc\V1\Property;
use Kadupul\Graph\Rpc\V1\PropertyState;
use Kadupul\Graph\Rpc\V1\Provenance;
use Kadupul\Graph\Rpc\V1\ReadMetadata;
use Kadupul\Graph\Rpc\V1\ReadWarning;
use Kadupul\Graph\Rpc\V1\Resource;
use Kadupul\Graph\Rpc\V1\ScopeGrant;
use Kadupul\Graph\Rpc\V1\Value;
use Kadupul\Graph\Rpc\V1\ValueList;

/**
 * Decoded contract messages as canonical proto3 JSON, read through the
 * generated getters, for comparison with graphd/fixtures/golden.
 */
final class CanonicalJson
{
    /**
     * A uint64 getter result as an unsigned decimal string. The protobuf PHP
     * runtime holds uint64 in a signed integer, so values above 2^63-1 arrive
     * negative. "%u" prints the same 64 bits as unsigned. This is the
     * conversion the application must apply to every uint64 field; it must
     * never cast through float.
     */
    public static function unsigned(int|string $raw): string
    {
        return is_string($raw) ? $raw : sprintf('%u', $raw);
    }

    /** @return array<string, mixed> */
    public static function value(Value $message): array
    {
        return match ($message->getKind()) {
            '' => [],
            'string_value' => ['stringValue' => $message->getStringValue()],
            'bool_value' => ['boolValue' => $message->getBoolValue()],
            'int_value' => ['intValue' => (string) $message->getIntValue()],
            'uint_value' => ['uintValue' => self::unsigned($message->getUintValue())],
            'double_value' => ['doubleValue' => $message->getDoubleValue()],
            'decimal_value' => ['decimalValue' => $message->getDecimalValue()],
            'bytes_value' => ['bytesValue' => base64_encode($message->getBytesValue())],
            'enum_value' => ['enumValue' => $message->getEnumValue()],
            'time_value' => ['timeValue' => (string) $message->getTimeValue()],
            'list_value' => ['listValue' => self::valueList($message->getListValue() ?? new ValueList())],
            default => throw new \UnexpectedValueException('Unknown value kind ' . $message->getKind()),
        };
    }

    /** @return array<string, mixed> */
    public static function valueList(ValueList $message): array
    {
        return self::present(['values' => self::each($message->getValues(), self::value(...))]);
    }

    /** @return array<string, mixed> */
    public static function resource(Resource $message): array
    {
        return self::present([
            'id' => $message->getId(),
            'type' => $message->getType(),
            'schemaVersion' => $message->getSchemaVersion(),
            'scopeId' => $message->getScopeId(),
            'lifecycle' => self::name(Lifecycle::class, $message->getLifecycle()),
            'revision' => self::wide($message->getRevision(), true),
            'parentId' => $message->getParentId(),
            'name' => $message->getName(),
            'properties' => self::each($message->getProperties(), self::property(...)),
            'aliases' => self::each($message->getAliases(), self::alias(...)),
            'effectiveFromNs' => self::wide($message->getEffectiveFromNs()),
            'recordedAtNs' => self::wide($message->getRecordedAtNs()),
            'path' => $message->getPath(),
        ]);
    }

    /** @return array<string, mixed> */
    public static function accessContext(AccessContext $message): array
    {
        return self::present([
            'principal' => $message->getPrincipal(),
            'grants' => self::each($message->getGrants(), static fn(ScopeGrant $grant): array => self::present([
                'scopeId' => $grant->getScopeId(),
                'effect' => self::name(Effect::class, $grant->getEffect()),
                'inherit' => $grant->getInherit() ? true : null,
            ])),
            'requestId' => $message->getRequestId(),
            'policyVersion' => self::wide($message->getPolicyVersion(), true),
        ]);
    }

    /** @return array<string, mixed> */
    public static function listResourcesResponse(ListResourcesResponse $message): array
    {
        $metadata = $message->getMetadata();

        return self::present([
            'resources' => self::each($message->getResources(), self::resource(...)),
            'nextPageToken' => $message->getNextPageToken(),
            'metadata' => $metadata instanceof ReadMetadata ? self::metadata($metadata) : null,
        ]);
    }

    /** @return array<string, mixed> */
    private static function metadata(ReadMetadata $message): array
    {
        return self::present([
            'position' => self::wide($message->getPosition(), true),
            'effectiveTimeNs' => self::wide($message->getEffectiveTimeNs()),
            'knownAtNs' => self::wide($message->getKnownAtNs()),
            'warnings' => self::each($message->getWarnings(), static fn(ReadWarning $warning): array => self::present([
                'code' => self::name(ReadWarning\Code::class, $warning->getCode()),
                'message' => $warning->getMessage(),
            ])),
        ]);
    }

    /** @return array<string, mixed> */
    private static function property(Property $message): array
    {
        $value = $message->getValue();
        $provenance = $message->getProvenance();

        return self::present([
            'name' => $message->getName(),
            'facet' => self::name(Facet::class, $message->getFacet()),
            'state' => self::name(PropertyState::class, $message->getState()),
            'value' => $value instanceof Value ? self::value($value) : null,
            'provenance' => $provenance instanceof Provenance ? self::present([
                'sourceId' => $provenance->getSourceId(),
                'observationId' => $provenance->getObservationId(),
                'schemaPath' => $provenance->getSchemaPath(),
                'sourceTimeNs' => self::wide($provenance->getSourceTimeNs()),
            ]) : null,
            'effectiveFromNs' => self::wide($message->getEffectiveFromNs()),
            'recordedAtNs' => self::wide($message->getRecordedAtNs()),
        ]);
    }

    /** @return array<string, mixed> */
    private static function alias(Alias $message): array
    {
        return self::present([
            'provider' => $message->getProvider(),
            'authority' => $message->getAuthority(),
            'scopeId' => $message->getScopeId(),
            'resourceType' => $message->getResourceType(),
            'kind' => $message->getKind(),
            'value' => $message->getValue(),
            'incarnation' => $message->getIncarnation(),
            'validFromNs' => self::wide($message->getValidFromNs()),
            'validToNs' => self::wide($message->getValidToNs()),
            'recordedAtNs' => self::wide($message->getRecordedAtNs()),
            'resourceId' => $message->getResourceId(),
        ]);
    }

    /** A 64-bit integer field: a decimal string, left out when zero. */
    private static function wide(int|string $raw, bool $unsigned = false): ?string
    {
        $text = $unsigned ? self::unsigned($raw) : (string) $raw;

        return $text === '0' ? null : $text;
    }

    /** @param class-string<Effect|Facet|Lifecycle|PropertyState|ReadWarning\Code> $enum */
    private static function name(string $enum, int $number): ?string
    {
        if ($number === 0) {
            return null;
        }
        $name = $enum::name($number);

        return is_string($name) ? $name : (string) $number;
    }

    /**
     * @param iterable<mixed> $items
     * @return list<mixed>
     */
    private static function each(iterable $items, callable $render): array
    {
        $out = [];
        foreach ($items as $item) {
            $out[] = $render($item);
        }

        return $out;
    }

    /**
     * Proto3 JSON leaves out default values outside a oneof.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private static function present(array $fields): array
    {
        return array_filter($fields, static fn(mixed $value): bool => $value !== null && $value !== '' && $value !== []);
    }
}
