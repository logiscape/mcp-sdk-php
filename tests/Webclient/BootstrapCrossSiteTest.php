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
 */

declare(strict_types=1);

namespace Mcp\Tests\Webclient;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../webclient/lib/Bootstrap.php';

/**
 * The webclient's JSON endpoints (connect.php starts stdio commands) must
 * refuse requests a browser sends on behalf of another site, and keep
 * accepting the webclient's own pages and non-browser clients.
 */
final class BootstrapCrossSiteTest extends TestCase
{
    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function refusedRequests(): array
    {
        return [
            'cross-site no-cors text/plain POST' => [[
                'HTTP_HOST' => '127.0.0.1:8080',
                'HTTP_ORIGIN' => 'https://attacker.example',
                'HTTP_SEC_FETCH_SITE' => 'cross-site',
                'CONTENT_TYPE' => 'text/plain;charset=UTF-8',
            ]],
            'same-site but other origin' => [[
                'HTTP_HOST' => 'tools.example.com',
                'HTTP_ORIGIN' => 'https://blog.example.com',
                'HTTP_SEC_FETCH_SITE' => 'same-site',
            ]],
            'local file page (Origin null)' => [[
                'HTTP_HOST' => '127.0.0.1:8080',
                'HTTP_ORIGIN' => 'null',
                'HTTP_SEC_FETCH_SITE' => 'cross-site',
            ]],
            'no Sec-Fetch-Site, foreign Origin' => [[
                'HTTP_HOST' => '127.0.0.1:8080',
                'HTTP_ORIGIN' => 'https://attacker.example',
            ]],
            'no Sec-Fetch-Site, Origin null' => [[
                'HTTP_HOST' => '127.0.0.1:8080',
                'HTTP_ORIGIN' => 'null',
            ]],
            'no Sec-Fetch-Site, same host other port' => [[
                'HTTP_HOST' => '127.0.0.1:8080',
                'HTTP_ORIGIN' => 'http://127.0.0.1:3000',
            ]],
            'no Sec-Fetch-Site, Origin but no Host' => [[
                'HTTP_ORIGIN' => 'http://127.0.0.1:8080',
            ]],
            'no Sec-Fetch-Site, http Origin to an https web client' => [[
                'HTTPS' => 'on',
                'HTTP_HOST' => 'dev.example.com',
                'HTTP_ORIGIN' => 'http://dev.example.com',
            ]],
            'no Sec-Fetch-Site, http Origin behind a TLS proxy' => [[
                'HTTP_X_FORWARDED_PROTO' => 'https',
                'HTTP_HOST' => 'dev.example.com',
                'HTTP_ORIGIN' => 'http://dev.example.com',
            ]],
            'no Sec-Fetch-Site, https Origin to an http web client' => [[
                'HTTP_HOST' => 'dev.example.com',
                'HTTP_ORIGIN' => 'https://dev.example.com',
            ]],
            'no Sec-Fetch-Site, HTTPS=off and https Origin' => [[
                'HTTPS' => 'off',
                'HTTP_HOST' => 'dev.example.com',
                'HTTP_ORIGIN' => 'https://dev.example.com',
            ]],
        ];
    }

    /**
     * @return array<string, array{0: array<string, string>}>
     */
    public static function acceptedRequests(): array
    {
        return [
            'webclient UI, same origin' => [[
                'HTTP_HOST' => '127.0.0.1:8080',
                'HTTP_ORIGIN' => 'http://127.0.0.1:8080',
                'HTTP_SEC_FETCH_SITE' => 'same-origin',
                'CONTENT_TYPE' => 'application/json',
            ]],
            'user-initiated (Sec-Fetch-Site none)' => [[
                'HTTP_HOST' => '127.0.0.1:8080',
                'HTTP_SEC_FETCH_SITE' => 'none',
            ]],
            'curl or script, no browser headers' => [[
                'HTTP_HOST' => '127.0.0.1:8080',
                'CONTENT_TYPE' => 'application/x-www-form-urlencoded',
            ]],
            'no headers at all' => [[]],
            'older browser, Origin matches Host' => [[
                'HTTPS' => 'on',
                'HTTP_HOST' => 'dev.example.com:8443',
                'HTTP_ORIGIN' => 'https://dev.example.com:8443',
            ]],
            'older browser, case and default port differ' => [[
                'HTTPS' => 'on',
                'HTTP_HOST' => 'Dev.Example.com:443',
                'HTTP_ORIGIN' => 'https://dev.example.com',
            ]],
            'older browser, plain http web client' => [[
                'HTTP_HOST' => '127.0.0.1:8080',
                'HTTP_ORIGIN' => 'http://127.0.0.1:8080',
            ]],
            'older browser, TLS proxy sets X-Forwarded-Proto' => [[
                'HTTP_X_FORWARDED_PROTO' => 'https',
                'HTTP_HOST' => 'dev.example.com',
                'HTTP_ORIGIN' => 'https://dev.example.com',
            ]],
            'older browser, X-Forwarded-Proto lists several hops' => [[
                'HTTP_X_FORWARDED_PROTO' => 'HTTPS, http',
                'HTTP_HOST' => 'dev.example.com',
                'HTTP_ORIGIN' => 'https://dev.example.com',
            ]],
            'same-origin with a non-JSON Content-Type (unchanged)' => [[
                'HTTP_HOST' => '127.0.0.1:8080',
                'HTTP_SEC_FETCH_SITE' => 'same-origin',
                'CONTENT_TYPE' => 'text/plain',
            ]],
        ];
    }

    /**
     * @dataProvider refusedRequests
     * @param array<string, string> $server
     */
    public function testCrossSiteBrowserRequestIsRefused(array $server): void
    {
        $this->assertNotNull(\Bootstrap::crossSiteRefusal($server));
    }

    /**
     * @dataProvider acceptedRequests
     * @param array<string, string> $server
     */
    public function testOwnPagesAndNonBrowserClientsAreAccepted(array $server): void
    {
        $this->assertNull(\Bootstrap::crossSiteRefusal($server));
    }
}