<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\ResourceGraph\Infrastructure\Grpc;

use Google\Protobuf\Internal\Message;
use Kadupul\Graph\Rpc\V1 as Wire;
use Kadupul\IdentityAccess\Contract\GraphAccessGrants;
use Kadupul\Graph\Rpc\V1\Actor;
use Kadupul\Graph\Rpc\V1\CreateScopeRequest;
use Kadupul\Graph\Rpc\V1\GetSourceStatusRequest;
use Kadupul\Graph\Rpc\V1\GetStatusRequest;
use Kadupul\Graph\Rpc\V1\GetStatusResponse;
use Kadupul\Graph\Rpc\V1\ListSourcesRequest;
use Kadupul\Graph\Rpc\V1\ListSourcesResponse;
use Kadupul\Graph\Rpc\V1\MoveScopeRequest;
use Kadupul\Graph\Rpc\V1\RenameScopeRequest;
use Kadupul\Graph\Rpc\V1\UpsertSourceRequest;
use Kadupul\ResourceGraph\Application\Error\GraphInvalidArgument;
use Kadupul\ResourceGraph\Application\Port\GraphAdministration;
use Kadupul\ResourceGraph\Domain\DaemonStatus;
use Kadupul\ResourceGraph\Domain\PageCursor;
use Kadupul\ResourceGraph\Domain\ReadSelection;
use Kadupul\ResourceGraph\Domain\ScopeChange;
use Kadupul\ResourceGraph\Domain\ScopePage;
use Kadupul\ResourceGraph\Domain\ScopeResult;
use Kadupul\ResourceGraph\Domain\SourceChange;
use Kadupul\ResourceGraph\Domain\SourceDefinition;
use Kadupul\ResourceGraph\Domain\SourceStatus;
use Kadupul\ResourceGraph\Domain\UnsignedDecimal;

final readonly class GrpcGraphAdministration implements GraphAdministration
{
    private const string SERVICE = 'kadupul.graph.v1.GraphAdmin/';

    public function __construct(private GrpcWebClient $client) {}

    #[\Override]
    public function status(): DaemonStatus
    {
        $response = new GetStatusResponse();
        $this->client->unary(self::SERVICE . 'GetStatus', new GetStatusRequest(), $response);

        return new DaemonStatus(
            MessageMapper::strings($response->getContractVersions()),
            $response->getDaemonVersion(),
            UnsignedDecimal::fromWire($response->getPosition()),
            $response->getReady(),
            UnsignedDecimal::fromWire($response->getResourceCount()),
            UnsignedDecimal::fromWire($response->getRelationshipCount()),
            $response->getInstallationId(),
            $response->getRootScopeId(),
            $response->getStoreWritable(),
            $response->getStoreError(),
        );
    }

    #[\Override]
    public function createScope(string $principal, string $idempotencyKey, string $parentId, string $name, string $kind): ScopeChange
    {
        return $this->change('CreateScope', new CreateScopeRequest([
            'actor' => self::actor($principal), 'idempotency_key' => $idempotencyKey, 'parent_id' => $parentId, 'name' => $name, 'kind' => $kind,
        ]));
    }

    #[\Override]
    public function moveScope(string $principal, string $idempotencyKey, string $scopeId, string $parentId, string $expectedRevision): ScopeChange
    {
        $request = new MoveScopeRequest(['actor' => self::actor($principal), 'idempotency_key' => $idempotencyKey, 'scope_id' => $scopeId, 'new_parent_id' => $parentId]);
        $request->setExpectedRevision(self::revision($expectedRevision));

        return $this->change('MoveScope', $request);
    }

    #[\Override]
    public function renameScope(string $principal, string $idempotencyKey, string $scopeId, string $name, string $expectedRevision): ScopeChange
    {
        $request = new RenameScopeRequest(['actor' => self::actor($principal), 'idempotency_key' => $idempotencyKey, 'scope_id' => $scopeId, 'new_name' => $name]);
        $request->setExpectedRevision(self::revision($expectedRevision));

        return $this->change('RenameScope', $request);
    }

    #[\Override]
    public function getScope(GraphAccessGrants $access, string $id): ScopeResult
    {
        return ScopeCalls::get($this->client, $access, $id, new ReadSelection());
    }

    #[\Override]
    public function listScopes(GraphAccessGrants $access, string $parentId, PageCursor $page): ScopePage
    {
        return ScopeCalls::list($this->client, $access, $parentId, $page, new ReadSelection());
    }

    #[\Override]
    public function upsertSource(string $principal, string $idempotencyKey, SourceDefinition $source): SourceChange
    {
        $response = new Wire\SourceChange();
        $this->client->unary(self::SERVICE . 'UpsertSource', new UpsertSourceRequest([
            'actor' => self::actor($principal),
            'idempotency_key' => $idempotencyKey,
            'source' => new Wire\Source([
                'name' => $source->name,
                'connector' => $source->connector,
                'scope_id' => $source->scopeId,
                'endpoint' => $source->endpoint,
                'credential_ref' => $source->credentialRef,
                'enabled' => $source->enabled,
                'settings' => $source->settings,
            ]),
        ]), $response);

        return new SourceChange(MessageMapper::source($response->getSource()), UnsignedDecimal::fromWire($response->getPosition()));
    }

    #[\Override]
    public function listSources(): array
    {
        $response = new ListSourcesResponse();
        $this->client->unary(self::SERVICE . 'ListSources', new ListSourcesRequest(), $response);
        $sources = [];
        foreach ($response->getSources() as $source) {
            $sources[] = MessageMapper::source($source);
        }

        return $sources;
    }

    #[\Override]
    public function sourceStatus(string $source): SourceStatus
    {
        $response = new Wire\SourceStatus();
        $this->client->unary(self::SERVICE . 'GetSourceStatus', new GetSourceStatusRequest(['source' => $source]), $response);

        return MessageMapper::sourceStatus($response);
    }

    private function change(string $method, Message $request): ScopeChange
    {
        $response = new Wire\ScopeChange();
        $this->client->unary(self::SERVICE . $method, $request, $response);

        return new ScopeChange(MessageMapper::scope($response->getScope()), UnsignedDecimal::fromWire($response->getPosition()));
    }

    private static function actor(string $principal): Actor
    {
        return new Actor(['principal' => $principal, 'request_id' => Requests::id()]);
    }

    /**
     * The runtime reads a uint64 string through intval(), which stops at the
     * signed maximum, so a larger one is handed over as its two's complement.
     */
    private static function revision(string $decimal): int
    {
        if (preg_match('/\A\d{1,20}\z/D', $decimal) !== 1) {
            throw new GraphInvalidArgument('The revision is not a whole number.');
        }
        $value = gmp_init($decimal, 10);
        if (gmp_cmp($value, gmp_sub(gmp_pow(2, 64), 1)) > 0) {
            throw new GraphInvalidArgument('The revision is not a whole number.');
        }

        return gmp_intval(gmp_cmp($value, PHP_INT_MAX) > 0 ? gmp_sub($value, gmp_pow(2, 64)) : $value);
    }
}
