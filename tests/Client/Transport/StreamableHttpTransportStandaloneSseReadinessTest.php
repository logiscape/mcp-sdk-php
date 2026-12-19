<?php

declare(strict_types=1);

namespace Mcp\Tests\Client\Transport;

use PHPUnit\Framework\TestCase;
use Mcp\Client\Transport\HttpConfiguration;
use Mcp\Client\Transport\SseConnection;
use Mcp\Client\Transport\StreamableHttpTransport;
use ReflectionProperty;

/**
 * End-to-end readiness of the standalone GET SSE stream.
 *
 * A server may send a server-initiated request (e.g. elicitation/create)
 * on the standalone GET stream as soon as the client's next POST arrives,
 * and a server without an event store drops anything sent before that
 * stream exists. startStandaloneSseStream() therefore must not return until
 * the server has answered the GET (or a short bound has passed); otherwise
 * the client's first request after connect() can race ahead of its own GET
 * and the server-initiated request is silently lost.
 *
 * These tests use a real HTTP server so the forked helper (Linux CLI with
 * ext-pcntl) and the in-process stream (everywhere else) are both
 * exercised through the transport's own code path.
 */
final class StreamableHttpTransportStandaloneSseReadinessTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;
    private static ?string $origin = null;
    private static string $docroot = '';

    public static function setUpBeforeClass(): void
    {
        if (!function_exists('curl_init')) {
            return;
        }

        self::$docroot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mcp_sse_ready_' . uniqid();
        mkdir(self::$docroot);
        // Delays the response headers by ?delay= milliseconds, then holds a
        // live event stream open until the client disconnects (each ping
        // write notices the abort) or five seconds pass. With ?auth=1 it
        // first challenges any request that carries no Basic credentials.
        file_put_contents(
            self::$docroot . DIRECTORY_SEPARATOR . 'router.php',
            <<<'PHP'
            <?php
            if (isset($_GET['auth']) && !isset($_SERVER['PHP_AUTH_USER'])) {
                http_response_code(401);
                header('WWW-Authenticate: Basic realm="mcp"');
                echo 'authentication required';
                return;
            }
            usleep(max(0, (int) ($_GET['delay'] ?? 0)) * 1000);
            header('Content-Type: text/event-stream');
            header('Cache-Control: no-cache');
            echo ": ready\n\n";
            flush();
            for ($i = 0; $i < 50 && !connection_aborted(); $i++) {
                usleep(100000);
                echo ": ping\n\n";
                flush();
            }
            PHP
        );

        $probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($probe === false) {
            return;
        }
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = proc_open(
            [
                PHP_BINARY, '-d', 'output_buffering=0',
                '-S', "127.0.0.1:{$port}", self::$docroot . DIRECTORY_SEPARATOR . 'router.php',
            ],
            [['file', $null, 'r'], ['file', $null, 'w'], ['file', $null, 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            return;
        }
        self::$server = $process;

        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if ($conn !== false) {
                fclose($conn);
                self::$origin = "http://127.0.0.1:{$port}";
                return;
            }
            usleep(50_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        // setUpBeforeClass() can return before creating the directory.
        if (self::$docroot !== '') {
            @unlink(self::$docroot . DIRECTORY_SEPARATOR . 'router.php');
            @rmdir(self::$docroot);
        }
    }

    /**
     * The regression itself: the server answers the GET only after 300 ms.
     * When startStandaloneSseStream() returns, the answer must already have
     * been received, so a request sent next cannot reach the server before
     * the stream it may be answered on.
     */
    public function testStartReturnsOnlyAfterTheServerAnsweredTheGet(): void
    {
        $origin = $this->requireServer();
        $transport = $this->newTransport("{$origin}/mcp?delay=300", connectionTimeout: 5.0);

        try {
            $transport->startStandaloneSseStream();

            $connection = $this->readSseConnection($transport);
            $this->assertNotNull($connection, 'the stream must stay attached');
            $this->assertSame(
                200,
                $connection->getResponseStatus(),
                'the GET must have been answered before startStandaloneSseStream() returned'
            );
            $this->assertTrue($connection->isActive(), 'a live event stream stays open');
            $this->assertFalse($connection->wasDeclinedByServer());
        } finally {
            $this->readSseConnection($transport)?->stop();
        }
    }

    /**
     * The wait is bounded. A server that accepts the connection but never
     * answers the GET must not hold connect() hostage: after the bound
     * (min of the fixed cap and the connection timeout) the transport
     * carries on exactly as before, with the stream still attached in case
     * the answer arrives later.
     */
    public function testStartGivesUpAfterTheBoundWhenTheGetIsNeverAnswered(): void
    {
        if (!function_exists('curl_init')) {
            $this->markTestSkipped('ext-curl is required');
        }
        // A listening socket that is never accepted: the kernel completes
        // the TCP handshake, so the GET is sent but never answered.
        $silent = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($silent === false) {
            $this->markTestSkipped("cannot open a local listening socket: {$errstr}");
        }
        $address = stream_socket_get_name($silent, false);
        $this->assertIsString($address);

        $transport = $this->newTransport("http://{$address}/mcp", connectionTimeout: 0.5);

        try {
            $started = microtime(true);
            $transport->startStandaloneSseStream();
            $elapsed = microtime(true) - $started;

            $this->assertGreaterThanOrEqual(0.4, $elapsed, 'the transport must wait for an answer');
            $this->assertLessThan(3.0, $elapsed, 'the wait must end at the bound');

            $connection = $this->readSseConnection($transport);
            $this->assertNotNull($connection, 'an unanswered stream stays attached, as before');
            $this->assertNull($connection->getResponseStatus());
            $this->assertTrue($connection->isActive());
        } finally {
            $this->readSseConnection($transport)?->stop();
            fclose($silent);
        }
    }

    /**
     * A 401 can be one step of HTTP authentication, not the answer. With
     * CURLAUTH_ANY, curl sends the GET without credentials, reads the
     * server's challenge, and retries with them on the same handle. The
     * readiness check must let that retry happen: the stream opens on the
     * second response, exactly as it did before the readiness wait existed.
     */
    public function testAuthenticationChallengeIsNotTreatedAsADecline(): void
    {
        $origin = $this->requireServer();
        $transport = new StreamableHttpTransport(
            config: new HttpConfiguration(
                endpoint: "{$origin}/mcp?auth=1",
                connectionTimeout: 5.0,
                curlOptions: [CURLOPT_HTTPAUTH => CURLAUTH_ANY, CURLOPT_USERPWD => 'user:secret']
            ),
            autoSse: true
        );
        $transport->setMessageDispatcher(static function (): void {});

        try {
            $transport->startStandaloneSseStream();

            $connection = $this->readSseConnection($transport);
            $this->assertNotNull($connection, 'the authenticated stream must stay attached');
            $this->assertSame(200, $connection->getResponseStatus(), 'curl must get to retry with credentials');
            $this->assertTrue($connection->isActive());
            $this->assertFalse($connection->wasDeclinedByServer());
        } finally {
            $this->readSseConnection($transport)?->stop();
        }
    }

    /**
     * A GET that fails outright (the server closes the connection without
     * answering) must leave the transport without a stream, as it did
     * before the readiness wait: the dead connection is detached, so a
     * later startStandaloneSseStream() opens a new one instead of
     * returning early on a connection that only looks active.
     */
    public function testFailedStreamIsDetachedSoALaterStartOpensANewOne(): void
    {
        if (!function_exists('curl_init')) {
            $this->markTestSkipped('ext-curl is required');
        }
        $probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($probe === false) {
            $this->markTestSkipped("cannot open a local listening socket: {$errstr}");
        }
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        // A separate process that accepts each connection and closes it at
        // once, so curl fails immediately and in either connection mode.
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $closer = proc_open(
            [
                PHP_BINARY, '-r',
                '$s = stream_socket_server("tcp://127.0.0.1:' . $port . '");'
                . ' while (($c = @stream_socket_accept($s, 10)) !== false) { fclose($c); }',
            ],
            [['file', $null, 'r'], ['file', $null, 'w'], ['file', $null, 'w']],
            $pipes
        );
        $this->assertIsResource($closer);

        try {
            $deadline = microtime(true) + 5.0;
            while (($conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2)) === false) {
                if (microtime(true) > $deadline) {
                    $this->markTestSkipped('the closing test server did not start');
                }
                usleep(50_000);
            }
            fclose($conn);

            $transport = $this->newTransport("http://127.0.0.1:{$port}/mcp", connectionTimeout: 5.0);
            $transport->startStandaloneSseStream();
            $this->assertNull(
                $this->readSseConnection($transport),
                'a stream whose GET failed must be detached'
            );
        } finally {
            proc_terminate($closer);
            proc_close($closer);
        }
    }

    private function requireServer(): string
    {
        if (!function_exists('curl_init')) {
            $this->markTestSkipped('ext-curl is required');
        }
        if (self::$origin === null) {
            $this->markTestSkipped('could not start the local PHP test server');
        }
        return self::$origin;
    }

    private function newTransport(string $endpoint, float $connectionTimeout): StreamableHttpTransport
    {
        $transport = new StreamableHttpTransport(
            config: new HttpConfiguration(endpoint: $endpoint, connectionTimeout: $connectionTimeout),
            autoSse: true
        );
        $transport->setMessageDispatcher(static function (): void {});
        return $transport;
    }

    private function readSseConnection(StreamableHttpTransport $transport): ?SseConnection
    {
        $prop = new ReflectionProperty($transport, 'sseConnection');
        $prop->setAccessible(true);
        /** @var SseConnection|null $value */
        $value = $prop->getValue($transport);
        return $value;
    }
}
