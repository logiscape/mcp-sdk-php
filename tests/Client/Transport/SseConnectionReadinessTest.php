<?php

declare(strict_types=1);

namespace Mcp\Tests\Client\Transport;

use PHPUnit\Framework\TestCase;
use Mcp\Client\Transport\HttpConfiguration;
use Mcp\Client\Transport\HttpSessionManager;
use Mcp\Client\Transport\SseConnection;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Tests for SseConnection::awaitResponseHeaders(), the bounded wait that
 * lets the transport hold connect() until the server has answered the
 * standalone GET.
 *
 * "Answered" means the final response headers arrived: a live stream
 * (2xx text/event-stream) or a decline (e.g. 405). Interim responses (1xx)
 * and followed redirects do not count. In foreground mode the connection's
 * own header callback records it; in background mode the forked helper
 * reports it to the parent with an IPC status frame.
 */
final class SseConnectionReadinessTest extends TestCase
{
    /**
     * The helper's "ready" frame for a live stream ends the wait at once and
     * leaves the stream active, with the status visible to the transport.
     */
    public function testReadyFrameEndsTheWaitWithTheStreamLive(): void
    {
        $connection = $this->backgroundConnectionWithFrames([
            ['sseStatus' => 200, 'contentType' => 'text/event-stream', 'declined' => false],
        ]);

        $started = microtime(true);
        $this->assertTrue($connection->awaitResponseHeaders(5.0));
        $this->assertLessThan(1.0, microtime(true) - $started, 'a ready frame must end the wait immediately');

        $this->assertTrue($connection->isActive());
        $this->assertFalse($connection->wasDeclinedByServer());
        $this->assertSame(200, $connection->getResponseStatus());
    }

    /**
     * A decline is also an answer: the wait ends and the connection reports
     * the decline exactly as it did before this wait existed.
     */
    public function testDeclineFrameEndsTheWaitAsAnswered(): void
    {
        $connection = $this->backgroundConnectionWithFrames([
            ['sseStatus' => 405, 'contentType' => 'text/html', 'declined' => true],
        ]);

        $this->assertTrue($connection->awaitResponseHeaders(5.0));
        $this->assertTrue($connection->wasDeclinedByServer());
        $this->assertFalse($connection->isActive());
    }

    /**
     * With no answer, the wait gives up at the bound and leaves the
     * connection untouched, so the caller carries on as before.
     */
    public function testWaitIsBoundedWhenNoAnswerArrives(): void
    {
        $connection = $this->backgroundConnectionWithFrames([]);

        $started = microtime(true);
        $this->assertFalse($connection->awaitResponseHeaders(0.2));
        $elapsed = microtime(true) - $started;

        $this->assertGreaterThanOrEqual(0.15, $elapsed);
        $this->assertLessThan(1.5, $elapsed);
        $this->assertTrue($connection->isActive(), 'giving up must not end the stream');
        $this->assertNull($connection->getResponseStatus());
    }

    /**
     * A stream that ends without ever producing headers (the helper exited,
     * e.g. on a refused connection) ends the wait early instead of running
     * out the clock.
     */
    public function testWaitEndsEarlyWhenTheStreamEndsWithoutAnAnswer(): void
    {
        $connection = $this->backgroundConnectionWithFrames([]);
        $exited = new ReflectionProperty($connection, 'backgroundExited');
        $exited->setAccessible(true);
        $exited->setValue($connection, true);

        $started = microtime(true);
        $this->assertFalse($connection->awaitResponseHeaders(5.0));
        $this->assertLessThan(1.0, microtime(true) - $started);
        $this->assertFalse($connection->isActive());
    }

