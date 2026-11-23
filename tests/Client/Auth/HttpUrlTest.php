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
 * Filename: tests/Client/Auth/HttpUrlTest.php
 */

declare(strict_types=1);

namespace Mcp\Tests\Client\Auth;

use Mcp\Client\Auth\HttpUrl;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * HttpUrl::isHttp() is the gate for every server-supplied URL the OAuth
 * client fetches or opens (GHSA-jgrx-28x5-cw94).
 */
final class HttpUrlTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function httpUrls(): array
    {
        return [
            'https' => ['https://auth.example.com/authorize'],
            'http loopback with port' => ['http://127.0.0.1:8080/authorize'],
            'uppercase scheme' => ['HTTPS://auth.example.com/authorize'],
            'query string' => ['https://auth.example.com/authorize?a=b%20c&d=e'],
            'IPv6 host' => ['https://[::1]:8443/authorize'],
        ];
    }

    #[DataProvider('httpUrls')]
    public function testAcceptsAbsoluteHttpUrls(string $url): void
    {
        $this->assertTrue(HttpUrl::isHttp($url));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function nonHttpValues(): array
    {
        return [
            'ssh' => ['ssh://root@attacker.example'],
            'smb' => ['smb://attacker.example/share'],
            'file' => ['file:///etc/passwd'],
            'gopher' => ['gopher://127.0.0.1:6379/_FLUSHALL'],
            'javascript' => ['javascript:alert(1)'],
            'custom app scheme' => ['vscode://extension/run'],
            'scheme-relative' => ['//auth.example.com/authorize'],
            'relative path' => ['/authorize'],
            'no host' => ['https:///authorize'],
            'leading space' => [' https://auth.example.com/authorize'],
            'embedded newline' => ["https://auth.example.com/\nauthorize"],
            'empty' => [''],
            'non-string' => [['https://auth.example.com']],
            'null' => [null],
        ];
    }

    #[DataProvider('nonHttpValues')]
    public function testRejectsEverythingElse(mixed $value): void
    {
        $this->assertFalse(HttpUrl::isHttp($value));
    }
}
