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
 * Filename: Types/ExtensionRequest.php
 */

declare(strict_types=1);

namespace Mcp\Types;

/**
 * A request for a method the SDK has no typed request class for, such as
 * a method an extension adds (the Skills extension's `skills/list`).
 *
 * The server builds one only when a handler is registered for the method
 * ({@see \Mcp\Server\Server::registerHandler()}); a method without a
 * handler is still answered with -32601 Method not found. The handler
 * receives the {@see RequestParams}: `_meta` as a typed {@see Meta}, every
 * other field as an extra field (`$params->uri`, `$params->cursor`).
 */
final class ExtensionRequest extends Request
{
    /**
     * Build the request from the decoded wire params.
     *
     * @param array<string, mixed> $params
     */
    public static function fromWireParams(string $method, array $params): self
    {
        $requestParams = new RequestParams();
        foreach ($params as $key => $value) {
            if ($key === '_meta') {
                // A non-object _meta is malformed; leave it out rather than
                // fail, as NotificationParams::applyWireFields() does.
                if (is_array($value)) {
                    $meta = new Meta();
                    foreach ($value as $metaKey => $metaValue) {
                        $meta->$metaKey = $metaValue;
                    }
                    $requestParams->_meta = $meta;
                }
                continue;
            }
            $requestParams->{(string) $key} = $value;
        }

        return new self($method, $requestParams);
    }
}
