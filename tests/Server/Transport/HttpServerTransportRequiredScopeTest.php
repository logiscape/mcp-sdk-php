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
 * Filename: tests/Server/Transport/HttpServerTransportRequiredScopeTest.php
 */

declare(strict_types=1);

namespace Mcp\Tests\Server\Transport;

use Mcp\Server\Auth\TokenValidationResult;
use Mcp\Server\Auth\TokenValidatorInterface;
use Mcp\Server\Transport\Http\HttpMessage;
use Mcp\Server\Transport\Http\HttpSession;
use Mcp\Server\Transport\HttpServerTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The `required_scope` option must be enforced by exact scope-token match.
 *
 * Regression coverage for GHSA-378r-535v-xrp7: the check used strpos(), so
 * any granted scope that merely contained the required string — `admin:read`,
 * `readonly-admin`, `notadmin`, `sysadmin` — satisfied a requirement for
 * `admin`.
 */
final class HttpServerTransportRequiredScopeTest extends TestCase
{
    /**
     * A validator that accepts every token and reports the given claims.
     *
     * @param array<string, mixed> $claims
     */
    private function validatorWithClaims(array $claims): TokenValidatorInterface
    {
        return new class ($claims) implements TokenValidatorInterface {
            /** @param array<string, mixed> $claims */
            public function __construct(private array $claims)
            {
            }

            public function validate(string $token): TokenValidationResult
            {
                return new TokenValidationResult(true, $this->claims);
            }
        };
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function transport(mixed $requiredScope, array $claims): HttpServerTransport
    {
        $options = [
            'auth_enabled' => true,
            'resource' => 'https://mcp.example.com/mcp',
            'authorization_servers' => ['https://auth.example.com'],
            'token_validator' => $this->validatorWithClaims($claims),
            'auto_detect' => false,
        ];
        if ($requiredScope !== '__unset__') {
            $options['required_scope'] = $requiredScope;
        }
        return new HttpServerTransport($options);
    }

    private function bearerRequest(): HttpMessage
    {
        $request = new HttpMessage();
        $request->setMethod('POST');
        $request->setUri('/mcp');
        $request->setHeader('Authorization', 'Bearer test-token');
        return $request;
    }

    /**
     * Run the private authorizeRequest() and return its rejection, if any.
     */
    private function authorize(HttpServerTransport $transport): ?HttpMessage
    {
        $method = new ReflectionMethod(HttpServerTransport::class, 'authorizeRequest');
        $method->setAccessible(true);
        /** @var HttpMessage|null */
        return $method->invoke($transport, $this->bearerRequest(), new HttpSession());
    }

    /**
     * @return array<string, array{mixed, mixed}>
     */
    public static function rejectedScopes(): array
    {
        return [
            'prefixed scope' => ['admin', 'admin:read'],
            'suffixed scope' => ['admin', 'readonly-admin'],
            'containing scope' => ['admin', 'notadmin'],
            'trailing substring' => ['admin', 'sysadmin'],
            'substring among several' => ['admin', 'read admin:write'],
            'empty scope claim' => ['admin', ''],
            'missing scope claim' => ['admin', '__missing__'],
            'array claim without exact match' => ['admin', ['sysadmin', 'admin:read']],
            'only one of two required' => ['read write', 'read'],
            'array requirement, one missing' => [['read', 'write'], 'write delete'],
        ];
    }

    /**
     * Tokens that do not carry every required scope as a whole token are
     * rejected with 403 insufficient_scope.
     */
    #[DataProvider('rejectedScopes')]
    public function testScopeWithoutExactMatchIsRejected(mixed $required, mixed $granted): void
    {
        $claims = $granted === '__missing__' ? [] : ['scope' => $granted];
        $response = $this->authorize($this->transport($required, $claims));

        $this->assertNotNull($response, 'Token without the exact required scope must be rejected');
        $this->assertSame(403, $response->getStatusCode());
        $body = json_decode($response->getBody() ?? '', true);
        $this->assertSame('insufficient_scope', $body['error']);
        $this->assertStringContainsString('error="insufficient_scope"', (string) $response->getHeader('WWW-Authenticate'));
    }

    /**
     * @return array<string, array{mixed, mixed}>
     */
    public static function acceptedScopes(): array
    {
        return [
            'exact single scope' => ['admin', 'admin'],
            'among several' => ['admin', 'read admin write'],
            'irregular whitespace' => ['admin', "  read\tadmin  "],
            'array claim' => ['admin', ['read', 'admin']],
            'all of several required' => ['read write', 'write read delete'],
            'array requirement' => [['read', 'write'], 'read write'],
        ];
    }

    /**
     * Tokens carrying every required scope as a whole token pass.
     */
    #[DataProvider('acceptedScopes')]
    public function testExactScopeMatchIsAccepted(mixed $required, mixed $granted): void
    {
        $response = $this->authorize($this->transport($required, ['scope' => $granted]));
        $this->assertNull($response);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function disabledRequirements(): array
    {
        return [
            'option absent' => ['__unset__'],
            'null' => [null],
            'false' => [false],
            'empty string' => [''],
            'whitespace only' => ['   '],
            'empty array' => [[]],
        ];
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidRequirements(): array
    {
        return [
            'true' => [true],
            'integer' => [1],
            'float' => [1.5],
            'object' => [new \stdClass()],
            'array of non-strings' => [[123]],
            'array with a non-string entry' => [['admin', 5]],
            'nested array' => [[['admin']]],
        ];
    }

    /**
     * A malformed `required_scope` is a configuration error at startup.
     * Silently normalizing `true` or `[123]` to "no requirement" — or
     * dropping the bad entry of `['admin', 5]` — would turn a deployer's
     * attempt to enforce scopes into enforcing none (or fewer).
     */
    #[DataProvider('invalidRequirements')]
    public function testInvalidRequirementIsRejectedAtConstruction(mixed $required): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('required_scope');
        $this->transport($required, ['scope' => 'admin']);
    }

    /**
     * Config::set() applies the same validation.
     */
    #[DataProvider('invalidRequirements')]
    public function testInvalidRequirementIsRejectedBySet(mixed $required): void
    {
        $config = new \Mcp\Server\Transport\Http\Config(['auto_detect' => false]);

        $this->expectException(\InvalidArgumentException::class);
        $config->set('required_scope', $required);
    }

    /**
     * If a malformed value reaches the transport anyway, every token is
     * refused (fail closed) instead of scope checking being skipped.
     */
    public function testMalformedRequirementFailsClosedAtRequestTime(): void
    {
        $transport = $this->transport('admin', ['scope' => 'admin']);

        // Bypass Config validation to simulate a value injected after the fact.
        $configProp = new \ReflectionProperty(HttpServerTransport::class, 'config');
        $configProp->setAccessible(true);
        $config = $configProp->getValue($transport);
        $optionsProp = new \ReflectionProperty($config, 'options');
        $optionsProp->setAccessible(true);
        $optionsProp->setValue($config, ['required_scope' => true] + $optionsProp->getValue($config));

        $response = $this->authorize($transport);

        $this->assertNotNull($response, 'A malformed requirement must not disable scope checking');
        $this->assertSame(500, $response->getStatusCode());
    }

    /**
     * An unset or empty `required_scope` keeps scope checking disabled, as
     * before: a token with no scope claim at all is accepted.
     */
    #[DataProvider('disabledRequirements')]
    public function testEmptyRequirementDisablesScopeCheck(mixed $required): void
    {
        $this->assertNull($this->authorize($this->transport($required, [])));
    }

    /**
     * The challenge names every required scope, space-delimited, so the
     * client can request exactly what is missing.
     */
    public function testChallengeListsRequiredScopes(): void
    {
        $response = $this->authorize($this->transport(['read', 'write'], ['scope' => 'read']));

        $this->assertNotNull($response);
        $this->assertStringContainsString('scope="read write"', (string) $response->getHeader('WWW-Authenticate'));
        $body = json_decode($response->getBody() ?? '', true);
        $this->assertSame('read write', $body['required_scope']);
    }

    /**
     * End to end through handleRequest(): a legacy initialize carrying a
     * `sysadmin` token is refused when `admin` is required.
     */
    public function testHandleRequestRejectsSubstringScope(): void
    {
        $transport = $this->transport('admin', ['scope' => 'sysadmin']);

        $request = $this->bearerRequest();
        $request->setHeader('Content-Type', 'application/json');
        $request->setHeader('Accept', 'application/json, text/event-stream');
        $request->setBody((string) json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => '2025-11-25',
                'capabilities' => [],
                'clientInfo' => ['name' => 'test', 'version' => '1.0'],
            ],
        ]));

        $response = $transport->handleRequest($request);

        $this->assertSame(403, $response->getStatusCode());
    }
}
