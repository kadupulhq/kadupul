<?php

declare(strict_types=1);

/*
 * SPDX-FileCopyrightText: 2026 The Kadupul project and contributors
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

namespace Kadupul\Tests\ResourceGraph\GrpcWebClientContract;

use Google\Protobuf\Internal\Message;
use Kadupul\Graph\Rpc\V1 as Wire;
use Kadupul\IdentityAccess\Contract\GraphAccessGrants;
use Kadupul\IdentityAccess\Contract\GraphScopeGrant;
use Kadupul\ResourceGraph\Application\Error\GraphDeadlineExceeded;
use Kadupul\ResourceGraph\Application\Error\GraphInternal;
use Kadupul\ResourceGraph\Application\Error\GraphNotFound;
use Kadupul\ResourceGraph\Application\Error\GraphResourceExhausted;
use Kadupul\ResourceGraph\Application\Error\GraphUnavailable;
use Kadupul\ResourceGraph\Domain\PageCursor;
use Kadupul\ResourceGraph\Domain\PropertyState;
use Kadupul\ResourceGraph\Domain\ReadSelection;
use Kadupul\ResourceGraph\Domain\ResourceFilter;
use Kadupul\ResourceGraph\Domain\SourceDefinition;
use Kadupul\ResourceGraph\Domain\SourcePhase;
use Kadupul\ResourceGraph\Infrastructure\Grpc\GrpcGraphAdministration;
use Kadupul\ResourceGraph\Infrastructure\Grpc\GrpcGraphReader;
use Kadupul\ResourceGraph\Infrastructure\Grpc\GrpcWebClient;
use Kadupul\ResourceGraph\Infrastructure\Grpc\GrpcWebCodec;
use Kadupul\Tests\ResourceGraph\GraphFixtures;
use PHPUnit\Framework\TestCase;

// The real client against a canned responder on a real Unix socket. The daemon is not involved.

abstract class ResponderFixture extends TestCase
{
    protected string $directory;
    /** @var resource */
    private $process;
    /** @var array<int, resource> */
    private array $pipes = [];

    protected function setUp(): void
    {
        // A Unix socket path is limited to about 100 bytes.
        $this->directory = sys_get_temp_dir() . '/kg' . bin2hex(random_bytes(4));
        mkdir($this->directory, 0700);
        $process = proc_open([PHP_BINARY, __DIR__ . '/grpc-web-responder.php', $this->directory], [1 => ['pipe', 'w']], $this->pipes);
        self::assertIsResource($process);
        $this->process = $process;
        self::assertSame("ready\n", fgets($this->pipes[1]));
    }

    protected function tearDown(): void
    {
        proc_terminate($this->process);
        fclose($this->pipes[1]);
        proc_close($this->process);
        foreach (['s', 'request', 'response'] as $file) {
            if (file_exists("$this->directory/$file")) {
                unlink("$this->directory/$file");
            }
        }
        rmdir($this->directory);
    }

    protected function client(int $deadlineMs = 5000, int $limit = 4_210_688): GrpcWebClient
    {
        return new GrpcWebClient("$this->directory/s", $deadlineMs, $limit);
    }

    /** @param list<string> $headers */
    protected function answer(string $body, array $headers = [], int $delayMs = 0, string $status = '200 OK'): void
    {
        $head = "HTTP/1.1 $status\r\nContent-Type: application/grpc-web+proto\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n"
            . implode('', array_map(static fn(string $header): string => "$header\r\n", $headers));
        file_put_contents("$this->directory/response", json_encode(['delay_ms' => $delayMs, 'bytes' => base64_encode("$head\r\n$body")], JSON_THROW_ON_ERROR));
    }

    protected function reply(Message $message): void
    {
        $trailer = "grpc-status:0\r\n";
        $this->answer(GrpcWebCodec::frame($message->serializeToString()) . "\x80" . pack('N', strlen($trailer)) . $trailer);
    }

    /**
     * The request the responder received: its head, and its message decoded into $into.
     *
     * @return array{string, Message}
     */
    protected function received(Message $into): array
    {
        [$head, $body] = explode("\r\n\r\n", (string) file_get_contents("$this->directory/request"), 2);
        $into->mergeFromString(substr($body, 5));

        return [$head, $into];
    }

    protected static function access(): GraphAccessGrants
    {
        return new GraphAccessGrants('user:12', [new GraphScopeGrant(GraphFixtures::SCOPE, true, false)], 7);
    }
}

