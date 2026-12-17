<?php

/**
 * Model Context Protocol SDK for PHP
 *
 * (c) 2026 Logiscape LLC <https://logiscape.com>
 *
 * @package    logiscape/mcp-sdk-php
 * @license    MIT License
 * @link       https://github.com/logiscape/mcp-sdk-php
 *
 * Filename: tests/Server/ServerExtensionMethodTest.php
 */

declare(strict_types=1);

namespace Mcp\Tests\Server;

use Mcp\Server\InitializationOptions;
use Mcp\Server\ServerSession;
use Mcp\Server\Transport\Transport;
use Mcp\Shared\ErrorData;
use Mcp\Shared\McpError;
use Mcp\Types\JsonRpcMessage;
use Mcp\Types\JSONRPCError;
use Mcp\Types\JSONRPCNotification;
use Mcp\Types\JSONRPCRequest;
use Mcp\Types\JSONRPCResponse;
use Mcp\Types\ListToolsResult;
use Mcp\Types\MetaKeys;
use Mcp\Types\NotificationParams;
use Mcp\Types\RequestId;
use Mcp\Types\RequestParams;
use Mcp\Types\Result;
use Mcp\Types\ServerCapabilities;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A handler registered for a method the SDK has no typed request class for
 * (an extension method such as the Skills extension's `skills/list`) must
 * be called, on both protocol eras.
 *
 * Typed request construction threw UnknownMethodException for every such
 * method and the session answered -32601 before any handler lookup, so
 * Server::registerHandler() accepted the handler but it could never run
 * (GitHub issue #69). A method with no registered handler must keep
 * getting -32601 exactly as before.
 *
 * A notification with an unknown method, which JSON-RPC never answers,
 * used to end a stdio server with an uncaught InvalidArgumentException;
 * it is now dropped, and a registered handler for it is called.
 *
 * Messages go through BaseSession::handleIncomingMessage(), the real wire
 * intake path.
 */
final class ServerExtensionMethodTest extends TestCase
{
    /**
     * @param array<string, callable> $handlers
     * @param array<string, callable> $notificationHandlers
     * @return array{ExtensionMethodTestTransport, ExtensionMethodTestSession}
     */
    private function makeSession(array $handlers = [], array $notificationHandlers = []): array
    {
        $transport = new ExtensionMethodTestTransport();
        $session = new ExtensionMethodTestSession($transport, new InitializationOptions(
            serverName: 'extension-method-test',
            serverVersion: '1.0.0',
            capabilities: new ServerCapabilities()
        ));
        $session->registerHandlers($handlers + [
            'tools/list' => fn () => new ListToolsResult([]),
        ]);
        $session->registerNotificationHandlers($notificationHandlers);

        return [$transport, $session];
    }

    /** @return array<string, mixed> A complete modern request envelope. */
    private static function envelope(): array
    {
        return [
            MetaKeys::PROTOCOL_VERSION => '2026-07-28',
            MetaKeys::CLIENT_INFO => ['name' => 'extension-client', 'version' => '1.0.0'],
            MetaKeys::CLIENT_CAPABILITIES => [],
        ];
    }

    /** @param array<string, mixed> $params */
    private static function request(string $method, array $params, int $id = 1): JsonRpcMessage
    {
        return new JsonRpcMessage(new JSONRPCRequest(
            jsonrpc: '2.0',
            id: new RequestId($id),
            method: $method,
            params: new ExtensionMethodWireParams($params)
        ));
    }

    /** @param array<string, mixed> $params */
    private static function notification(string $method, array $params = []): JsonRpcMessage
    {
        $wireParams = null;
        if ($params !== []) {
            $wireParams = new NotificationParams();
            $wireParams->applyWireFields($params);
        }

        return new JsonRpcMessage(new JSONRPCNotification(jsonrpc: '2.0', params: $wireParams, method: $method));
    }

    private function initializeLegacy(ExtensionMethodTestSession $session, ExtensionMethodTestTransport $transport): void
    {
        $session->processIncoming(self::request('initialize', [
            'protocolVersion' => '2025-11-25',
            'capabilities' => [],
            'clientInfo' => ['name' => 'legacy-client', 'version' => '1.0.0'],
        ], 100));
        $session->processIncoming(self::notification('notifications/initialized'));
        $transport->writtenMessages = [];
    }

    /** @return array<string, mixed> The single message written, as it goes on the wire. */
    private function onlyWireMessage(ExtensionMethodTestTransport $transport): array
    {
        $this->assertCount(1, $transport->writtenMessages);

        return json_decode((string) json_encode($transport->writtenMessages[0]), true);
    }

    private static function skillsList(?RequestParams &$received = null): callable
    {
        return function (?RequestParams $params) use (&$received): Result {
            $received = $params;
            $result = new Result();
            $result->skills = [['uri' => 'skill://pdf/SKILL.md']];
            $result->nextCursor = 'page-2';

            return $result;
        };
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function eraProvider(): iterable
    {
        yield 'legacy (2025-11-25)' => [false];
        yield 'modern (2026-07-28)' => [true];
    }

    /**
     * A registered handler for an extension method is called with the
     * request's params (extra fields and _meta), and its result fields
     * reach the client.
     */
    #[DataProvider('eraProvider')]
    public function testRegisteredExtensionMethodIsDispatched(bool $modern): void
    {
        $received = null;
        [$transport, $session] = $this->makeSession(['skills/list' => self::skillsList($received)]);

        $params = ['cursor' => 'page-1', 'uri' => 'skill://pdf/SKILL.md'];
        if ($modern) {
            $params['_meta'] = self::envelope();
        } else {
            $this->initializeLegacy($session, $transport);
            $params['_meta'] = ['progressToken' => 'p-1'];
        }
        $session->processIncoming(self::request('skills/list', $params, 2));

        $wire = $this->onlyWireMessage($transport);
        $this->assertSame(2, $wire['id']);
        $this->assertArrayNotHasKey('error', $wire, 'Handler must run instead of -32601: ' . json_encode($wire));
        $this->assertSame([['uri' => 'skill://pdf/SKILL.md']], $wire['result']['skills']);
        $this->assertSame('page-2', $wire['result']['nextCursor']);
        if ($modern) {
            $this->assertSame('complete', $wire['result']['resultType']);
        } else {
            $this->assertArrayNotHasKey('resultType', $wire['result']);
        }

        $this->assertInstanceOf(RequestParams::class, $received);
        $this->assertSame('page-1', $received->cursor);
        $this->assertSame('skill://pdf/SKILL.md', $received->uri);
        $this->assertNotNull($received->_meta);
        if (!$modern) {
            $this->assertSame('p-1', $received->_meta->progressToken);
        }
    }

    /**
     * An unknown method with no registered handler keeps today's answer:
     * -32601 with the request id, on both eras and before initialize.
     */
    #[DataProvider('eraProvider')]
    public function testUnregisteredUnknownMethodStillGetsMethodNotFound(bool $modern): void
    {
        [$transport, $session] = $this->makeSession(['skills/list' => self::skillsList()]);

        if (!$modern) {
            $this->initializeLegacy($session, $transport);
        }
        $session->processIncoming(self::request('no/such', $modern ? ['_meta' => self::envelope()] : [], 3));

        $wire = $this->onlyWireMessage($transport);
        $this->assertSame(3, $wire['id']);
        $this->assertSame(-32601, $wire['error']['code']);
        $this->assertSame('Method not found: no/such', $wire['error']['message']);
    }

    public function testUnregisteredUnknownMethodBeforeInitializeGetsMethodNotFound(): void
    {
        [$transport, $session] = $this->makeSession(['skills/list' => self::skillsList()]);

        $session->processIncoming(self::request('no/such', [], 4));

        $wire = $this->onlyWireMessage($transport);
        $this->assertSame(-32601, $wire['error']['code']);
    }

    /**
     * On the modern path the envelope checks still run before dispatch, as
     * for built-in methods: an unsupported version is rejected and the
     * handler never runs.
     */
    public function testModernExtensionMethodWithUnsupportedVersionIsRejectedBeforeDispatch(): void
    {
        $received = null;
        [$transport, $session] = $this->makeSession(['skills/list' => self::skillsList($received)]);

        $envelope = self::envelope();
        $envelope[MetaKeys::PROTOCOL_VERSION] = '2099-01-01';
        $session->processIncoming(self::request('skills/list', ['_meta' => $envelope], 5));

        $wire = $this->onlyWireMessage($transport);
        $this->assertSame(-32022, $wire['error']['code']);
        $this->assertNull($received, 'The handler must not run for a rejected envelope');
    }

    /**
     * An McpError from the handler is answered as that error; any other
     * exception is an internal error (-32603), as for built-in methods.
     */
    public function testHandlerErrorsAreAnsweredAsForBuiltInMethods(): void
    {
        [$transport, $session] = $this->makeSession([
            'skills/get' => function (): Result {
                throw new McpError(new ErrorData(code: -32602, message: 'Unknown skill URI'));
            },
            'skills/broken' => function (): Result {
                throw new \RuntimeException('boom');
            },
        ]);
        $this->initializeLegacy($session, $transport);

        $session->processIncoming(self::request('skills/get', ['uri' => 'skill://none/SKILL.md'], 6));
        $this->assertSame(-32602, $this->onlyWireMessage($transport)['error']['code']);

        $transport->writtenMessages = [];
        $session->processIncoming(self::request('skills/broken', [], 7));
        $this->assertSame(-32603, $this->onlyWireMessage($transport)['error']['code']);
    }

    /**
     * A notification with an unknown method is dropped without an answer,
     * and the session goes on serving requests.
     */
    #[DataProvider('eraProvider')]
    public function testUnknownNotificationIsDroppedAndTheSessionGoesOn(bool $modern): void
    {
        [$transport, $session] = $this->makeSession();
        if (!$modern) {
            $this->initializeLegacy($session, $transport);
        }

        $session->processIncoming(self::notification('notifications/no-such', $modern ? ['_meta' => self::envelope()] : []));
        $this->assertSame([], $transport->writtenMessages, 'A notification is never answered');

        $session->processIncoming(self::request('tools/list', $modern ? ['_meta' => self::envelope()] : [], 8));
        $wire = $this->onlyWireMessage($transport);
        $this->assertSame(8, $wire['id']);
        $this->assertArrayHasKey('result', $wire);
    }

    /**
     * A field of the wrong type reaches a typed constructor as a TypeError.
     * A notification with one is dropped, and a request with one is answered
     * with -32602; neither ends the session.
     */
    #[DataProvider('eraProvider')]
    public function testFieldOfTheWrongTypeDoesNotEndTheSession(bool $modern): void
    {
        [$transport, $session] = $this->makeSession();
        $envelope = $modern ? ['_meta' => self::envelope()] : [];
        if (!$modern) {
            $this->initializeLegacy($session, $transport);
        }

        $session->processIncoming(self::notification('notifications/progress', ['progressToken' => [1], 'progress' => 1] + $envelope));
        $this->assertSame([], $transport->writtenMessages);

        $session->processIncoming(self::request('tools/call', ['name' => ['not-a-string']] + $envelope, 9));
        $wire = $this->onlyWireMessage($transport);
        $this->assertSame(9, $wire['id']);
        $this->assertSame(-32602, $wire['error']['code']);

        $transport->writtenMessages = [];
        $session->processIncoming(self::request('tools/list', $envelope, 10));
        $this->assertArrayHasKey('result', $this->onlyWireMessage($transport));
    }

    /**
     * A notification handler registered for an extension notification is
     * called with its params.
     */
    public function testRegisteredExtensionNotificationIsDispatched(): void
    {
        $received = null;
        [$transport, $session] = $this->makeSession([], [
            'notifications/skills/changed' => function (?NotificationParams $params) use (&$received): void {
                $received = $params;
            },
        ]);
        $this->initializeLegacy($session, $transport);

        $session->processIncoming(self::notification('notifications/skills/changed', ['uri' => 'skill://pdf/SKILL.md']));

        $this->assertInstanceOf(NotificationParams::class, $received);
        $this->assertSame('skill://pdf/SKILL.md', $received->uri);
        $this->assertSame([], $transport->writtenMessages);
    }
}

/**
 * Captures messages written by the session (Transport contract).
 */
final class ExtensionMethodTestTransport implements Transport
{
    /** @var JsonRpcMessage[] */
    public array $writtenMessages = [];

    public function start(): void
    {
    }

    public function stop(): void
    {
    }

    public function readMessage(): ?JsonRpcMessage
    {
        return null;
    }

    public function writeMessage(JsonRpcMessage $message): void
    {
        $this->writtenMessages[] = $message;
    }
}

/**
 * Exposes BaseSession::handleIncomingMessage() (the real wire intake path).
 */
final class ExtensionMethodTestSession extends ServerSession
{
    public function processIncoming(JsonRpcMessage $message): void
    {
        $this->handleIncomingMessage($message);
    }
}

/**
 * Wire-shaped params: serializes exactly the given array, and materializes
 * `_meta` into a Meta instance as the transports do.
 */
final class ExtensionMethodWireParams extends RequestParams
{
    /** @param array<string, mixed> $data */
    public function __construct(private readonly array $data)
    {
        $meta = null;
        if (isset($data['_meta']) && is_array($data['_meta'])) {
            $meta = new \Mcp\Types\Meta();
            foreach ($data['_meta'] as $key => $value) {
                $meta->setField($key, $value);
            }
        }
        parent::__construct($meta);
    }

    public function jsonSerialize(): mixed
    {
        return $this->data !== [] ? $this->data : new \stdClass();
    }
}
