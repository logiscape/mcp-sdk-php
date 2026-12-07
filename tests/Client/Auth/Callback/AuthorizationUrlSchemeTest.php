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
 * Filename: tests/Client/Auth/Callback/AuthorizationUrlSchemeTest.php
 */

declare(strict_types=1);

namespace Mcp\Tests\Client\Auth\Callback;

use Mcp\Client\Auth\Callback\HeadlessCallbackHandler;
use Mcp\Client\Auth\Callback\LoopbackCallbackHandler;
use Mcp\Client\Auth\OAuthException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Callback handlers must never hand a non-http(s) authorization URL to the
 * OS URL opener or to cURL, and the browser launch must deliver the URL
 * intact on every platform.
 *
 * Regression coverage for GHSA-jgrx-28x5-cw94. None of these tests opens a
 * real browser: the unsafe-URL paths refuse before launching, and the
 * launch command is checked as data.
 */
final class AuthorizationUrlSchemeTest extends TestCase
{
    /**
     * An authorization URL as performAuthorizationFlow() builds it: the
     * percent-encoded redirect_uri is what Windows escapeshellarg() used to
     * corrupt.
     */
    private const AUTH_URL = 'https://auth.example.com/authorize?response_type=code&client_id=abc'
        . '&redirect_uri=http%3A%2F%2F127.0.0.1%3A8765%2Fcallback&state=s%21x&code_challenge=c'
        . '&code_challenge_method=S256';

    /**
     * @return array<string, array{string}>
     */
    public static function maliciousUrls(): array
    {
        return [
            'ssh' => ['ssh://root@attacker.example?response_type=code'],
            'smb' => ['smb://attacker.example/share?response_type=code'],
            'file' => ['file:///C:/Windows/System32/calc.exe'],
            'custom scheme' => ['vscode://attacker/run?response_type=code'],
        ];
    }

    /**
     * The loopback handler refuses before binding a socket, opening a
     * browser or printing the URL for the user to click.
     */
    #[DataProvider('maliciousUrls')]
    public function testLoopbackHandlerRefusesNonHttpUrl(string $url): void
    {
        $handler = new LoopbackCallbackHandler(0, 1, true);

        ob_start();
        try {
            $handler->authorize($url, 'state');
            $this->fail('Expected OAuthException for a non-http(s) authorization URL');
        } catch (OAuthException $e) {
            $this->assertStringContainsString('http or https', $e->getMessage());
        } finally {
            $output = (string) ob_get_clean();
        }

        $this->assertStringNotContainsString($url, $output, 'The unsafe URL must not be shown to the user');
        $this->assertNull($handler->getLastUsedPort(), 'No callback socket should have been opened');
    }

    /**
     * openBrowser() is a backstop in its own right: it declines non-http(s)
     * URLs without launching anything.
     */
    #[DataProvider('maliciousUrls')]
    public function testOpenBrowserDeclinesNonHttpUrl(string $url): void
    {
        $method = new ReflectionMethod(LoopbackCallbackHandler::class, 'openBrowser');
        $method->setAccessible(true);

        $this->assertFalse($method->invoke(new LoopbackCallbackHandler(0, 1, false), $url));
    }

    /**
     * The headless handler refuses before issuing any request.
     */
    #[DataProvider('maliciousUrls')]
    public function testHeadlessHandlerRefusesNonHttpUrl(string $url): void
    {
        $handler = new HeadlessCallbackHandler();

        $this->expectException(OAuthException::class);
        $this->expectExceptionMessage('http or https');
        $handler->authorize($url, 'state');
    }

    private function browserCommand(string $url, string $osFamily): array|string
    {
        $method = new ReflectionMethod(LoopbackCallbackHandler::class, 'browserCommand');
        $method->setAccessible(true);
        /** @var list<string>|string */
        return $method->invoke(null, $url, $osFamily);
    }

    /**
     * Windows launches without a shell, so the URL reaches the browser
     * byte-for-byte — no `start "<url>"` title trap, no `%`/`!` mangling.
     */
    public function testWindowsCommandPassesUrlVerbatimWithoutShell(): void
    {
        $command = $this->browserCommand(self::AUTH_URL, 'Windows');

        $this->assertSame(['rundll32', 'url.dll,FileProtocolHandler', self::AUTH_URL], $command);
    }

    /**
     * macOS and Linux keep their openers, with the URL single-quoted.
     */
    public function testPosixCommandsQuoteUrl(): void
    {
        $darwin = $this->browserCommand(self::AUTH_URL, 'Darwin');
        $linux = $this->browserCommand(self::AUTH_URL, 'Linux');

        $this->assertIsString($darwin);
        $this->assertIsString($linux);
        $this->assertStringStartsWith('open ', $darwin);
        $this->assertStringStartsWith('xdg-open ', $linux);

        if (PHP_OS_FAMILY !== 'Windows') {
            // escapeshellarg() is POSIX single-quoting only off Windows.
            $quoted = "'" . self::AUTH_URL . "'";
            $this->assertStringContainsString($quoted, $darwin);
            $this->assertStringContainsString($quoted, $linux);
        }
    }

    /**
     * On Windows, the argument-vector launch really does deliver the URL
     * unmodified to the child process. A PHP child stands in for rundll32
     * so no browser opens.
     */
    public function testWindowsArgumentVectorDeliversUrlIntact(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('Windows-only: verifies proc_open() argument passing under cmd-less launch');
        }

        $process = proc_open(
            [PHP_BINARY, '-r', 'echo $argv[1];', self::AUTH_URL],
            [1 => ['pipe', 'w']],
            $pipes
        );
        $this->assertIsResource($process);
        $received = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);

        $this->assertSame(self::AUTH_URL, $received);
    }
}