    /**
     * Only the final header block counts. An interim 100 response and a
     * redirect that curl follows (3xx with Location) are skipped; the
     * listener the forked helper uses fires once, for the final block.
     */
    public function testOnlyTheFinalHeaderBlockCompletesTheHeaders(): void
    {
        $connection = $this->newConnection();
        $reported = [];
        $listener = new ReflectionProperty($connection, 'headersCompleteListener');
        $listener->setAccessible(true);
        $listener->setValue($connection, function () use ($connection, &$reported): void {
            $reported[] = $connection->getResponseStatus();
        });
        $handle = new ReflectionMethod($connection, 'handleResponseHeaderLine');
        $handle->setAccessible(true);
        $complete = new ReflectionProperty($connection, 'headersComplete');
        $complete->setAccessible(true);

        foreach (["HTTP/1.1 100 Continue\r\n", "\r\n"] as $line) {
            $handle->invoke($connection, $line);
        }
        $this->assertFalse($complete->getValue($connection), '1xx is interim');

        foreach (["HTTP/1.1 307 Temporary Redirect\r\n", "Location: /elsewhere\r\n", "\r\n"] as $line) {
            $handle->invoke($connection, $line);
        }
        $this->assertFalse($complete->getValue($connection), 'a followed redirect is not the answer');

        foreach (["HTTP/1.1 200 OK\r\n", "Content-Type: text/event-stream\r\n", "\r\n"] as $line) {
            $handle->invoke($connection, $line);
        }
        $this->assertTrue($complete->getValue($connection));
        $this->assertSame([200], $reported, 'the listener fires once, for the final block');
    }

