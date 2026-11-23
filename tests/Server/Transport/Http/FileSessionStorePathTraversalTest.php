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
 * Filename: tests/Server/Transport/Http/FileSessionStorePathTraversalTest.php
 */

declare(strict_types=1);

namespace Mcp\Tests\Server\Transport\Http;

use Mcp\Server\Transport\Http\FileSessionStore;
use Mcp\Server\Transport\Http\HttpMessage;
use Mcp\Server\Transport\Http\HttpSession;
use Mcp\Server\Transport\HttpServerTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Session ids from the Mcp-Session-Id header must never address a file
 * outside the session directory.
 *
 * Regression coverage for GHSA-fxwf-7gvm-jfhp: FileSessionStore embedded
 * the raw header value in the file path. On Windows, `..` segments are
 * collapsed lexically even beneath the non-existent `session-x` prefix, so
 * an unauthenticated request could load any `*.json` file as a session and,
 * if it parsed as expired, delete it. The outside-file tests below fail on
 * Windows against the unpatched store; on POSIX they pin the behavior.
 */
final class FileSessionStorePathTraversalTest extends TestCase
{
    private string $base;
    private string $sessionDir;
    private string $outsideFile;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mcp-session-traversal-' . bin2hex(random_bytes(6));
        $this->sessionDir = $this->base . DIRECTORY_SEPARATOR . 'sessions';
        mkdir($this->sessionDir, 0777, true);

        // A file one level above the session directory whose content parses
        // as an expired session — the shape getSession() deletes on sight.
        $this->outsideFile = $this->base . DIRECTORY_SEPARATOR . 'app-config.json';
        file_put_contents($this->outsideFile, json_encode(['state' => 'expired', 'secret' => 'keep-me']));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->sessionDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->sessionDir);
        @unlink($this->outsideFile);
        @rmdir($this->base);
    }

    /**
     * Ids reaching app-config.json in the parent directory, via either
     * separator, plus other characters with filesystem meaning.
     *
     * @return array<string, array{string}>
     */
    public static function unsafeIds(): array
    {
        return [
            'backslash traversal' => ['x\\..\\..\\app-config'],
            'slash traversal' => ['x/../../app-config'],
            'mixed traversal' => ['x\\../..\\app-config'],
            'bare parent' => ['..'],
            'dot in id' => ['abc.def'],
            'NTFS stream' => ['abc:stream'],
            'empty' => [''],
            'over length' => [str_repeat('a', 129)],
            'null byte' => ["abc\0def"],
        ];
    }

    /**
     * Unsafe ids load as an unknown session (null), never as file content.
     */
    #[DataProvider('unsafeIds')]
    public function testLoadTreatsUnsafeIdAsUnknown(string $id): void
    {
        $store = new FileSessionStore($this->sessionDir);
        $this->assertNull($store->load($id));
    }

    /**
     * delete() with an unsafe id touches nothing.
     */
    #[DataProvider('unsafeIds')]
    public function testDeleteIgnoresUnsafeId(string $id): void
    {
        $store = new FileSessionStore($this->sessionDir);
        $store->delete($id);
        $this->assertFileExists($this->outsideFile);
    }

    /**
     * Saving a session whose id would escape the directory fails loudly
     * instead of writing outside it.
     */
    public function testSaveRejectsUnsafeId(): void
    {
        $store = new FileSessionStore($this->sessionDir);
        $this->expectException(\InvalidArgumentException::class);
        $store->save(new HttpSession('x\\..\\..\\app-config'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function safeIds(): array
    {
        return [
            'SDK-generated hex' => [(new HttpSession())->getId()],
            'UUID' => ['9b2f6a1e-3c4d-4e5f-8a9b-0c1d2e3f4a5b'],
            'base64url' => ['dGVzdC1zZXNzaW9u_aWQ-1'],
            'max length' => [str_repeat('a', 128)],
        ];
    }

    /**
     * Legitimate opaque id formats still round-trip.
     */
    #[DataProvider('safeIds')]
    public function testSafeIdRoundTrips(string $id): void
    {
        $store = new FileSessionStore($this->sessionDir);
        $session = new HttpSession($id);
        $session->activate();
        $store->save($session);

        $loaded = $store->load($id);
        $this->assertNotNull($loaded);
        $this->assertSame($id, $loaded->getId());
    }

    /**
     * Through the transport: getSession() — reached before authorization —
     * neither returns the outside file as a session nor deletes it.
     */
    public function testTransportGetSessionLeavesOutsideFileAlone(): void
    {
        $transport = new HttpServerTransport(['auto_detect' => false], new FileSessionStore($this->sessionDir));

        $this->assertNull($transport->getSession('x\\..\\..\\app-config'));
        $this->assertFileExists($this->outsideFile);
        $this->assertStringContainsString('keep-me', (string) file_get_contents($this->outsideFile));
    }

    /**
     * End to end: an unauthenticated legacy request carrying a traversal
     * session id is answered as an unknown session and the outside file
     * survives.
     */
    public function testHandleRequestWithTraversalSessionIdLeavesOutsideFileAlone(): void
    {
        $transport = new HttpServerTransport(['auto_detect' => false], new FileSessionStore($this->sessionDir));

        $request = new HttpMessage((string) json_encode([
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/list',
            'params' => [],
        ]));
        $request->setMethod('POST');
        $request->setUri('/mcp');
        $request->setHeader('Content-Type', 'application/json');
        $request->setHeader('Accept', 'application/json, text/event-stream');
        $request->setHeader('Mcp-Session-Id', 'x\\..\\..\\app-config');

        $response = $transport->handleRequest($request);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertFileExists($this->outsideFile);
    }
}
