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
 * Filename: tests/Client/Auth/OAuthClientLegacyIssuerBindingTest.php
 */

declare(strict_types=1);

namespace Mcp\Tests\Client\Auth;

use Mcp\Client\Auth\Callback\HeadlessCallbackHandler;
use Mcp\Client\Auth\Discovery\AuthorizationServerMetadata;
use Mcp\Client\Auth\Discovery\MetadataDiscovery;
use Mcp\Client\Auth\OAuthClient;
use Mcp\Client\Auth\OAuthConfiguration;
use Mcp\Client\Auth\OAuthException;
use Mcp\Client\Auth\Registration\ClientCredentials;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The 2025-03-26 fallback reads metadata from the MCP server's own origin, so
 * its `issuer` is only a claim. Pre-registered credentials must not follow it
 * to endpoints the claimed issuer never published.
 */
final class OAuthClientLegacyIssuerBindingTest extends TestCase
{
    private const RESOURCE_URL = 'https://mcp.example.com/mcp';
    private const SERVER_ORIGIN = 'https://mcp.example.com';
    private const BOUND_ISSUER = 'https://auth.example.net';

    public function testClaimedIssuerIsResolvedAtTheIssuerItself(): void
    {
        [$client, $discovery] = $this->createClient(self::BOUND_ISSUER);
        $discovery->method('discoverAuthorizationServerMetadataWithoutIssuerMatch')
            ->willReturn($this->makeMetadata(self::BOUND_ISSUER, self::SERVER_ORIGIN));
        $discovery->expects($this->once())
            ->method('discoverAuthorizationServerMetadata')
            ->with(self::BOUND_ISSUER)
            ->willReturn($this->makeMetadata(self::BOUND_ISSUER, self::BOUND_ISSUER));

        $request = $client->initiateWebAuthorization(self::RESOURCE_URL);

        $this->assertSame(self::BOUND_ISSUER . '/token', $request->tokenEndpoint);
        $this->assertStringStartsWith(self::BOUND_ISSUER . '/authorize?', $request->authorizationUrl);
    }

    public function testClaimedIssuerThatCannotBeConfirmedIsRefused(): void
    {
        [$client, $discovery] = $this->createClient(self::BOUND_ISSUER);
        $discovery->method('discoverAuthorizationServerMetadataWithoutIssuerMatch')
            ->willReturn($this->makeMetadata(self::BOUND_ISSUER, self::SERVER_ORIGIN));
        $discovery->method('discoverAuthorizationServerMetadata')
            ->willThrowException(OAuthException::discoveryFailed(self::BOUND_ISSUER, 'Not found'));

        $this->expectException(OAuthException::class);
        $client->initiateWebAuthorization(self::RESOURCE_URL);
    }

    public function testIssuerOnTheServersOwnOriginKeepsWorking(): void
    {
        $issuer = self::SERVER_ORIGIN . '/oauth';
        [$client, $discovery] = $this->createClient($issuer);
        $discovery->method('discoverAuthorizationServerMetadataWithoutIssuerMatch')
            ->willReturn($this->makeMetadata($issuer, $issuer));
        $discovery->expects($this->never())->method('discoverAuthorizationServerMetadata');

        $request = $client->initiateWebAuthorization(self::RESOURCE_URL);

        $this->assertSame($issuer . '/token', $request->tokenEndpoint);
    }

    public function testClientWithoutPreRegisteredCredentialsKeepsWorking(): void
    {
        [$client, $discovery] = $this->createClient(null);
        $discovery->method('discoverAuthorizationServerMetadataWithoutIssuerMatch')
            ->willReturn($this->makeMetadata(self::BOUND_ISSUER, self::SERVER_ORIGIN));
        $discovery->expects($this->never())->method('discoverAuthorizationServerMetadata');

        $request = $client->initiateWebAuthorization(self::RESOURCE_URL);

        $this->assertSame(self::SERVER_ORIGIN . '/token', $request->tokenEndpoint);
    }

    /**
     * A client whose resource metadata discovery fails, so the legacy fallback
     * applies. Without a bound issuer it identifies itself with a CIMD URL.
     *
     * @return array{OAuthClient, MetadataDiscovery&MockObject}
     */
    private function createClient(?string $boundIssuer): array
    {
        $client = new OAuthClient(new OAuthConfiguration(
            clientCredentials: $boundIssuer === null
                ? null
                : new ClientCredentials('client-id', 'client-secret', issuer: $boundIssuer),
            authCallback: new HeadlessCallbackHandler(),
            cimdUrl: 'https://client.example.org/client.json',
            enableLegacyOAuthFallback: true,
        ));
        $discovery = $this->createMock(MetadataDiscovery::class);
        $discovery->method('discoverResourceMetadata')
            ->willThrowException(OAuthException::discoveryFailed('prm', 'Not found'));
        (new ReflectionProperty(OAuthClient::class, 'discovery'))->setValue($client, $discovery);

        return [$client, $discovery];
    }

    private function makeMetadata(string $issuer, string $endpointBase): AuthorizationServerMetadata
    {
        return new AuthorizationServerMetadata(
            issuer: $issuer,
            authorizationEndpoint: $endpointBase . '/authorize',
            tokenEndpoint: $endpointBase . '/token',
            codeChallengeMethodsSupported: ['S256'],
            clientIdMetadataDocumentSupported: true,
        );
    }
}
