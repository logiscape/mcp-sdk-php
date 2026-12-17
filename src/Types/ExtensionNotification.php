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
 * Filename: Types/ExtensionNotification.php
 */

declare(strict_types=1);

namespace Mcp\Types;

/**
 * A notification for a method the SDK has no typed notification class for,
 * such as one an extension adds.
 *
 * The server builds one only when a notification handler is registered for
 * the method ({@see \Mcp\Server\Server::registerNotificationHandler()});
 * any other unknown notification is dropped. The handler receives the
 * {@see NotificationParams}: `_meta` as a typed {@see Meta}, every other
 * field as an extra field.
 */
final class ExtensionNotification extends Notification
{
    /**
     * Build the notification from the decoded wire params.
     *
     * @param array<string, mixed> $params
     */
    public static function fromWireParams(string $method, array $params): self
    {
        $notificationParams = null;
        if ($params !== []) {
            $notificationParams = new NotificationParams();
            $notificationParams->applyWireFields($params);
        }

        return new self($method, $notificationParams);
    }
}
