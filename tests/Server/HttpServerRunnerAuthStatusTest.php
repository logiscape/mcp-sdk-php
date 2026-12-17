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
 * Filename: tests/Server/HttpServerRunnerAuthStatusTest.php
 */

declare(strict_types=1);

namespace Mcp\Tests\Server;

use PHPUnit\Framework\TestCase;

/**
 * A token without the required scope must get 403 with an insufficient_scope
 * challenge (RFC 6750 section 3.1, MCP authorization spec), not 401: clients
 * such as this SDK's StreamableHttpTransport only start a scope step-up on
 * 403.
 *
 * The transport built a 403, but the runner set the status before sending
 * the headers, and PHP's header() sets the status to 401 whenever a
 * WWW-Authenticate header is sent. BufferedIo cannot show that SAPI
 * behaviour, so these cases run a real McpServer under a short-lived
 * `php -S`.
 */
final class HttpServerRunnerAuthStatusTest extends TestCase
{
    private const SECRET = 'test-secret-test-secret-test-secret!';
    private const ISSUER = 'https://issuer.test';
    private const AUDIENCE = 'https://mcp.test';

    /** @var resource|null */
    private static $server = null;
    private static string $docroot = '';
    private static string $origin = '';

    public static function setUpBeforeClass(): void
    {
        self::$docroot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'mcp-auth-status-' . bin2hex(random_bytes(6));
        mkdir(self::$docroot);
        $autoload = var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true);
        $secret = var_export(self::SECRET, true);
        $issuer = var_export(self::ISSUER, true);
        $audience = var_export(self::AUDIENCE, true);
        file_put_contents(self::$docroot . DIRECTORY_SEPARATOR . 'router.php', <<<PHP
            <?php
            require {$autoload};
            (new Mcp\Server\McpServer('auth-status'))
                ->withAuth(
                    new Mcp\Server\Auth\JwtTokenValidator(key: {$secret}, algorithm: 'HS256', issuer: {$issuer}, audience: {$audience}),
                    {$issuer},
                    {$audience}
                )
                ->httpOptions(['required_scope' => 'mcp'])
                ->tool('whoami', 'Returns a marker', fn (): string => 'MARKER')
                ->run();
            PHP);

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
        @unlink(self::$docroot . DIRECTORY_SEPARATOR . 'router.php');
        @rmdir(self::$docroot);
    }

    /**
     * An HS256 token the server accepts, apart from its scope claim.
     */
    private static function token(string $scope): string
    {
        $encode = static fn (string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $header = $encode((string) json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $payload = $encode((string) json_encode([
            'iss' => self::ISSUER,
            'aud' => self::AUDIENCE,
            'sub' => 'user-1',
            'iat' => time(),
            'exp' => time() + 600,
            'scope' => $scope,
        ]));

        return "{$header}.{$payload}." . $encode(hash_hmac('sha256', "{$header}.{$payload}", self::SECRET, true));
    }

    /**
     * POST an initialize request; returns the status code and the
     * WWW-Authenticate header (or null).
     *
     * @return array{int, string|null}
     */
    private function initialize(?string $bearer): array
    {
        if (self::$origin === '') {
            $this->markTestSkipped('Could not start a local php -S server');
        }

        $headers = "Content-Type: application/json\r\nAccept: application/json, text/event-stream\r\n";
        if ($bearer !== null) {
            $headers .= "Authorization: Bearer {$bearer}\r\n";
        }
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => $headers,
            'content' => (string) json_encode([
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'initialize',
                'params' => [
                    'protocolVersion' => '2025-06-18',
                    'capabilities' => new \stdClass(),
                    'clientInfo' => ['name' => 'test', 'version' => '1'],
                ],
            ]),
            'ignore_errors' => true,
            'timeout' => 10,
        ]]);

        $http_response_header = [];
        @file_get_contents(self::$origin . '/', false, $context);
        $responseHeaders = $http_response_header;
        $this->assertNotEmpty($responseHeaders, 'No response from the local server');

        preg_match('#^HTTP/\S+ (\d{3})#', $responseHeaders[0], $status);
        $challenge = null;
        foreach ($responseHeaders as $line) {
            if (stripos($line, 'WWW-Authenticate:') === 0) {
                $challenge = trim(substr($line, strlen('WWW-Authenticate:')));
            }
        }

        return [(int) ($status[1] ?? 0), $challenge];
    }

    public function testTokenWithoutTheRequiredScopeGets403(): void
    {
        foreach (['files:read', 'mcp:read'] as $scope) {
            [$status, $challenge] = $this->initialize(self::token($scope));

            $this->assertSame(403, $status, "scope '{$scope}'");
            $this->assertNotNull($challenge);
            $this->assertStringContainsString('error="insufficient_scope"', $challenge);
            $this->assertStringContainsString('scope="mcp"', $challenge);
        }
    }

    public function testMissingOrInvalidTokenStillGets401(): void
    {
        [$status, $challenge] = $this->initialize(null);
        $this->assertSame(401, $status);
        $this->assertNotNull($challenge);
        $this->assertStringContainsString('resource_metadata=', $challenge);

        [$status, $challenge] = $this->initialize('not.a.token');
        $this->assertSame(401, $status);
        $this->assertNotNull($challenge);
        $this->assertStringContainsString('error="invalid_token"', $challenge);
    }

    public function testTokenWithTheRequiredScopeIsAccepted(): void
    {
        [$status, $challenge] = $this->initialize(self::token('files:read mcp'));

        $this->assertSame(200, $status);
        $this->assertNull($challenge);
    }
}
