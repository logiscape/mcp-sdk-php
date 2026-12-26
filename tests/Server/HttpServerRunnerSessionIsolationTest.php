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
 * Filename: tests/Server/HttpServerRunnerSessionIsolationTest.php
 */

declare(strict_types=1);

namespace Mcp\Tests\Server;

use Mcp\Server\Elicitation\ElicitationContext;
use Mcp\Server\HttpServerRunner;
use Mcp\Server\McpServer;
use Mcp\Server\NotificationOptions;
use Mcp\Server\Transport\Http\BufferedIo;
use Mcp\Server\Transport\Http\HttpMessage;
use Mcp\Server\Transport\Http\InMemorySessionStore;
use PHPUnit\Framework\TestCase;

/**
 * One runner serving several legacy clients, as under FrankenPHP, RoadRunner
 * or Swoole: a new client must not inherit the previous client's MCP session.
 */
final class HttpServerRunnerSessionIsolationTest extends TestCase
{
    /** @var list<string> Orders the tool confirmed */
    private array $confirmed = [];

    private HttpServerRunner $runner;

    protected function setUp(): void
    {
        $mcp = new McpServer('isolation-test');
        $mcp->tool('confirm-order', 'Asks before it finishes', function (string $order, ElicitationContext $elicit): string {
            $answer = $elicit->form('Confirm?', [
                'type' => 'object',
                'properties' => ['ok' => ['type' => 'boolean']],
            ]);
            if ($answer === null || $answer->action !== 'accept') {
                return 'not confirmed';
            }
            $this->confirmed[] = $order;
            return "confirmed {$order}";
        });
        $server = $mcp->getServer();
        $this->runner = new HttpServerRunner(
            $server,
            $server->createInitializationOptions(new NotificationOptions()),
            [],
            null,
            new InMemorySessionStore(),
            new BufferedIo()
        );
    }

    public function testNewClientCannotAnswerThePreviousClientsElicitation(): void
    {
        $clientA = $this->initialize('client-a');
        $elicitationId = $this->startToolCall($clientA);

        $clientB = $this->initialize('client-b');
        $this->assertNotSame($clientA, $clientB);
        $this->assertSame([], $this->runner->getServerSession()?->getPendingElicitations());

        $response = $this->accept($clientB, $elicitationId);

        $this->assertStringNotContainsString('order-of-a', (string) $response->getBody());
        $this->assertSame([], $this->confirmed);
    }

    public function testClientCanStillAnswerItsOwnElicitationAfterAnotherClientConnects(): void
    {
        $clientA = $this->initialize('client-a');
        $elicitationId = $this->startToolCall($clientA);
        $this->initialize('client-b');

        $response = $this->accept($clientA, $elicitationId);

        $this->assertStringContainsString('confirmed order-of-a', (string) $response->getBody());
        $this->assertSame(['order-of-a'], $this->confirmed);
    }

    private function initialize(string $name): string
    {
        $response = $this->post(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => '2025-11-25',
            'capabilities' => ['elicitation' => ['form' => new \stdClass()]],
            'clientInfo' => ['name' => $name, 'version' => '1.0.0'],
        ]]);
        $this->assertSame(200, $response->getStatusCode());
        $sessionId = $response->getHeader('Mcp-Session-Id');
        $this->assertNotNull($sessionId);
        $this->post(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], $sessionId);
        return $sessionId;
    }

    /** Starts the tool and returns the id of the elicitation it waits on. */
    private function startToolCall(string $sessionId): int
    {
        $response = $this->post(['jsonrpc' => '2.0', 'id' => 7, 'method' => 'tools/call', 'params' => [
            'name' => 'confirm-order',
            'arguments' => ['order' => 'order-of-a'],
        ]], $sessionId);
        $message = json_decode((string) $response->getBody(), true);
        $this->assertSame('elicitation/create', $message['method'] ?? null);
        return $message['id'];
    }

    private function accept(string $sessionId, int $elicitationId): HttpMessage
    {
        return $this->post(['jsonrpc' => '2.0', 'id' => $elicitationId, 'result' => [
            'action' => 'accept',
            'content' => ['ok' => true],
        ]], $sessionId);
    }

    /** @param array<string, mixed> $message */
    private function post(array $message, ?string $sessionId = null): HttpMessage
    {
        $request = new HttpMessage((string) json_encode($message));
        $request->setMethod('POST');
        $request->setHeader('Content-Type', 'application/json');
        $request->setHeader('Accept', 'application/json, text/event-stream');
        if ($sessionId !== null) {
            $request->setHeader('Mcp-Session-Id', $sessionId);
            $request->setHeader('MCP-Protocol-Version', '2025-11-25');
        }
        return $this->runner->handleRequest($request);
    }
}