    /**
     * An authentication challenge (401, or 407 from a proxy) may be one
     * step of HTTP authentication that curl retries with credentials, so
     * it must neither complete the headers nor abort the transfer. The
     * retried response decides.
     *
     * @dataProvider authChallengeProvider
     */
    public function testAuthenticationChallengeLeavesTheDecisionToCurl(string $statusLine, string $challenge): void
    {
        $connection = $this->newConnection();
        $handle = new ReflectionMethod($connection, 'handleResponseHeaderLine');
        $handle->setAccessible(true);
        $complete = new ReflectionProperty($connection, 'headersComplete');
        $complete->setAccessible(true);

        foreach ([$statusLine, $challenge, "\r\n"] as $line) {
            $this->assertTrue($handle->invoke($connection, $line), 'the transfer must not be aborted');
        }
        $this->assertFalse($complete->getValue($connection), 'a challenge is not the answer');
        $this->assertFalse($connection->wasDeclinedByServer());

        foreach (["HTTP/1.1 200 OK\r\n", "Content-Type: text/event-stream\r\n", "\r\n"] as $line) {
            $this->assertTrue($handle->invoke($connection, $line));
        }
        $this->assertTrue($complete->getValue($connection), 'the retried response is the answer');
        $this->assertSame(200, $connection->getResponseStatus());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function authChallengeProvider(): array
    {
        return [
            '401 from the server' => ["HTTP/1.1 401 Unauthorized\r\n", "WWW-Authenticate: Basic realm=\"mcp\"\r\n"],
            '407 from a proxy' => ["HTTP/1.1 407 Proxy Authentication Required\r\n", "Proxy-Authenticate: Basic realm=\"proxy\"\r\n"],
        ];
    }

    /**
     * A 401 that curl does not retry (no credentials configured) is decided
     * when the transfer ends: it is still reported as a decline, and the
     * wait still ends promptly with an answer.
     */
    public function testForegroundUnretriedAuthenticationChallengeIsADecline(): void
    {
        [$server, $address] = $this->listen();
        $connection = $this->connectionTo($address);
        $start = new ReflectionMethod($connection, 'startForegroundConnection');
        $start->setAccessible(true);

        try {
            $start->invoke($connection);
            $client = $this->acceptWhilePumping($server, $connection);
            fwrite(
                $client,
                "HTTP/1.1 401 Unauthorized\r\nWWW-Authenticate: Bearer\r\n"
                . "Content-Type: text/plain\r\nContent-Length: 4\r\nConnection: close\r\n\r\nnope"
            );

            $started = microtime(true);
            $this->assertTrue($connection->awaitResponseHeaders(5.0));
            $this->assertLessThan(2.0, microtime(true) - $started);
            $this->assertSame(401, $connection->getResponseStatus());
            $this->assertTrue($connection->wasDeclinedByServer());
            $this->assertFalse($connection->isActive());
            fclose($client);
        } finally {
            $connection->stop();
            fclose($server);
        }
    }

    /**
     * A 3xx without Location is not followed, so it is the final answer
     * (and, not being 2xx, a decline).
     */
    public function testRedirectWithoutLocationIsFinal(): void
    {
        $connection = $this->newConnection();
        $handle = new ReflectionMethod($connection, 'handleResponseHeaderLine');
        $handle->setAccessible(true);
        $complete = new ReflectionProperty($connection, 'headersComplete');
        $complete->setAccessible(true);

        foreach (["HTTP/1.1 304 Not Modified\r\n", "\r\n"] as $line) {
            $handle->invoke($connection, $line);
        }

        $this->assertTrue($complete->getValue($connection));
        $this->assertSame(304, $connection->getResponseStatus());
    }

    /**
     * start() must clear the previous run's completion so a restarted
     * stream waits for its own answer.
     */
    public function testStartResetsHeaderCompletion(): void
    {
        $connection = new SseConnection(
            config: new HttpConfiguration(endpoint: 'http://127.0.0.1:9/mcp', connectionTimeout: 1.0),
            sessionManager: new HttpSessionManager(),
            cursorScope: 'standalone'
        );
        foreach (['headersComplete' => true, 'transferFinished' => true] as $name => $value) {
            $prop = new ReflectionProperty($connection, $name);
            $prop->setAccessible(true);
            $prop->setValue($connection, $value);
        }

        try {
            $connection->start();
            foreach (['headersComplete', 'transferFinished'] as $name) {
                $prop = new ReflectionProperty($connection, $name);
                $prop->setAccessible(true);
                $this->assertFalse($prop->getValue($connection), "{$name} must be reset by start()");
            }
        } finally {
            $connection->stop();
        }
    }

    /**
     * Foreground (in-process) stream against a real socket, on every
     * platform: the server answers with live SSE headers and keeps the
     * stream open, and the wait returns as soon as those headers are read,
     * not when the stream ends.
     */
    public function testForegroundWaitReturnsOnHeadersOfALiveStream(): void
    {
        [$server, $address] = $this->listen();
        $connection = $this->connectionTo($address);
        $start = new ReflectionMethod($connection, 'startForegroundConnection');
        $start->setAccessible(true);

        try {
            $start->invoke($connection);
            $client = $this->acceptWhilePumping($server, $connection);
            // Answer without reading the request first: this process is
            // also the client, so it cannot drive curl while blocked here.
            fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\n\r\n: ready\n\n");

            $this->assertTrue($connection->awaitResponseHeaders(5.0));
            $this->assertSame(200, $connection->getResponseStatus());
            $this->assertTrue($connection->isActive(), 'the stream is still open');
            $this->assertFalse($connection->wasDeclinedByServer());
            fclose($client);
        } finally {
            $connection->stop();
            fclose($server);
        }
    }

    /**
     * Foreground stream whose transfer finishes without any response (the
     * server closes the connection): the wait ends early instead of running
     * out the clock.
     */
    public function testForegroundWaitEndsWhenTheTransferFinishesWithoutAnswer(): void
    {
        [$server, $address] = $this->listen();
        $connection = $this->connectionTo($address);
        $start = new ReflectionMethod($connection, 'startForegroundConnection');
        $start->setAccessible(true);

        try {
            $start->invoke($connection);
            $client = $this->acceptWhilePumping($server, $connection);
            fclose($client);

            $started = microtime(true);
            $this->assertFalse($connection->awaitResponseHeaders(5.0));
            $this->assertLessThan(3.0, microtime(true) - $started);
            // The wait consumed curl's completion notice, so it must also
            // apply what the receive path would have: a transfer that failed
            // is dead, and the transport can detach it and start again.
            $this->assertFalse($connection->isActive(), 'a failed transfer must not stay active');
            $this->assertFalse($connection->wasDeclinedByServer(), 'a failure is not a decline');
        } finally {
            $connection->stop();
            fclose($server);
        }
    }

    /**
     * Real fork on a pcntl-capable CLI: the helper reports the live
     * stream's headers to the parent while the stream is still open. Before
     * this report existed the parent learned the status only for a decline,
     * at the end of the transfer.
     */
    public function testForkedHelperReportsLiveStreamHeaders(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->markTestSkipped('ext-pcntl and ext-posix are required');
        }
        if (!SseConnection::isForkSafeSapi(PHP_SAPI)) {
            $this->markTestSkipped('forking is only exercised under a CLI SAPI');
        }

        [$server, $address] = $this->listen();
        $connection = $this->connectionTo($address);

        try {
            $connection->start();
            $usingBackground = new ReflectionProperty($connection, 'usingBackground');
            $usingBackground->setAccessible(true);
            $this->assertTrue($usingBackground->getValue($connection), 'CLI with pcntl must fork the helper');

            $client = @stream_socket_accept($server, 5.0);
            $this->assertNotFalse($client, 'forked helper should connect to the local server');
            stream_set_timeout($client, 5);
            while (($line = fgets($client)) !== false && $line !== "\r\n") {
                // consume the request
            }
            fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\n\r\n: ready\n\n");

            $this->assertTrue($connection->awaitResponseHeaders(5.0));
            $this->assertSame(200, $connection->getResponseStatus());
            $this->assertTrue($connection->isActive(), 'the stream is still open');
            $this->assertFalse($connection->wasDeclinedByServer());
            fclose($client);
        } finally {
            $connection->stop();
            fclose($server);
        }
    }

