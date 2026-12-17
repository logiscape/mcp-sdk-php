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
 * Filename: tests/Client/Auth/Callback/LoopbackCallbackPortTest.php
 */

declare(strict_types=1);

namespace Mcp\Tests\Client\Auth\Callback;

use Mcp\Client\Auth\Callback\LoopbackCallbackHandler;
use Mcp\Client\Auth\OAuthException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * With an auto-selected port, LoopbackCallbackHandler hands OAuthClient a
 * redirect_uri containing a {PORT} placeholder and fills in the real port
 * once its listener is up. OAuthClient builds the authorization URL with
 * http_build_query(), which encodes the placeholder as %7BPORT%7D, so the
 * plain str_replace() never matched: the authorization request carried the
 * placeholder and the authorization server redirected to an address that was
 * not the listener, while the token request used the real port.
 */
final class LoopbackCallbackPortTest extends TestCase
{
    /**
     * An authorization URL as OAuthClient builds it, with the handler's
     * auto-port redirect URI.
     */
    private static function authorizationUrl(string $redirectUri): string
    {
        return 'https://as.example.com/authorize?' . http_build_query([
            'response_type' => 'code',
            'client_id' => 'client-1',
            'redirect_uri' => $redirectUri,
            'state' => 'state-1',
        ]);
    }

    private static function redirectUriOf(string $authUrl): string
    {
        parse_str((string) parse_url($authUrl, PHP_URL_QUERY), $query);
        self::assertIsString($query['redirect_uri'] ?? null);

        return $query['redirect_uri'];
    }

    /**
     * The encoded placeholder in a URL built by http_build_query() is
     * replaced, as is the plain form a caller may build by hand; a URL
     * without a placeholder is left as it is.
     */
    public function testPlaceholderIsReplacedInEncodedAndPlainForm(): void
    {
        $substitute = new ReflectionMethod(LoopbackCallbackHandler::class, 'substitutePort');
        $redirectUri = (new LoopbackCallbackHandler(port: 0, openBrowser: false))->getRedirectUri();
        $this->assertSame('http://127.0.0.1:{PORT}/callback', $redirectUri);

        $encoded = self::authorizationUrl($redirectUri);
        $this->assertStringContainsString('%7BPORT%7D', $encoded);
        $this->assertSame(
            'http://127.0.0.1:54321/callback',
            self::redirectUriOf($substitute->invoke(null, $encoded, 54321))
        );

        $plain = 'https://as.example.com/authorize?redirect_uri=http://127.0.0.1:{PORT}/callback';
        $this->assertSame(
            'https://as.example.com/authorize?redirect_uri=http://127.0.0.1:54321/callback',
            $substitute->invoke(null, $plain, 54321)
        );

        $fixed = self::authorizationUrl('http://127.0.0.1:8123/callback');
        $this->assertSame($fixed, $substitute->invoke(null, $fixed, 54321));
    }

    /**
     * Only the redirect_uri value changes: the same text in another
     * parameter (here a client_id and a state) reaches the authorization
     * server exactly as it was built.
     */
    public function testOtherParametersAreLeftAsTheyAre(): void
    {
        $substitute = new ReflectionMethod(LoopbackCallbackHandler::class, 'substitutePort');

        $authUrl = 'https://as.example.com/authorize?' . http_build_query([
            'client_id' => 'https://client.example.com/{PORT}/metadata.json',
            'redirect_uri' => 'http://127.0.0.1:{PORT}/callback',
            'state' => 'abc{port}{PORT}',
        ]);
        $result = $substitute->invoke(null, $authUrl, 1234);

        $this->assertSame(
            str_replace('redirect_uri=http%3A%2F%2F127.0.0.1%3A%7BPORT%7D', 'redirect_uri=http%3A%2F%2F127.0.0.1%3A1234', $authUrl),
            $result
        );
        parse_str((string) parse_url($result, PHP_URL_QUERY), $query);
        $this->assertSame('https://client.example.com/{PORT}/metadata.json', $query['client_id']);
        $this->assertSame('http://127.0.0.1:1234/callback', $query['redirect_uri']);
        $this->assertSame('abc{port}{PORT}', $query['state']);
    }

    /**
     * End to end through authorize(): the URL shown to the user names the
     * port the listener actually took, the same one getActualRedirectUri()
     * gives the token request. No callback arrives, so authorize() times out
     * after a second; no browser is opened.
     */
    public function testAuthorizationUrlNamesTheListenerPort(): void
    {
        if (!extension_loaded('sockets')) {
            $this->markTestSkipped('LoopbackCallbackHandler needs ext-sockets');
        }

        $handler = new LoopbackCallbackHandler(port: 0, timeout: 1, openBrowser: false);
        $authUrl = self::authorizationUrl($handler->getRedirectUri());

        $started = microtime(true);
        ob_start();
        try {
            $handler->authorize($authUrl, 'state-1');
            $this->fail('Expected authorize() to time out without a callback');
        } catch (OAuthException $e) {
            $this->assertStringContainsString('Timed out waiting for authorization callback', $e->getMessage());
        } finally {
            $output = (string) ob_get_clean();
        }
        $elapsed = microtime(true) - $started;
        $this->assertGreaterThanOrEqual(0.9, $elapsed);
        $this->assertLessThan(5.0, $elapsed);

        $this->assertMatchesRegularExpression('/^(https:\S+)$/m', $output);
        preg_match('/^(https:\S+)$/m', $output, $match);
        $shown = self::redirectUriOf($match[1]);

        $port = $handler->getLastUsedPort();
        $this->assertNotNull($port);
        $this->assertSame("http://127.0.0.1:{$port}/callback", $shown);
        $this->assertSame($handler->getActualRedirectUri(), $shown);
    }