uses(ResponderFixture::class);

function wireResource(): Wire\Resource
{
    $value = new Wire\Value();
    $value->setUintValue(-1);

    return new Wire\Resource([
        'id' => GraphFixtures::RESOURCE, 'type' => 'ietf.network/Node', 'schema_version' => '1', 'scope_id' => GraphFixtures::SCOPE,
        'lifecycle' => Wire\Lifecycle::LIFECYCLE_ACTIVE, 'revision' => 2, 'name' => 'switch1', 'path' => 'lab/switch1',
        'properties' => [
            new Wire\Property(['name' => 'octets', 'facet' => Wire\Facet::FACET_OBSERVED_STATE, 'state' => Wire\PropertyState::PROPERTY_STATE_PRESENT, 'value' => $value]),
            // A value sent with UNKNOWN is not passed on.
            new Wire\Property(['name' => 'speed', 'facet' => Wire\Facet::FACET_OBSERVED_STATE, 'state' => Wire\PropertyState::PROPERTY_STATE_UNKNOWN, 'value' => $value]),
        ],
    ]);
}

test('a read sends gRPC-Web with its deadline and the access context', function (): void {
    $this->reply(new Wire\GetResourceResponse(['resource' => wireResource(), 'metadata' => new Wire\ReadMetadata(['position' => 9])]));

    $result = (new GrpcGraphReader($this->client(1500)))->getResource(self::access(), GraphFixtures::RESOURCE, new ReadSelection(5, 6, true));

    [$head, $request] = $this->received(new Wire\GetResourceRequest());
    expect($head)->toStartWith('POST /kadupul.graph.v1.GraphRead/GetResource HTTP/1.1')
        ->toContain('Content-Type: application/grpc-web+proto')
        ->toContain('grpc-timeout: 1500m')
        ->and($request->getId())->toBe(GraphFixtures::RESOURCE)
        ->and($request->getAccess()->getPrincipal())->toBe('user:12')
        ->and((int) $request->getAccess()->getPolicyVersion())->toBe(7)
        ->and($request->getAccess()->getRequestId())->toMatch('/\A[0-9a-f]{32}\z/')
        ->and($request->getAccess()->getGrants()[0]->getEffect())->toBe(Wire\Effect::EFFECT_DENY)
        ->and($request->getAccess()->getGrants()[0]->getInherit())->toBeFalse()
        ->and($request->getOptions()->getIncludeAliases())->toBeTrue()
        ->and($result->resource->properties[0]->value?->value)->toBe('18446744073709551615')
        ->and($result->resource->properties[1]->state)->toBe(PropertyState::Unknown)
        ->and($result->resource->properties[1]->value)->toBeNull()
        ->and($result->metadata->position)->toBe('9');
});

test('a list sends its filter and page and reads the next token', function (): void {
    $this->reply(new Wire\ListResourcesResponse(['resources' => [wireResource()], 'next_page_token' => 'n', 'metadata' => new Wire\ReadMetadata()]));

    $page = (new GrpcGraphReader($this->client()))->listResources(self::access(), new ResourceFilter('ietf.network/Node', GraphFixtures::SCOPE, true), new PageCursor(25, 't'), new ReadSelection());

    [, $request] = $this->received(new Wire\ListResourcesRequest());
    expect($request->getType())->toBe('ietf.network/Node')
        ->and($request->getIncludeDescendantScopes())->toBeTrue()
        ->and($request->getPage()->getPageSize())->toBe(25)
        ->and($request->getPage()->getPageToken())->toBe('t')
        ->and($page->nextPageToken)->toBe('n')
        ->and($page->resources)->toHaveCount(1);
});

