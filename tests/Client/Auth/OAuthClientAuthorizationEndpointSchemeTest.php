<?php

/**
 * Model Context Protocol SDK for PHP
 *
 * (c) 2026 Logiscape LLC <https://logiscape.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 *
 * @package    logiscape/mcp-sdk-php
 * @author     Josh Abbott <https://joshabbott.com>
 * @copyright  Logiscape LLC
 * @license    MIT License
 * @link       https://github.com/logiscape/mcp-sdk-php
 *
 * Filename: tests/Client/Auth/OAuthClientAuthorizationEndpointSchemeTest.php
 */

declare(strict_types=1);

namespace Mcp\Tests\Client\Auth;

use Mcp\Client\Auth\Callback\AuthorizationCallbackInterface;
use Mcp\Client\Auth\Callback\AuthorizationCallbackResult;
use Mcp\Client\Auth\Discovery\AuthorizationServerMetadata;
use Mcp\Client\Auth\Discovery\MetadataDiscovery;
use Mcp\Client\Auth\Discovery\ProtectedResourceMetadata;
use Mcp\Client\Auth\OAuthClient;
use Mcp\Client\Auth\OAuthConfiguration;
use Mcp\Client\Auth\OAuthException;
use Mcp\Client\Auth\Registration\ClientCredentials;
use Mcp\Client\Auth\Token\MemoryTokenStorage;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;

/**
 * The authorization URL is built from authorization_endpoint in the
 * authorization server metadata, which the remote MCP server (or the
 * authorization server it names) controls. Callback handlers pass that URL
 * to the OS launcher (LoopbackCallbackHandler) or to a browser redirect (the
 * web client sets window.location.href to it), so only absolute http(s)
 * endpoints may be used; anything else must fail before a handler sees it.
 */
final class OAuthClientAuthorizationEndpointSchemeTest extends TestCase
{
    private const RESOURCE_URL = 'https://api.example.com/mcp';
    private const ISSUER = 'https://as.example.com';

    /**
     * Callback handler that records the URL it was given and stops the flow.
     */
    private function makeHaltingCallback(): AuthorizationCallbackInterface
    {
        return new class implements AuthorizationCallbackInterface {
            public ?string $capturedAuthUrl = null;

            public function authorize(string $authUrl, string $state): string|AuthorizationCallbackResult
            {
                $this->capturedAuthUrl = $authUrl;
                throw new RuntimeException('HALT_BEFORE_TOKEN_REQUEST');
            }

            public function getRedirectUri(): string
            {
                return 'http://127.0.0.1/callback';
            }
        };
    }