    /**
     * Through a proxy tunnel, the proxy's "200 Connection established"
     * answers the CONNECT, not the GET. It must not end the wait: the
     * origin server has not even received the GET yet. Here the origin
     * (behind the tunnel) never answers, so the wait must run out.
     */
    public function testProxyConnectResponseIsNotTheAnswer(): void
    {
        [$proxy, $address] = $this->listen();
        $connection = new SseConnection(
            config: new HttpConfiguration(
                endpoint: 'http://mcp.example.invalid/mcp',
                connectionTimeout: 5.0,
                curlOptions: [
                    CURLOPT_PROXY => "http://{$address}",
                    CURLOPT_HTTPPROXYTUNNEL => true,
                    // Ignore any NO_PROXY in the environment, which would
                    // send curl around the test proxy.
                    CURLOPT_NOPROXY => '',
                ]
            ),
            sessionManager: new HttpSessionManager(),
            cursorScope: 'standalone'
        );
        $start = new ReflectionMethod($connection, 'startForegroundConnection');
        $start->setAccessible(true);

        try {
            $start->invoke($connection);
            $tunnel = $this->acceptWhilePumping($proxy, $connection);
            fwrite($tunnel, "HTTP/1.1 200 Connection established\r\n\r\n");

            $started = microtime(true);
            $this->assertFalse(
                $connection->awaitResponseHeaders(0.5),
                'the proxy answering CONNECT is not the server answering the GET'
            );
            $this->assertGreaterThanOrEqual(0.4, microtime(true) - $started);
            $this->assertNull($connection->getResponseStatus(), 'the CONNECT status must not be recorded');
            fclose($tunnel);
        } finally {
            $connection->stop();
            fclose($proxy);
        }
    }

    /**
     * A decline is definitive once its headers arrive. A 405 whose body is
     * slow (or never comes) must be recorded as declined right away, not
     * only when the body arrives or the transfer ends.
     */
    public function testForegroundDeclineIsRecordedWhenTheHeadersArrive(): void
    {
        [$server, $address] = $this->listen();
        $connection = $this->connectionTo($address);
        $start = new ReflectionMethod($connection, 'startForegroundConnection');
        $start->setAccessible(true);

        try {
            $start->invoke($connection);
            $client = $this->acceptWhilePumping($server, $connection);
            // Headers only: the promised body never arrives.
            fwrite($client, "HTTP/1.1 405 Method Not Allowed\r\nContent-Type: text/html\r\nContent-Length: 40\r\n\r\n");

            $started = microtime(true);
            $this->assertTrue($connection->awaitResponseHeaders(5.0));
            $this->assertLessThan(2.0, microtime(true) - $started);
            $this->assertSame(405, $connection->getResponseStatus());
            $this->assertTrue($connection->wasDeclinedByServer(), 'the 405 headers are a definitive decline');
            $this->assertFalse($connection->isActive());
            fclose($client);
        } finally {
            $connection->stop();
            fclose($server);
        }
    }

