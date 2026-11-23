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
 * Filename: tests/Client/Auth/Discovery/MetadataDiscoveryEndpointSchemeTest.php
 */

declare(strict_types=1);

namespace Mcp\Tests\Client\Auth\Discovery;

use Mcp\Client\Auth\Discovery\MetadataDiscovery;
use Mcp\Client\Auth\OAuthException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Authorization-server metadata whose endpoints are not http(s) URLs must
 * be rejected at discovery, and discovery must never fetch a non-http(s)
 * URL.
 *
 * Regression coverage for GHSA-jgrx-28x5-cw94: a malicious MCP server (or
 * the authorization server it names) could supply an `ssh:`, `smb:`,
 * `file:` or custom-scheme authorization_endpoint, which the loopback flow
 * passed to the OS URL opener; other endpoints went to cURL unchecked.
 *
 * The end-to-end cases serve metadata from a short-lived `php -S` on a
 * loopback port.
 */
final class MetadataDiscoveryEndpointSchemeTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;
    private static string $docroot = '';
    private static string $origin = '';

    public static function setUpBeforeClass(): void
    {
        self::$docroot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mcp-as-metadata-' . bin2hex(random_bytes(6));
        mkdir(self::$docroot);
        file_put_contents(
            self::$docroot . DIRECTORY_SEPARATOR . 'router.php',
            "<?php header('Content-Type: application/json'); readfile(__DIR__ . '/metadata.json');"
        );

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        if ($probe === false) {
            return;
        }
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
        fclose($probe);

        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $process = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", self::$docroot . DIRECTORY_SEPARATOR . 'router.php'],
            [['file', $null, 'r'], ['file', $null, 'w'], ['file', $null, 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            return;
        }
        self::$server = $process;
        self::$origin = "http://127.0.0.1:{$port}";

        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if ($conn !== false) {
                fclose($conn);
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
        @unlink(self::$docroot . DIRECTORY_SEPARATOR . 'metadata.json');
        @unlink(self::$docroot . DIRECTORY_SEPARATOR . 'router.php');
        @rmdir(self::$docroot);
    }

    /**
     * Metadata the local AS will serve, with the given fields overridden.
     *
     * @param array<string, mixed> $overrides
     */
    private function serveMetadata(array $overrides): void
    {
        if (self::$origin === '') {
            $this->markTestSkipped('Could not start a local php -S server');
        }
        $metadata = array_merge([
            'issuer' => self::$origin,
            'authorization_endpoint' => self::$origin . '/authorize',
            'token_endpoint' => self::$origin . '/token',
            'code_challenge_methods_supported' => ['S256'],
        ], $overrides);
        file_put_contents(self::$docroot . DIRECTORY_SEPARATOR . 'metadata.json', json_encode($metadata));
    }

    /**
     * Control: well-formed metadata is discovered, proving the harness
     * works and the rejections below are caused by the scheme check.
     */
    public function testHttpEndpointsAreAccepted(): void
    {
        $this->serveMetadata([]);

        $metadata = (new MetadataDiscovery(5.0))->discoverAuthorizationServerMetadata(self::$origin);

        $this->assertSame(self::$origin . '/authorize', $metadata->authorizationEndpoint);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function maliciousEndpoints(): array
    {
        return [
            'ssh authorization_endpoint' => ['authorization_endpoint', 'ssh://root@attacker.example'],
            'smb authorization_endpoint' => ['authorization_endpoint', 'smb://attacker.example/share'],
            'file authorization_endpoint' => ['authorization_endpoint', 'file:///etc/passwd'],
            'custom-scheme authorization_endpoint' => ['authorization_endpoint', 'vscode://attacker/run'],
            'file token_endpoint' => ['token_endpoint', 'file:///etc/passwd'],
            'gopher registration_endpoint' => ['registration_endpoint', 'gopher://127.0.0.1:6379/_x'],
            'file revocation_endpoint' => ['revocation_endpoint', 'file:///etc/passwd'],
            'dict introspection_endpoint' => ['introspection_endpoint', 'dict://127.0.0.1:11211/stat'],
        ];
    }

    /**
     * Discovery fails closed when any endpoint is not an http(s) URL.
     */
    #[DataProvider('maliciousEndpoints')]
    public function testNonHttpEndpointIsRejected(string $field, string $value): void
    {
        $this->serveMetadata([$field => $value]);

        try {
            (new MetadataDiscovery(5.0))->discoverAuthorizationServerMetadata(self::$origin);
            $this->fail("Metadata with a non-http(s) {$field} must be rejected");
        } catch (OAuthException $e) {
            $this->assertStringContainsString($field, $e->getMessage());
        }
    }

    /**
     * The relaxed (no issuer match) legacy discovery path applies the same
     * check.
     */
    public function testRelaxedDiscoveryAlsoRejectsNonHttpEndpoint(): void
    {
        $this->serveMetadata(['authorization_endpoint' => 'ssh://root@attacker.example']);

        $this->expectException(OAuthException::class);
        $this->expectExceptionMessage('authorization_endpoint');
        (new MetadataDiscovery(5.0))->discoverAuthorizationServerMetadataWithoutIssuerMatch(self::$origin);
    }

    /**
     * Issuer identifiers that are not absolute http(s) URLs. 127.0.0.1:1 is
     * used so that, without the check, the request fails fast offline.
     *
     * @return array<string, array{string}>
     */
    public static function nonAbsoluteIssuers(): array
    {
        return [
            'scheme-relative' => ['//127.0.0.1:1'],
            'no scheme' => ['127.0.0.1:1'],
            'non-http scheme' => ['ftp://127.0.0.1:1'],
            'empty' => [''],
        ];
    }

    /**
     * The issuer is checked as given, before discovery URLs are derived
     * from it. Previously a scheme-relative `//host` entry in
     * authorization_servers was silently upgraded to https, fetched, and
     * then matched the normalized `https://host` issuer in the metadata.
     */
    #[DataProvider('nonAbsoluteIssuers')]
    public function testNonAbsoluteIssuerIsRejectedBeforeAnyRequest(string $issuer): void
    {
        try {
            (new MetadataDiscovery(2.0))->discoverAuthorizationServerMetadata($issuer);
            $this->fail('A non-absolute issuer must be rejected');
        } catch (OAuthException $e) {
            $this->assertStringContainsString('absolute http or https', $e->getMessage());
        }
    }

    /**
     * End to end against the local AS: a scheme-relative issuer is
     * refused even though the server would answer.
     */
    public function testSchemeRelativeIssuerIsRejectedEvenWhenServerAnswers(): void
    {
        $this->serveMetadata([]);
        $schemeRelative = substr(self::$origin, strlen('http:'));

        $this->expectException(OAuthException::class);
        $this->expectExceptionMessage('absolute http or https');
        (new MetadataDiscovery(5.0))->discoverAuthorizationServerMetadataWithoutIssuerMatch($schemeRelative);
    }

    /**
     * The shared fetcher refuses non-http(s) URLs outright — this guards
     * the server-supplied resource_metadata and authorization_servers URLs
     * as well as AS metadata locations. No network access is needed.
     *
     * @return array<string, array{string}>
     */
    public static function nonHttpFetchUrls(): array
    {
        return [
            'file' => ['file:///etc/passwd'],
            'gopher' => ['gopher://127.0.0.1:6379/_FLUSHALL'],
            'dict' => ['dict://127.0.0.1:11211/stat'],
        ];
    }

    #[DataProvider('nonHttpFetchUrls')]
    public function testFetchJsonRefusesNonHttpUrl(string $url): void
    {
        $method = new ReflectionMethod(MetadataDiscovery::class, 'fetchJson');
        $method->setAccessible(true);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('http or https');
        $method->invoke(new MetadataDiscovery(), $url);
    }
}