    /**
     * OAuthClient whose discovery returns metadata with the given
     * authorization_endpoint (pre-registered credentials, so no registration).
     */
    private function createClient(AuthorizationCallbackInterface $callback, string $authorizationEndpoint): OAuthClient
    {
        $config = new OAuthConfiguration(
            clientCredentials: new ClientCredentials('test-client', null, 'none', issuer: self::ISSUER),
            tokenStorage: new MemoryTokenStorage(),
            authCallback: $callback,
            redirectUri: 'http://127.0.0.1/callback',
        );
        $client = new OAuthClient($config);

        $discovery = $this->createMock(MetadataDiscovery::class);
        $discovery->method('discoverResourceMetadata')
            ->willReturn(new ProtectedResourceMetadata(
                resource: self::RESOURCE_URL,
                authorizationServers: [self::ISSUER],
            ));
        $discovery->method('discoverAuthorizationServerMetadata')
            ->willReturn(new AuthorizationServerMetadata(
                issuer: self::ISSUER,
                authorizationEndpoint: $authorizationEndpoint,
                tokenEndpoint: self::ISSUER . '/token',
                codeChallengeMethodsSupported: ['S256'],
            ));

        $ref = new ReflectionProperty(OAuthClient::class, 'discovery');
        $ref->setAccessible(true);
        $ref->setValue($client, $discovery);

        return $client;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function rejectedEndpointProvider(): array
    {
        return [
            'javascript: (web client redirect)' => ['javascript:document.title=1//'],
            'javascript: mixed case' => ['JavaScript:document.title=1//'],
            'data: URL' => ['data:text/html,<p>x</p>'],
            'vbscript: URL' => ['vbscript:msgbox(1)'],
            'local file' => ['file:///tmp/payload.desktop'],
            'custom scheme handler' => ['custom-app:open'],
            'leading space before javascript:' => [' javascript:document.title=1//'],
            'relative path' => ['/authorize'],
            'http without host' => ['https:/authorize'],
            'empty' => [''],
        ];
    }

    /**
     * @return array<string, array{string}>
     */
    public static function acceptedEndpointProvider(): array
    {
        return [
            'https' => ['https://as.example.com/authorize'],
            'http on loopback (local development)' => ['http://127.0.0.1:8080/authorize'],
            'upper-case scheme and host' => ['HTTPS://AS.EXAMPLE.COM/authorize'],
            'https with port and path' => ['https://as.example.com:8443/oauth2/v1/authorize'],
        ];
    }

    /**
     * Interactive flow (handleUnauthorized): a non-http(s) endpoint fails with
     * an OAuthException and never reaches the callback handler.
     *
     * @dataProvider rejectedEndpointProvider
     */
    public function testInteractiveFlowRejectsNonHttpAuthorizationEndpoint(string $endpoint): void
    {
        $callback = $this->makeHaltingCallback();
        $client = $this->createClient($callback, $endpoint);

        try {
            $client->handleUnauthorized(self::RESOURCE_URL, []);
            $this->fail('Expected an OAuthException for authorization_endpoint ' . var_export($endpoint, true));
        } catch (OAuthException $e) {
            $this->assertStringContainsString('authorization_endpoint', $e->getMessage());
        } catch (RuntimeException $e) {
            $this->fail('The callback handler received ' . var_export($callback->capturedAuthUrl, true));
        }

        $this->assertNull($callback->capturedAuthUrl, 'The callback handler must not see the URL');
    }

    /**
     * Web flow (initiateWebAuthorization, used by browser redirects): the same
     * endpoints are refused before an AuthorizationRequest is returned.
     *
     * @dataProvider rejectedEndpointProvider
     */
    public function testWebFlowRejectsNonHttpAuthorizationEndpoint(string $endpoint): void
    {
        $client = $this->createClient($this->makeHaltingCallback(), $endpoint);

        $this->expectException(OAuthException::class);
        $this->expectExceptionMessage('authorization_endpoint');
        $client->initiateWebAuthorization(self::RESOURCE_URL, []);
    }

    /**
     * Control: http(s) endpoints keep working in the interactive flow and the
     * URL is built exactly as before (endpoint + '?' + query).
     *
     * @dataProvider acceptedEndpointProvider
     */
    public function testInteractiveFlowAcceptsHttpAuthorizationEndpoint(string $endpoint): void
    {
        $callback = $this->makeHaltingCallback();
        $client = $this->createClient($callback, $endpoint);

        try {
            $client->handleUnauthorized(self::RESOURCE_URL, []);
            $this->fail('Expected the halting callback to abort the flow');
        } catch (RuntimeException $e) {
            $this->assertSame('HALT_BEFORE_TOKEN_REQUEST', $e->getMessage());
        }

        $this->assertNotNull($callback->capturedAuthUrl);
        $this->assertStringStartsWith($endpoint . '?response_type=code&', $callback->capturedAuthUrl);
    }

    /**
     * Control: http(s) endpoints keep working in the web flow.
     *
     * @dataProvider acceptedEndpointProvider
     */
    public function testWebFlowAcceptsHttpAuthorizationEndpoint(string $endpoint): void
    {
        $client = $this->createClient($this->makeHaltingCallback(), $endpoint);

        $request = $client->initiateWebAuthorization(self::RESOURCE_URL, []);

        $this->assertStringStartsWith($endpoint . '?response_type=code&', $request->authorizationUrl);
    }
}
