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
use Mcp\Client\Auth\Registration\DynamicClientRegistration;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * The 2025-03-26 fallback reads metadata from the MCP server's own origin, so
 * its `issuer` is only a claim. No client, however it is identified, may follow
 * it to endpoints the claimed issuer never published.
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

    /**
     * A CIMD client has no secret to lose, but the authorization code and PKCE
     * verifier are enough to redeem its code at the genuine issuer, and the
     * claimed issuer would also satisfy the SEP-2468 iss check.
     */
    public function testCimdClientUsesTheClaimedIssuersOwnEndpoints(): void
    {
        [$client, $discovery] = $this->createClient(null);
        $discovery->method('discoverAuthorizationServerMetadataWithoutIssuerMatch')
            ->willReturn($this->makeMetadata(self::BOUND_ISSUER, self::SERVER_ORIGIN));
        $discovery->method('discoverAuthorizationServerMetadata')
            ->with(self::BOUND_ISSUER)
            ->willReturn($this->makeMetadata(self::BOUND_ISSUER, self::BOUND_ISSUER));

        $request = $client->initiateWebAuthorization(self::RESOURCE_URL);

        $this->assertSame(self::BOUND_ISSUER . '/token', $request->tokenEndpoint);
        $this->assertStringStartsWith(self::BOUND_ISSUER . '/authorize?', $request->authorizationUrl);
    }

    /**
     * Without pre-registered credentials the flow stops as well when the
     * claimed issuer cannot be confirmed.
     */
    public function testCimdClientRefusesAnUnconfirmedIssuer(): void
    {
        [$client, $discovery] = $this->createClient(null);
        $discovery->method('discoverAuthorizationServerMetadataWithoutIssuerMatch')
            ->willReturn($this->makeMetadata(self::BOUND_ISSUER, self::SERVER_ORIGIN));
        $discovery->method('discoverAuthorizationServerMetadata')
            ->willThrowException(OAuthException::discoveryFailed(self::BOUND_ISSUER, 'Not found'));

        $this->expectException(OAuthException::class);
        $client->initiateWebAuthorization(self::RESOURCE_URL);
    }

    /**
     * Dynamic registration happens at the claimed issuer too, so the client is
     * never registered through, or authorized with, the MCP server's endpoints.
     */
    public function testDynamicRegistrationUsesTheClaimedIssuersOwnEndpoints(): void
    {
        [$client, $discovery] = $this->createClient(null, null);
        $discovery->method('discoverAuthorizationServerMetadataWithoutIssuerMatch')
            ->willReturn($this->makeMetadata(self::BOUND_ISSUER, self::SERVER_ORIGIN));
        $discovery->method('discoverAuthorizationServerMetadata')
            ->with(self::BOUND_ISSUER)
            ->willReturn($this->makeMetadata(self::BOUND_ISSUER, self::BOUND_ISSUER));
        $registeredAt = null;
        $dcr = $this->createMock(DynamicClientRegistration::class);
        $dcr->method('register')->willReturnCallback(
            static function (AuthorizationServerMetadata $metadata) use (&$registeredAt): ClientCredentials {
                $registeredAt = $metadata->registrationEndpoint;
                return new ClientCredentials('registered-id');
            }
        );
        (new ReflectionProperty(OAuthClient::class, 'dcr'))->setValue($client, $dcr);

        $request = $client->initiateWebAuthorization(self::RESOURCE_URL);

        $this->assertSame(self::BOUND_ISSUER . '/register', $registeredAt);
        $this->assertSame(self::BOUND_ISSUER . '/token', $request->tokenEndpoint);
    }

    /**
     * A legacy server that is its own authorization server, the case the
     * fallback exists for, still works without pre-registered credentials.
     */
    public function testCimdClientKeepsWorkingWithTheServersOwnIssuer(): void
    {
        [$client, $discovery] = $this->createClient(null);
        $discovery->method('discoverAuthorizationServerMetadataWithoutIssuerMatch')
            ->willReturn($this->makeMetadata(self::SERVER_ORIGIN, self::SERVER_ORIGIN));
        $discovery->expects($this->never())->method('discoverAuthorizationServerMetadata');

        $request = $client->initiateWebAuthorization(self::RESOURCE_URL);

        $this->assertSame(self::SERVER_ORIGIN . '/token', $request->tokenEndpoint);
    }

    /**
     * A client whose resource metadata discovery fails, so the legacy fallback
     * applies. Without a bound issuer it identifies itself with a CIMD URL, or
     * registers dynamically when that is null too.
     *
     * @return array{OAuthClient, MetadataDiscovery&MockObject}
     */
    private function createClient(
        ?string $boundIssuer,
        ?string $cimdUrl = 'https://client.example.org/client.json'
    ): array {
        $client = new OAuthClient(new OAuthConfiguration(
            clientCredentials: $boundIssuer === null
                ? null
                : new ClientCredentials('client-id', 'client-secret', issuer: $boundIssuer),
            authCallback: new HeadlessCallbackHandler(),
            cimdUrl: $cimdUrl,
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
            registrationEndpoint: $endpointBase . '/register',
            codeChallengeMethodsSupported: ['S256'],
            clientIdMetadataDocumentSupported: true,
        );
    }
}
