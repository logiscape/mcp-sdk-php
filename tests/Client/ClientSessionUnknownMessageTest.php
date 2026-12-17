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
 * Filename: tests/Client/ClientSessionUnknownMessageTest.php
 */

declare(strict_types=1);

namespace Mcp\Tests\Client;

use Mcp\Client\ClientSession;
use Mcp\Shared\MemoryStream;
use Mcp\Shared\Version;
use Mcp\Types\EmptyResult;
use Mcp\Types\JSONRPCError;
use Mcp\Types\JSONRPCNotification;
use Mcp\Types\JSONRPCRequest;
use Mcp\Types\JSONRPCResponse;
use Mcp\Types\JsonRpcMessage;
use Mcp\Types\NotificationParams;
use Mcp\Types\RequestId;
use Mcp\Types\RequestParams;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A message from the server with a method the client does not know must not
 * end the call the application is waiting on.
 *
 * The client's message loop let the InvalidArgumentException from typed
 * construction escape, so an unknown server notification (for example one
 * from an extension, or from a newer revision) or an unknown server request
 * threw out of the pending call. A notification is now dropped, as
 * JSON-RPC never answers one; a request is answered with -32601 Method not
 * found, or -32602 when a known request has invalid params.
 */
final class ClientSessionUnknownMessageTest extends TestCase
{
    /**
     * An initialized session whose server sends the given messages before it
     * answers the client's next request (a ping, id 1).
     *
     * @return array{ClientSession, MemoryStream} The session and the stream it writes to
     */
    private function sessionReceiving(JsonRpcMessage ...$beforePingResponse): array
    {
        $readStream = new MemoryStream();
        $writeStream = new MemoryStream();

        $readStream->send(new JsonRpcMessage(new JSONRPCResponse(
            jsonrpc: '2.0',
            id: new RequestId(0),
            result: [
                'protocolVersion' => Version::LATEST_LEGACY_PROTOCOL_VERSION,
                'capabilities' => [],
                'serverInfo' => ['name' => 'test-server', 'version' => '1.0.0'],
            ]
        )));
        foreach ($beforePingResponse as $message) {
            $readStream->send($message);
        }
        $readStream->send(new JsonRpcMessage(new JSONRPCResponse(
            jsonrpc: '2.0',
            id: new RequestId(1),
            result: []
        )));

        $session = new ClientSession($readStream, $writeStream, readTimeout: 2.0);
        $session->initialize();
        $writeStream->receive(); // initialize request
        $writeStream->receive(); // notifications/initialized

        return [$session, $writeStream];
    }

    private static function notification(string $method, array $params = []): JsonRpcMessage
    {
        $wireParams = null;
        if ($params !== []) {
            $wireParams = new NotificationParams();
            $wireParams->applyWireFields($params);
        }

        return new JsonRpcMessage(new JSONRPCNotification(jsonrpc: '2.0', params: $wireParams, method: $method));
    }

    private static function request(int $id, string $method, array $params = []): JsonRpcMessage
    {
        $wireParams = new RequestParams();
        foreach ($params as $key => $value) {
            $wireParams->$key = $value;
        }

        return new JsonRpcMessage(new JSONRPCRequest(
            jsonrpc: '2.0',
            id: new RequestId($id),
            method: $method,
            params: $params === [] ? null : $wireParams
        ));
    }

    /**
     * @return list<JsonRpcMessage> Everything the client wrote after initialization
     */
    private static function written(MemoryStream $writeStream): array
    {
        $messages = [];
        while (($message = $writeStream->receive()) !== null) {
            $messages[] = $message;
        }

        return $messages;
    }

    public function testUnknownServerNotificationIsIgnoredAndTheCallCompletes(): void
    {
        [$session, $writeStream] = $this->sessionReceiving(
            self::notification('notifications/skills/changed', ['uri' => 'skill://pdf/SKILL.md'])
        );

        $this->assertInstanceOf(EmptyResult::class, $session->sendPing());

        $written = self::written($writeStream);
        $this->assertCount(1, $written, 'Only the ping goes out; a notification is never answered');
        $this->assertInstanceOf(JSONRPCRequest::class, $written[0]->message);
        $this->assertSame('ping', $written[0]->message->method);
    }

    public function testUnknownServerRequestIsAnsweredWithMethodNotFoundAndTheCallCompletes(): void
    {
        [$session, $writeStream] = $this->sessionReceiving(self::request(77, 'skills/list'));

        $this->assertInstanceOf(EmptyResult::class, $session->sendPing());

        $errors = array_values(array_filter(
            self::written($writeStream),
            static fn (JsonRpcMessage $m): bool => $m->message instanceof JSONRPCError
        ));
        $this->assertCount(1, $errors);
        $this->assertSame(77, $errors[0]->message->id->getValue());
        $this->assertSame(-32601, $errors[0]->message->error->code);
        $this->assertSame('Method not found: skills/list', $errors[0]->message->error->message);
    }