    /**
     * Same as above through the forked helper: it must report the decline
     * when the headers arrive instead of waiting for a body that may never
     * come, which would otherwise use up the whole readiness wait.
     */
    public function testForkedHelperReportsDeclineWhenTheHeadersArrive(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->markTestSkipped('ext-pcntl and ext-posix are required');
        }
        if (!SseConnection::isForkSafeSapi(PHP_SAPI)) {
            $this->markTestSkipped('forking is only exercised under a CLI SAPI');
        }

        [$server, $address] = $this->listen();
        $connection = $this->connectionTo($address);

        try {
            $connection->start();
            $client = @stream_socket_accept($server, 5.0);
            $this->assertNotFalse($client, 'forked helper should connect to the local server');
            stream_set_timeout($client, 5);
            while (($line = fgets($client)) !== false && $line !== "\r\n") {
                // consume the request
            }
            fwrite($client, "HTTP/1.1 405 Method Not Allowed\r\nContent-Type: text/html\r\nContent-Length: 40\r\n\r\n");

            $started = microtime(true);
            $this->assertTrue($connection->awaitResponseHeaders(5.0));
            $this->assertLessThan(2.0, microtime(true) - $started);
            $this->assertSame(405, $connection->getResponseStatus());
            $this->assertTrue($connection->wasDeclinedByServer());
            $this->assertFalse($connection->isActive());
            fclose($client);
        } finally {
            $connection->stop();
            fclose($server);
        }
    }

    /**
     * @return array{resource, string}
     */
    private function listen(): array
    {
        if (!function_exists('curl_init')) {
            $this->markTestSkipped('ext-curl is required');
        }
        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($server === false) {
            $this->markTestSkipped("cannot open a local listening socket: {$errstr}");
        }
        $address = stream_socket_get_name($server, false);
        $this->assertIsString($address);
        return [$server, $address];
    }

    /**
     * Accept the connection curl is making, pumping the in-process stream
     * between attempts so curl can progress while this process waits.
     *
     * @param resource $server
     * @return resource
     */
    private function acceptWhilePumping($server, SseConnection $connection)
    {
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $client = @stream_socket_accept($server, 0.05);
            if ($client !== false) {
                return $client;
            }
            $connection->pumpOnce();
        }
        $this->fail('curl never connected to the local server');
    }

    private function connectionTo(string $address): SseConnection
    {
        return new SseConnection(
            config: new HttpConfiguration(endpoint: "http://{$address}/mcp", connectionTimeout: 5.0),
            sessionManager: new HttpSessionManager(),
            cursorScope: 'standalone'
        );
    }

    private function newConnection(): SseConnection
    {
        return new SseConnection(
            config: new HttpConfiguration(endpoint: 'http://localhost/mcp'),
            sessionManager: new HttpSessionManager(),
            cursorScope: 'standalone'
        );
    }

    /**
     * A connection in background mode whose IPC pipe is an in-memory stream
     * pre-loaded with the given frames. backgroundPid stays null so no
     * waitpid() is attempted (works on Windows too).
     *
     * @param list<array<string, mixed>> $payloads
     */
    private function backgroundConnectionWithFrames(array $payloads): SseConnection
    {
        $stream = fopen('php://memory', 'w+');
        $this->assertNotFalse($stream);
        foreach ($payloads as $payload) {
            $serialized = serialize($payload);
            fwrite($stream, pack('N', strlen($serialized)) . $serialized);
        }
        rewind($stream);

        $connection = $this->newConnection();
        foreach (['usingBackground' => true, 'active' => true, 'ipcHandle' => $stream] as $name => $value) {
            $prop = new ReflectionProperty($connection, $name);
            $prop->setAccessible(true);
            $prop->setValue($connection, $value);
        }

        return $connection;
    }
}