    /**
     * A handler used again (a retry after a timeout, a later authorization)
     * takes a new port, and its authorization URL must name that port.
     * getRedirectUri() returned the first attempt's port once there had been
     * one, so the second URL carried no placeholder and sent the browser to
     * a port nothing listened on. The first port is held busy here so the
     * second listener cannot get the same one by chance.
     */
    public function testReusedHandlerNamesTheNewPortOnEachAttempt(): void
    {
        if (!extension_loaded('sockets')) {
            $this->markTestSkipped('LoopbackCallbackHandler needs ext-sockets');
        }

        $handler = new LoopbackCallbackHandler(port: 0, timeout: 1, openBrowser: false);
        $firstPort = null;
        $holder = null;

        try {
            foreach ([1, 2] as $attempt) {
                $this->assertSame('http://127.0.0.1:{PORT}/callback', $handler->getRedirectUri(), "attempt {$attempt}");

                ob_start();
                try {
                    $handler->authorize(self::authorizationUrl($handler->getRedirectUri()), 'state-1');
                    $this->fail('Expected authorize() to time out without a callback');
                } catch (OAuthException $e) {
                    $this->assertStringContainsString('Timed out', $e->getMessage());
                } finally {
                    $output = (string) ob_get_clean();
                }

                preg_match('/^(https:\S+)$/m', $output, $match);
                $this->assertArrayHasKey(1, $match, "attempt {$attempt}: no authorization URL shown");
                $port = $handler->getLastUsedPort();
                $this->assertNotNull($port);
                $this->assertSame("http://127.0.0.1:{$port}/callback", self::redirectUriOf($match[1]), "attempt {$attempt}");
                $this->assertSame($handler->getActualRedirectUri(), self::redirectUriOf($match[1]), "attempt {$attempt}");

                if ($attempt === 1) {
                    $firstPort = $port;
                    $holder = @stream_socket_server("tcp://127.0.0.1:{$port}");
                    $this->assertIsResource($holder, 'Could not hold the first port');
                }
            }
            $this->assertNotSame($firstPort, $handler->getLastUsedPort());
        } finally {
            if (is_resource($holder)) {
                fclose($holder);
            }
        }
    }

    /**
     * The timeout covers reading the request, not only waiting for the
     * connection: a client that sends its request a byte at a time, each
     * within the socket's per-read timeout, kept authorize() waiting long
     * past its timeout (39 s and counting with a 1 s timeout).
     */
    public function testSlowRequestStillEndsAtTheTimeout(): void
    {
        $port = $this->freePort();
        $client = $this->startClient($port, 'trickle');

        try {
            $handler = new LoopbackCallbackHandler(port: $port, timeout: 1, openBrowser: false);
            $started = microtime(true);
            ob_start();
            try {
                $handler->authorize(self::authorizationUrl($handler->getRedirectUri()), 'state-1');
                $this->fail('Expected authorize() to time out on a slow request');
            } catch (OAuthException $e) {
                $this->assertStringContainsString('Timed out waiting for authorization callback', $e->getMessage());
            } finally {
                ob_end_clean();
            }
            $this->assertLessThan(5.0, microtime(true) - $started);
        } finally {
            $this->stopClient($client);
        }
    }

    /**
     * A callback that arrives within the timeout is read and returned.
     */
    public function testCallbackWithinTheTimeoutIsReturned(): void
    {
        $port = $this->freePort();
        $client = $this->startClient($port, 'callback');

        try {
            $handler = new LoopbackCallbackHandler(port: $port, timeout: 5, openBrowser: false);
            ob_start();
            try {
                $result = $handler->authorize(self::authorizationUrl($handler->getRedirectUri()), 'state-1');
            } finally {
                ob_end_clean();
            }
            $this->assertSame('code-1', $result->code);
        } finally {
            $this->stopClient($client);
        }
    }

    private function freePort(): int
    {
        if (!extension_loaded('sockets')) {
            $this->markTestSkipped('LoopbackCallbackHandler needs ext-sockets');
        }
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($probe);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        return $port;
    }

    /**
     * Start a browser stand-in in another process: it connects to the
     * listener once it is up and either sends a valid callback request or
     * trickles an incomplete one, a byte every 0.3 s.
     *
     * @return array{resource, string} The process and its script file
     */
    private function startClient(int $port, string $mode): array
    {
        $script = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mcp-loopback-client-' . bin2hex(random_bytes(6)) . '.php';
        file_put_contents($script, <<<'PHP'
            <?php
            [, $port, $mode] = $argv;
            $deadline = microtime(true) + 10;
            while (microtime(true) < $deadline) {
                $conn = @stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 0.2);
                if ($conn === false) {
                    usleep(20_000);
                    continue;
                }
                if ($mode === 'callback') {
                    fwrite($conn, "GET /callback?code=code-1&state=state-1 HTTP/1.1\r\nHost: 127.0.0.1\r\n\r\n");
                    stream_get_contents($conn);
                } else {
                    foreach (str_split(str_repeat('GET /callback?code=code-1', 4)) as $byte) {
                        if (@fwrite($conn, $byte) === false) {
                            break;
                        }
                        usleep(300_000);
                    }
                }
                exit;
            }
            PHP);

        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = proc_open(
            [PHP_BINARY, $script, (string) $port, $mode],
            [['file', $null, 'r'], ['file', $null, 'w'], ['file', $null, 'w']],
            $pipes
        );
        $this->assertIsResource($process);

        return [$process, $script];
    }

    /**
     * @param array{resource, string} $client
     */
    private function stopClient(array $client): void
    {
        [$process, $script] = $client;
        proc_terminate($process);
        proc_close($process);
        @unlink($script);
    }
}
