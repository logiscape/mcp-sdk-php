<?php

declare(strict_types=1);

namespace Mcp\Tests\Server\Transport;

use Mcp\Server\Transport\StdioServerTransport;
use Mcp\Types\JSONRPCRequest;
use PHPUnit\Framework\TestCase;

/**
 * readMessage() used to throw McpError on a line that is not a JSON-RPC
 * message. Nothing in the stdio session loop caught it, so one bad line from
 * the client ended the whole server process. The line is now answered with a
 * JSON-RPC error and the next message is read as usual.
 */
final class StdioServerTransportMalformedLineTest extends TestCase
{
    public function testInvalidJsonIsAnsweredWithAParseErrorAndReadingGoesOn(): void
    {
        [$transport, $stdout] = $this->transportReading(
            '{"jsonrpc":"2.0","id":5,"method":"ping"' . "\n"
            . '{"jsonrpc":"2.0","id":6,"method":"ping"}' . "\n"
        );

        $this->assertNull($transport->readMessage());

        $message = $transport->readMessage();
        $this->assertInstanceOf(JSONRPCRequest::class, $message?->message);
        $this->assertSame(6, $message->message->id->getValue());

        $responses = $this->writtenMessages($stdout);
        $this->assertCount(1, $responses);
        $this->assertSame('2.0', $responses[0]['jsonrpc']);
        $this->assertNull($responses[0]['id']);
        $this->assertSame(-32700, $responses[0]['error']['code']);
    }

    public function testInvalidRequestIsAnsweredWithItsId(): void
    {
        [$transport, $stdout] = $this->transportReading('{"id":8,"method":"ping"}' . "\n");

        $this->assertNull($transport->readMessage());

        $responses = $this->writtenMessages($stdout);
        $this->assertCount(1, $responses);
        $this->assertSame(8, $responses[0]['id']);
        $this->assertSame(-32600, $responses[0]['error']['code']);
    }

    public function testJsonThatIsNotAnObjectIsAnInvalidRequest(): void
    {
        [$transport, $stdout] = $this->transportReading('42' . "\n");

        $this->assertNull($transport->readMessage());

        $responses = $this->writtenMessages($stdout);
        $this->assertCount(1, $responses);
        $this->assertNull($responses[0]['id']);
        $this->assertSame(-32600, $responses[0]['error']['code']);
    }

    /**
     * @return iterable<string, array{string, int|string|null}>
     */
    public static function invalidIdOrMethodProvider(): iterable
    {
        yield 'null id' => ['{"jsonrpc":"2.0","id":null,"method":"ping"}', null];
        yield 'float id' => ['{"jsonrpc":"2.0","id":1.5,"method":"ping"}', null];
        yield 'array id' => ['{"jsonrpc":"2.0","id":[1],"method":"ping"}', null];
        yield 'boolean id' => ['{"jsonrpc":"2.0","id":true,"method":"ping"}', null];
        yield 'integer method' => ['{"jsonrpc":"2.0","id":9,"method":42}', 9];
        yield 'array method of a notification' => ['{"jsonrpc":"2.0","method":["ping"]}', null];
    }