test('administrative calls carry the actor, the key and an exact revision', function (): void {
    $admin = new GrpcGraphAdministration($this->client());
    $this->reply(new Wire\ScopeChange(['scope' => new Wire\Scope(['id' => GraphFixtures::SCOPE, 'name' => 'lab', 'revision' => 4]), 'position' => 11]));

    $change = $admin->renameScope('user:1', 'key-1', GraphFixtures::SCOPE, 'lab', '18446744073709551615');

    [$head, $request] = $this->received(new Wire\RenameScopeRequest());
    expect($head)->toStartWith('POST /kadupul.graph.v1.GraphAdmin/RenameScope ')
        ->and($request->getActor()->getPrincipal())->toBe('user:1')
        ->and($request->getIdempotencyKey())->toBe('key-1')
        ->and((string) $request->getExpectedRevision())->toBe('-1')
        ->and($change->position)->toBe('11')
        ->and($change->scope->revision)->toBe('4');

    $this->reply(new Wire\SourceChange(['source' => new Wire\Source(['id' => GraphFixtures::SOURCE, 'name' => 'sw', 'settings' => ['target' => 'sw'], 'enabled' => true]), 'position' => 12]));
    $source = $admin->upsertSource('user:1', 'key-2', new SourceDefinition('sw', 'gnmi', GraphFixtures::SCOPE, 'sw:57400', 'file:sw.toml', ['target' => 'sw'], true));
    [, $upsert] = $this->received(new Wire\UpsertSourceRequest());
    expect($upsert->getSource()->getCredentialRef())->toBe('file:sw.toml')
        ->and($source->source->definition->settings)->toBe(['target' => 'sw']);

    $this->reply(new Wire\SourceStatus(['source_id' => GraphFixtures::SOURCE, 'phase' => Wire\SourceStatus\Phase::PHASE_LIVE, 'resources_observed' => 3]));
    expect($admin->sourceStatus('sw')->phase)->toBe(SourcePhase::Live);

    $this->reply(new Wire\GetStatusResponse(['ready' => true, 'root_scope_id' => GraphFixtures::ROOT, 'contract_versions' => ['v1']]));
    expect($admin->status()->rootScopeId)->toBe(GraphFixtures::ROOT);
});

test('a trailers-only status in the HTTP headers is an exception', function (): void {
    $this->answer('', ['grpc-status: 5', 'grpc-message: gone']);

    expect(fn() => (new GrpcGraphReader($this->client()))->listResourceTypes())->toThrow(GraphNotFound::class, 'gone');
});

test('a response over the limit is refused while it is read', function (): void {
    $this->answer(GrpcWebCodec::frame(str_repeat('x', 2000)));

    expect(fn() => (new GrpcGraphReader($this->client(limit: 1000)))->listResourceTypes())->toThrow(GraphResourceExhausted::class);
});

test('the deadline is enforced by the client', function (): void {
    $this->answer('', delayMs: 3000);
    $started = microtime(true);

    expect(fn() => (new GrpcGraphReader($this->client(200)))->listResourceTypes())->toThrow(GraphDeadlineExceeded::class)
        ->and(microtime(true) - $started)->toBeLessThan(2.0);
});

test('a broken or failing server is an error', function (): void {
    $this->answer(GrpcWebCodec::frame('abc'));
    expect(fn() => (new GrpcGraphReader($this->client()))->listResourceTypes())->toThrow(GraphInternal::class);

    $this->answer('nope', status: '500 Internal Server Error');
    expect(fn() => (new GrpcGraphReader($this->client()))->listResourceTypes())->toThrow(GraphUnavailable::class);
});

test('an unset or absent socket is unavailable and the path is not named', function (?string $socket): void {
    try {
        (new GrpcGraphReader(new GrpcWebClient($socket, 500)))->listResourceTypes();
        $this->fail('The call succeeded.');
    } catch (GraphUnavailable $error) {
        expect($error->getMessage())->not->toContain('/nonexistent');
    }
})->with([null, '', '/nonexistent/graphd.sock']);
