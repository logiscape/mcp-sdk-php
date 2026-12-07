<?php

/**
 * Model Context Protocol SDK for PHP
 *
 * (c) 2026 Logiscape LLC <https://logiscape.com>
 *
 * Developed by:
 * - Josh Abbott
 * - Claude Opus 5.5 (Anthropic AI model)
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
 * Filename: Client/Auth/HttpUrl.php
 */

declare(strict_types=1);

namespace Mcp\Client\Auth;

/**
 * Scheme checks for URLs the OAuth client receives from remote parties.
 *
 * Authorization-server metadata, protected-resource metadata and
 * WWW-Authenticate challenges are controlled by the server being connected
 * to. Their URLs are handed to cURL and — for the authorization endpoint —
 * to the operating system's URL opener, both of which act on any scheme
 * they understand (`file:`, `gopher:`, `ssh:`, `smb:`, custom application
 * handlers). Only absolute `http`/`https` URLs are ever legitimate there.
 *
 * @internal
 */
final class HttpUrl
{
    /** cURL protocol mask restricting a handle (and its redirects) to HTTP(S). */
    public const CURL_PROTOCOLS = CURLPROTO_HTTP | CURLPROTO_HTTPS;

    /**
     * Whether $url is an absolute http:// or https:// URL with a host.
     */
    public static function isHttp(mixed $url): bool
    {
        if (!is_string($url) || $url === '') {
            return false;
        }

        // Control characters and whitespace have no place in an endpoint
        // URL and can confuse downstream parsers and shell quoting.
        if (preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            return false;
        }

        $parts = parse_url($url);
        if ($parts === false) {
            return false;
        }

        $scheme = strtolower($parts['scheme'] ?? '');
        if ($scheme !== 'http' && $scheme !== 'https') {
            return false;
        }

        return isset($parts['host']) && $parts['host'] !== '';
    }
}