    /**
     * In the 2026-07-28 protocol a client MUST NOT send JSON-RPC responses
     * (servers do not send requests; server-to-client interactions ride in
     * InputRequiredResult). A request arriving anyway on a modern session is
     * dropped without an answer, whether the client knows the method (ping,
     * which a legacy session answers) or not, and the call completes.
     */
    #[DataProvider('modernIncomingRequestProvider')]
    public function testServerRequestOnAModernSessionIsDroppedWithoutAnswer(string $method): void
    {
        $readStream = new MemoryStream();
        $writeStream = new MemoryStream();
        $readStream->send(self::request(77, $method));
        $readStream->send(new JsonRpcMessage(new JSONRPCResponse(
            jsonrpc: '2.0',
            id: new RequestId(0),
            result: ['tools' => [], 'resultType' => 'complete']
        )));
        $session = ClientSession::createRestored(
            readStream: $readStream,
            writeStream: $writeStream,
            initResult: new \Mcp\Types\InitializeResult(
                capabilities: new \Mcp\Types\ServerCapabilities(),
                serverInfo: new \Mcp\Types\Implementation(name: 'test-server', version: '1.0.0'),
                protocolVersion: '2026-07-28',
            ),
            negotiatedProtocolVersion: '2026-07-28',
            nextRequestId: 0,
            readTimeout: 2.0,
            modernWireVersion: '2026-07-28'
        );
        $this->assertTrue($session->isModernMode());

        $this->assertSame([], $session->listTools()->tools);

        $written = self::written($writeStream);
        $this->assertCount(1, $written, 'Only the tools/list request goes out: ' . json_encode($written));
        $this->assertInstanceOf(JSONRPCRequest::class, $written[0]->message);
    }

    /** @return array<string, array{string}> */
    public static function modernIncomingRequestProvider(): array
    {
        return [
            'unknown method' => ['skills/list'],
            'recognized ping' => ['ping'],
        ];
    }

    /**
     * The server/discover probe is a 2026-07-28 exchange, sent before the
     * session knows the era: a request arriving while it is pending gets no
     * answer either.
     */
    public function testServerRequestDuringTheDiscoverProbeIsDroppedWithoutAnswer(): void
    {
        $readStream = new MemoryStream();
        $writeStream = new MemoryStream();
        $readStream->send(self::request(77, 'skills/list'));
        $readStream->send(self::request(78, 'ping'));
        $readStream->send(new JsonRpcMessage(new JSONRPCResponse(
            jsonrpc: '2.0',
            id: new RequestId(0),
            result: [
                'resultType' => 'complete',
                'supportedVersions' => ['2026-07-28'],
                'capabilities' => [],
                '_meta' => ['io.modelcontextprotocol/serverInfo' => ['name' => 'test-server', 'version' => '1.0.0']],
            ]
        )));
        $session = new ClientSession($readStream, $writeStream, readTimeout: 2.0);

        $this->assertSame(['2026-07-28'], $session->discover()->supportedVersions);

        $written = self::written($writeStream);
        $this->assertCount(1, $written, 'Only the discover request goes out: ' . json_encode($written));
        $this->assertSame('server/discover', $written[0]->message->method);
    }

    /**
     * A known request that is built but fails validation (form-mode
     * elicitation without requestedSchema) is answered with -32602 too.
     */
    public function testServerRequestFailingValidationIsAnsweredWithInvalidParams(): void
    {
        [$session, $writeStream] = $this->sessionReceiving(
            self::request(79, 'elicitation/create', ['message' => 'Your name?', 'mode' => 'form'])
        );

        $this->assertInstanceOf(EmptyResult::class, $session->sendPing());

        $errors = array_values(array_filter(
            self::written($writeStream),
            static fn (JsonRpcMessage $m): bool => $m->message instanceof JSONRPCError
        ));
        $this->assertCount(1, $errors);
        $this->assertSame(79, $errors[0]->message->id->getValue());
        $this->assertSame(-32602, $errors[0]->message->error->code);
    }

    /**
     * A field of the wrong type (an array progressToken) reaches a typed
     * constructor as a TypeError; the notification is dropped like any other
     * invalid one.
     */
    public function testNotificationWithAFieldOfTheWrongTypeIsDropped(): void
    {
        [$session, $writeStream] = $this->sessionReceiving(
            self::notification('notifications/progress', ['progressToken' => [1], 'progress' => 1])
        );

        $this->assertInstanceOf(EmptyResult::class, $session->sendPing());
        $this->assertCount(1, self::written($writeStream));
    }

    /**
     * Only typed construction is guarded: an exception thrown by the
     * application's own notification handler still reaches the application,
     * as before.
     */
    public function testExceptionFromAnApplicationNotificationHandlerStillPropagates(): void
    {
        [$session] = $this->sessionReceiving(self::notification('notifications/tools/list_changed'));
        $session->onNotification(static function (): void {
            throw new \InvalidArgumentException('raised by the application');
        });

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('raised by the application');
        $session->sendPing();
    }

    /**
     * A known server request with invalid params is answered with -32602,
     * not -32601, and the call completes.
     */
    public function testMalformedKnownServerRequestIsAnsweredWithInvalidParams(): void
    {
        // elicitation/create without the required message
        [$session, $writeStream] = $this->sessionReceiving(self::request(78, 'elicitation/create', ['mode' => 'form']));

        $this->assertInstanceOf(EmptyResult::class, $session->sendPing());

        $errors = array_values(array_filter(
            self::written($writeStream),
            static fn (JsonRpcMessage $m): bool => $m->message instanceof JSONRPCError
        ));
        $this->assertCount(1, $errors);
        $this->assertSame(78, $errors[0]->message->id->getValue());
        $this->assertSame(-32602, $errors[0]->message->error->code);
    }
}