    /**
     * new RequestId() and JSONRPCRequest only take a string or integer id and
     * a string method, so these lines ended the server with a TypeError.
     *
     * @dataProvider invalidIdOrMethodProvider
     */
    public function testIdThatIsNotAStringOrIntegerOrMethodThatIsNotAStringIsAnInvalidRequest(string $line, int|string|null $expectedId): void
    {
        [$transport, $stdout] = $this->transportReading(
            $line . "\n" . '{"jsonrpc":"2.0","id":10,"method":"ping"}' . "\n"
        );

        $this->assertNull($transport->readMessage());
        $this->assertInstanceOf(JSONRPCRequest::class, $transport->readMessage()?->message);

        $responses = $this->writtenMessages($stdout);
        $this->assertCount(1, $responses);
        $this->assertSame($expectedId, $responses[0]['id']);
        $this->assertSame(-32600, $responses[0]['error']['code']);
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function invalidRequestFieldProvider(): iterable
    {
        // A field of the wrong type reached a typed constructor and ended the
        // server with a TypeError
        yield 'non-object _meta' => ['{"jsonrpc":"2.0","id":1,"method":"ping","params":{"_meta":1}}', 1];
        // Valid JSON that fails validation was answered with -32700, which
        // JSON-RPC reserves for text that is not JSON
        yield 'empty method' => ['{"jsonrpc":"2.0","id":3,"method":""}', 3];
    }

    /**
     * A request whose fields fail the message classes' type checks or
     * validation is an invalid request (-32600) answered with its id, and the
     * next message is read as usual.
     *
     * @dataProvider invalidRequestFieldProvider
     */
    public function testRequestWithAnInvalidFieldIsAnsweredAsAnInvalidRequest(string $line, int $expectedId): void
    {
        [$transport, $stdout] = $this->transportReading(
            $line . "\n" . '{"jsonrpc":"2.0","id":10,"method":"ping"}' . "\n"
        );

        $this->assertNull($transport->readMessage());
        $this->assertInstanceOf(JSONRPCRequest::class, $transport->readMessage()?->message);

        $responses = $this->writtenMessages($stdout);
        $this->assertCount(1, $responses);
        $this->assertSame($expectedId, $responses[0]['id']);
        $this->assertSame(-32600, $responses[0]['error']['code']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidResponseOrNotificationProvider(): iterable
    {
        yield 'error response with a null id' => ['{"jsonrpc":"2.0","id":null,"error":{"code":-32700,"message":"Parse error"}}'];
        yield 'error response with a string code' => ['{"jsonrpc":"2.0","id":4,"error":{"code":"bad","message":"Oops"}}'];
        yield 'error response whose error is not an object' => ['{"jsonrpc":"2.0","id":4,"error":"Oops"}'];
        yield 'response with a float id' => ['{"jsonrpc":"2.0","id":1.5,"result":{}}'];
        yield 'notification with a non-object _meta' => ['{"jsonrpc":"2.0","method":"notifications/progress","params":{"_meta":1}}'];
        yield 'notification with an empty method' => ['{"jsonrpc":"2.0","method":""}'];
    }

    /**
     * JSON-RPC never answers a response or a notification, so an invalid one
     * is dropped: answering an error response could start an endless exchange
     * with a peer that does the same. The server keeps reading either way.
     *
     * @dataProvider invalidResponseOrNotificationProvider
     */
    public function testInvalidResponseOrNotificationIsDroppedWithoutAnswer(string $line): void
    {
        [$transport, $stdout] = $this->transportReading(
            $line . "\n" . '{"jsonrpc":"2.0","id":10,"method":"ping"}' . "\n"
        );

        $this->assertNull($transport->readMessage());
        $this->assertInstanceOf(JSONRPCRequest::class, $transport->readMessage()?->message);
        $this->assertSame([], $this->writtenMessages($stdout));
    }

    public function testBlankLineIsSkippedWithoutAnswer(): void
    {
        [$transport, $stdout] = $this->transportReading("\n" . '{"jsonrpc":"2.0","id":1,"method":"ping"}' . "\n");

        $this->assertNull($transport->readMessage());
        $this->assertInstanceOf(JSONRPCRequest::class, $transport->readMessage()?->message);
        $this->assertSame([], $this->writtenMessages($stdout));
    }

    /**
     * @return array{StdioServerTransport, resource}
     */
    private function transportReading(string $input): array
    {
        $stdin = fopen('php://memory', 'r+');
        $stdout = fopen('php://memory', 'r+');
        $this->assertIsResource($stdin);
        $this->assertIsResource($stdout);

        fwrite($stdin, $input);
        rewind($stdin);

        $transport = new StdioServerTransport($stdin, $stdout);
        $transport->start();

        return [$transport, $stdout];
    }

    /**
     * @param resource $stdout
     *
     * @return list<array<string, mixed>>
     */
    private function writtenMessages($stdout): array
    {
        rewind($stdout);
        $lines = array_filter(explode("\n", (string) stream_get_contents($stdout)));

        return array_values(array_map(static fn (string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR), $lines));
    }
}
