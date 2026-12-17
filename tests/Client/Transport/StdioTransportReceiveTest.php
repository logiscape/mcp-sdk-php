<?php

declare(strict_types=1);

namespace Mcp\Tests\Client\Transport;

use Mcp\Client\Transport\StdioServerParameters;
use Mcp\Client\Transport\StdioTransport;
use Mcp\Shared\MemoryStream;
use Mcp\Types\JsonRpcMessage;
use Mcp\Types\JSONRPCResponse;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The client reads the server's stdout without blocking, so fgets() also
 * returns the part of a line that has arrived so far. receive() dropped that
 * part between calls and decoded whatever ended with "}" or "]", so a large
 * response failed with a JsonException.
 *
 * The reader is the stream that connect() creates, fed here through a
 * non-blocking socket pair, so the test decides where a message is split on
 * every platform.
 */
final class StdioTransportReceiveTest extends TestCase
{
    /** @var class-string<MemoryStream>|null */
    private static ?string $readerClass = null;

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function splitMessageProvider(): iterable
    {
        yield 'first part ends in }' => [
            '{"jsonrpc":"2.0","id":1,"result":{"structuredContent":{"count":2}',
            ',"content":[{"type":"text","text":"' . str_repeat('a', 2000) . '"}]}}',
        ];
        yield 'first part ends inside a string' => [
            '{"jsonrpc":"2.0","id":1,"result":{"content":[{"type":"text","text":"' . str_repeat('a', 1000),
            str_repeat('a', 1000) . '"}]}}',
        ];
    }

    /**
     * @dataProvider splitMessageProvider
     */
    public function testMessageArrivingInPartsIsReceivedOnceComplete(string $firstPart, string $rest): void
    {
        [$reader, $server] = $this->reader();

        fwrite($server, $firstPart);
        $this->assertNull($this->receiveFor($reader, 0.1), 'the first part must wait for the rest of the message');

        fwrite($server, $rest . "\n");
        $message = $this->receiveFor($reader, 2.0);

        $this->assertInstanceOf(JsonRpcMessage::class, $message);
        $this->assertInstanceOf(JSONRPCResponse::class, $message->message);
        $this->assertSame(1, $message->message->id->getValue());
        $this->assertSame(json_decode($firstPart . $rest, true)['result'], $message->message->result);
    }

    public function testLastMessageWithoutNewlineIsReceivedAtEof(): void
    {
        [$reader, $server] = $this->reader();

        fwrite($server, '{"jsonrpc":"2.0","id":3,');
        $this->assertNull($this->receiveFor($reader, 0.1));

        // Without a newline the message is only complete once stdout closes
        fwrite($server, '"result":{}}');
        $this->assertNull($this->receiveFor($reader, 0.1));

        fclose($server);
        $message = $this->receiveFor($reader, 2.0);

        $this->assertInstanceOf(JsonRpcMessage::class, $message);
        $this->assertInstanceOf(JSONRPCResponse::class, $message->message);
        $this->assertSame(3, $message->message->id->getValue());
        $this->assertInstanceOf(\RuntimeException::class, $this->receiveFor($reader, 2.0));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidMessageProvider(): iterable
    {
        yield 'null' => ['null'];
        yield 'number' => ['42'];
        yield 'string' => ['"text"'];
        yield 'float id' => ['{"jsonrpc":"2.0","id":1.5,"result":{}}'];
        yield 'array id' => ['{"jsonrpc":"2.0","id":[1],"result":{}}'];
        yield 'boolean id' => ['{"jsonrpc":"2.0","id":true,"result":{}}'];
        yield 'float id of a request' => ['{"jsonrpc":"2.0","id":1.5,"method":"ping"}'];
        yield 'integer method' => ['{"jsonrpc":"2.0","id":2,"method":42}'];
        yield 'array method of a notification' => ['{"jsonrpc":"2.0","method":["ping"]}'];
        yield 'response without id' => ['{"jsonrpc":"2.0","result":{}}'];
        yield 'error with null id' => ['{"jsonrpc":"2.0","id":null,"error":{"code":-32700,"message":"Parse error"}}'];
        // Fields of the wrong type that reach a typed constructor
        yield 'error that is not an object' => ['{"jsonrpc":"2.0","id":1,"error":"Oops"}'];
        yield 'empty error object' => ['{"jsonrpc":"2.0","id":1,"error":{}}'];
        yield 'error with a string code' => ['{"jsonrpc":"2.0","id":1,"error":{"code":"bad","message":"Oops"}}'];
        yield 'notification with string params' => ['{"jsonrpc":"2.0","method":"notifications/message","params":"x"}'];
        yield 'request with string params' => ['{"jsonrpc":"2.0","id":2,"method":"ping","params":"x"}'];
        yield 'request with boolean params' => ['{"jsonrpc":"2.0","id":2,"method":"ping","params":true}'];
    }

    /**
     * These lines ended the client with a TypeError from instantiateJsonRpcMessage(),
     * RequestId or the message classes.
     *
     * @dataProvider invalidMessageProvider
     */
    public function testInvalidMessageIsRefusedAndTheNextOneIsReceived(string $line): void
    {
        [$reader, $server] = $this->reader();

        fwrite($server, $line . "\n" . '{"jsonrpc":"2.0","id":4,"result":{}}' . "\n");

        $this->assertInstanceOf(\InvalidArgumentException::class, $this->receiveFor($reader, 2.0));

        $message = $this->receiveFor($reader, 2.0);
        $this->assertInstanceOf(JsonRpcMessage::class, $message);
        $this->assertSame(4, $message->message->id->getValue());
    }

    /**
     * @return array{MemoryStream, resource} The reader and the server's end of its stdout
     */
    private function reader(): array
    {
        if (self::$readerClass === null) {
            // The reader is an anonymous class, so take it from a real connect()
            $transport = new StdioTransport(new StdioServerParameters(PHP_BINARY, ['-r', '']));
            [$read] = $transport->connect();
            $transport->close();
            self::$readerClass = get_class($read);
        }

        $domain = PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX;
        $pair = @stream_socket_pair($domain, STREAM_SOCK_STREAM, $domain === STREAM_PF_INET ? STREAM_IPPROTO_IP : 0);
        if ($pair === false) {
            $this->markTestSkipped('stream_socket_pair() is unavailable on this platform');
        }
        [$clientEnd, $serverEnd] = $pair;
        $this->assertTrue(stream_set_blocking($clientEnd, false));

        $cls = self::$readerClass;

        return [new $cls($clientEnd, new NullLogger(), null), $serverEnd];
    }

    /**
     * Polls receive() like ClientSession::readNextMessage() does, for at most $seconds.
     */
    private function receiveFor(MemoryStream $reader, float $seconds): mixed
    {
        $until = microtime(true) + $seconds;
        do {
            $message = $reader->receive();
            if ($message !== null) {
                return $message;
            }
            usleep(10000);
        } while (microtime(true) < $until);

        return null;
    }
}
