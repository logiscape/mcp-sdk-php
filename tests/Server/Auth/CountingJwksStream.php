<?php

/**
 * Model Context Protocol SDK for PHP
 *
 * (c) 2025 Logiscape LLC <https://logiscape.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 *
 * @package    logiscape/mcp-sdk-php
 * @copyright  Logiscape LLC
 * @license    MIT License
 * @link       https://github.com/logiscape/mcp-sdk-php
 *
 * Filename: Tests/Server/Auth/CountingJwksStream.php
 */

declare(strict_types=1);

namespace Mcp\Tests\Server\Auth;

/**
 * Stream wrapper that stands in for a JWKS endpoint in tests: it serves
 * a fixed body, counts every fetch, and fails once $maxOpens is reached so
 * a fetch loop cannot hang the test run.
 */
final class CountingJwksStream
{
    public const SCHEME = 'mcpjwkstest';

    public static string $body = '';
    public static int $opens = 0;
    public static int $maxOpens = 20;

    /** @var resource|null */
    public $context;

    private int $position = 0;

    public static function register(string $body): void
    {
        if (in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_unregister(self::SCHEME);
        }
        stream_wrapper_register(self::SCHEME, self::class);
        self::$body = $body;
        self::$opens = 0;
    }

    public static function unregister(): void
    {
        if (in_array(self::SCHEME, stream_get_wrappers(), true)) {
            stream_wrapper_unregister(self::SCHEME);
        }
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        self::$opens++;
        return self::$opens <= self::$maxOpens;
    }

    public function stream_read(int $count): string
    {
        $chunk = substr(self::$body, $this->position, $count);
        $this->position += strlen($chunk);
        return $chunk;
    }

    public function stream_eof(): bool
    {
        return $this->position >= strlen(self::$body);
    }

    /**
     * @return array<int|string, int>
     */
    public function stream_stat(): array
    {
        return [];
    }
}
