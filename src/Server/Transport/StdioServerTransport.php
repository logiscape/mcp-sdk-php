<?php

/**
 * Model Context Protocol SDK for PHP
 *
 * (c) 2024 Logiscape LLC <https://logiscape.com>
 *
 * Based on the Python SDK for the Model Context Protocol
 * https://github.com/modelcontextprotocol/python-sdk
 *
 * PHP conversion developed by:
 * - Josh Abbott
 * - Claude 3.5 Sonnet (Anthropic AI model)
 * - ChatGPT o1 pro mode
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
 * Filename: Server/Transport/StdioServerTransport.php
 */

declare(strict_types=1);

namespace Mcp\Server\Transport;

use Mcp\Types\JsonRpcMessage;
use Mcp\Types\RequestId;
use Mcp\Shared\McpError;
use Mcp\Shared\ErrorData as TypesErrorData;
use Mcp\Types\JsonRpcErrorObject;
use Mcp\Types\JSONRPCRequest;
use Mcp\Types\JSONRPCNotification;
use Mcp\Types\JSONRPCResponse;
use Mcp\Types\JSONRPCError;
use Mcp\Types\RequestParams;
use Mcp\Types\NotificationParams;
use RuntimeException;
use InvalidArgumentException;

/**
 * Class StdioServerTransport
 *
 * STDIO-based transport implementation for MCP servers.
 * Handles reading from STDIN and writing to STDOUT using JSON-RPC 2.0 protocol.
 */
class StdioServerTransport implements Transport {
    /** @var resource */
    private $stdin;
    /** @var resource */
    private $stdout;
    /** @var array<string> */
    private array $writeBuffer = [];
    /** Start of a message whose newline has not arrived yet */
    private string $partialLine = '';
    /** @var bool */
    private bool $isStarted = false;

    /**
     * StdioServerTransport constructor.
     *
     * @param resource|null $stdin  Input stream (defaults to STDIN)
     * @param resource|null $stdout Output stream (defaults to STDOUT)
     *
     * @throws InvalidArgumentException If provided streams are not valid resources.
     */
    public function __construct(
        $stdin = null,
        $stdout = null
    ) {
        if ($stdin !== null && !is_resource($stdin)) {
            throw new InvalidArgumentException('stdin must be a valid resource.');
        }
        if ($stdout !== null && !is_resource($stdout)) {
            throw new InvalidArgumentException('stdout must be a valid resource.');
        }

        $this->stdin = $stdin ?? \STDIN;
        $this->stdout = $stdout ?? \STDOUT;
    }

    /**
     * Starts the transport by setting streams to non-blocking mode if applicable.
     *
     * @throws RuntimeException If the transport is already started or if setting non-blocking mode fails.
     */
    public function start(): void {
        if ($this->isStarted) {
            throw new RuntimeException('Transport already started');
        }

        // Determine the operating system
        $os = PHP_OS_FAMILY;

        // Set streams to non-blocking mode if not on Windows
        if ($os !== 'Windows') {
            if (!stream_set_blocking($this->stdin, false)) {
                throw new RuntimeException('Failed to set stdin to non-blocking mode');
            }
            if (!stream_set_blocking($this->stdout, false)) {
                throw new RuntimeException('Failed to set stdout to non-blocking mode');
            }
        }

        $this->isStarted = true;
    }

    /**
     * Stops the transport and flushes any remaining messages in the buffer.
     */
    public function stop(): void {
        if (!$this->isStarted) {
            return;
        }

        $this->flush();
        $this->isStarted = false;
    }

    /**
     * Checks if there is data available to read from STDIN.
     *
     * @return bool True if data is available, false otherwise.
     */
    public function hasDataAvailable(): bool {
        $read = [$this->stdin];
        $write = $except = [];
        // Timeout of 0 for non-blocking check
        return stream_select($read, $write, $except, 0) > 0;
    }

    /**
     * Reads the next JSON-RPC message from STDIN.
     * Now supports detection of a top-level JSON array (batch).
     *
     * @return JsonRpcMessage|null
     *   Returns a JsonRpcMessage if successfully parsed,
     *   or null if no data is available yet. A line that is not a valid
     *   JSON-RPC message also gives null: it is answered with a JSON-RPC
     *   error on stdout, unless it is shaped like a response or a
     *   notification, which JSON-RPC never answers.
     * @throws RuntimeException if transport not started
     * @throws TransportClosedException if stdin has reached EOF (the client
     *         closed the stream to initiate shutdown per the MCP lifecycle)
     */
    public function readMessage(): ?JsonRpcMessage {
        if (!$this->isStarted) {
            throw new RuntimeException('Transport not started');
        }

        $line = fgets($this->stdin);
        if ($line === false) {
            // fgets() returns false both when a non-blocking stream has no
            // data yet and at EOF; only feof() tells them apart. EOF means
            // the client closed our stdin — the spec's stdio shutdown
            // signal — so no message can ever arrive again.
            if (!feof($this->stdin)) {
                // No data to read yet
                return null;
            }
            if ($this->partialLine === '') {
                throw new TransportClosedException(
                    'stdin closed (EOF) — client disconnected'
                );
            }
            // The last message ended without a newline
            $line = '';
        } elseif (!str_ends_with($line, "\n") && !feof($this->stdin)) {
            // On a non-blocking stream fgets() returns whatever has arrived,
            // so a message larger than the pipe buffer comes in several parts
            $this->partialLine .= $line;
            return null;
        }

        $line = $this->partialLine . $line;
        $this->partialLine = '';

        if (trim($line) === '') {
            return null;
        }

        try {
            return $this->parseLine($line);
        } catch (McpError $e) {
            // Answer the malformed line and go on with the next one: thrown from
            // here, the error left the session loop and ended the server process
            $this->writeErrorResponse($e, $line);
            return null;
        }
    }

    /**
     * Decodes one line of STDIN into a JSON-RPC message.
     *
     * @throws McpError on JSON parsing or validation error
     */
    private function parseLine(string $line): JsonRpcMessage {
        // Decode JSON with strict error handling
        try {
            $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            // JSON parse error
            throw new McpError(
                new TypesErrorData(
                    code: -32700,
                    message: 'Parse error: ' . $e->getMessage()
                )
            );
        }

        if (!is_array($decoded)) {
            throw new McpError(
                new TypesErrorData(
                    code: -32600,
                    message: 'Invalid Request: expected a JSON object'
                )
            );
        }

        // Parse as a single message
        return $this->instantiateSingleMessage($decoded);
    }

    /**
     * Writes the JSON-RPC error for a line that could not be read as a message.
     * The id is only echoed for a request; otherwise it is null, as JSON-RPC
     * requires when the id cannot be determined.
     *
     * A line shaped like a response (no method, with result or error) or a
     * notification (a string method and no id) is dropped without an answer:
     * JSON-RPC never answers either, and answering an error response could
     * start an endless exchange with a peer that does the same.
     */
    private function writeErrorResponse(McpError $error, string $line): void {
        $decoded = json_decode($line, true);
        if (is_array($decoded)) {
            $hasMethod = array_key_exists('method', $decoded);
            $isResponse = !$hasMethod
                && (array_key_exists('result', $decoded) || array_key_exists('error', $decoded));
            $isNotification = $hasMethod
                && is_string($decoded['method'])
                && !array_key_exists('id', $decoded);
            if ($isResponse || $isNotification) {
                return;
            }
        }

        $id = null;
        if (is_array($decoded) && isset($decoded['method']) && (is_string($decoded['id'] ?? null) || is_int($decoded['id'] ?? null))) {
            $id = $decoded['id'];
        }

        $json = json_encode([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => [
                'code' => $error->error->code,
                'message' => $error->error->message,
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        $this->writeBuffer[] = $json . "\n";
        $this->flush();
    }

    /**
     * Parse one single JSON‐RPC message object into the appropriate subtype.
     *
     * @param array<string, mixed> $data Decoded JSON object.
     */
    private function instantiateSingleMessage(array $data): JsonRpcMessage {
        // Must have "jsonrpc": "2.0"
        if (!isset($data['jsonrpc']) || $data['jsonrpc'] !== '2.0') {
            throw new McpError(
                new TypesErrorData(
                    code: -32600,
                    message: 'Invalid Request: jsonrpc version must be "2.0"'
                )
            );
        }

        // Check which fields are present
        $hasMethod = array_key_exists('method', $data);
        $hasId = array_key_exists('id', $data);
        $hasResult = array_key_exists('result', $data);
        $hasError = array_key_exists('error', $data);

        // RequestId takes only a string or an integer, and the message classes
        // a string method; other types would end the server with a TypeError
        if ($hasId && !is_string($data['id']) && !is_int($data['id'])) {
            throw new McpError(
                new TypesErrorData(
                    code: -32600,
                    message: 'Invalid Request: id must be a string or an integer'
                )
            );
        }
        if ($hasMethod && !is_string($data['method'])) {
            throw new McpError(
                new TypesErrorData(
                    code: -32600,
                    message: 'Invalid Request: method must be a string'
                )
            );
        }

        // Initialize a RequestId if present
        $id = null;
        if ($hasId) {
            $id = new RequestId($data['id']);
        }

        try {
            if ($hasError) {
                // JSONRPCError
                return new JsonRpcMessage($this->buildErrorMessage($data, $id));
            } elseif ($hasMethod && $hasId && !$hasResult) {
                // JSONRPCRequest
                return new JsonRpcMessage($this->buildRequestMessage($data, $id));
            } elseif ($hasMethod && !$hasId && !$hasResult) {
                // JSONRPCNotification
                return new JsonRpcMessage($this->buildNotificationMessage($data));
            } elseif ($hasId && $hasResult && !$hasMethod) {
                // JSONRPCResponse
                return new JsonRpcMessage($this->buildResponseMessage($data, $id));
            } else {
                // Could not classify
                throw new McpError(
                    new TypesErrorData(
                        code: -32600,
                        message: 'Invalid Request: could not determine message type'
                    )
                );
            }
        } catch (McpError $e) {
            // Bubble up as-is
            throw $e;
        } catch (\Exception $e) {
            // The JSON parsed, so a failed validation is an invalid request;
            // -32700 is reserved for text that is not JSON at all
            throw new McpError(
                new TypesErrorData(
                    code: -32600,
                    message: 'Invalid Request: ' . $e->getMessage()
                )
            );
        } catch (\TypeError | \ValueError $e) {
            // A field of the wrong type (for example a non-object _meta or a
            // string error code) reaches a typed constructor. Thrown from
            // here it would end the server, so it is an invalid request too.
            throw new McpError(
                new TypesErrorData(
                    code: -32600,
                    message: 'Invalid Request: a field has the wrong type'
                )
            );
        }
    }

    /**
     * Build a JSONRPCError object from decoded data.
     *
     * @param array<string, mixed> $data
     */
    private function buildErrorMessage(array $data, ?RequestId $id): JSONRPCError {
        $errorData = $data['error'];
        if (!isset($errorData['code']) || !isset($errorData['message'])) {
            throw new McpError(
                new TypesErrorData(
                    code: -32600,
                    message: 'Invalid Request: error object must contain code and message'
                )
            );
        }
        $errorObj = new JsonRpcErrorObject(
            code: $errorData['code'],
            message: $errorData['message'],
            data: $errorData['data'] ?? null
        );
        $msg = new JSONRPCError(
            jsonrpc: '2.0',
            id: $id ?? new RequestId(''), // per JSON-RPC, error typically has an ID
            error: $errorObj
        );
        $msg->validate();
        return $msg;
    }

    /**
     * Build a JSONRPCRequest object from decoded data.
     *
     * @param array<string, mixed> $data
     */
    private function buildRequestMessage(array $data, ?RequestId $id): JSONRPCRequest {
        $method = $data['method'];
        $params = isset($data['params']) && is_array($data['params'])
            ? $this->parseRequestParams($data['params'])
            : null;

        $req = new JSONRPCRequest(
            jsonrpc: '2.0',
            id: $id,
            method: $method,
            params: $params
        );
        $req->validate();
        return $req;
    }

    /**
     * Build a JSONRPCNotification object from decoded data.
     *
     * @param array<string, mixed> $data
     */
    private function buildNotificationMessage(array $data): JSONRPCNotification {
        $method = $data['method'];
        $params = isset($data['params']) && is_array($data['params'])
            ? $this->parseNotificationParams($data['params'])
            : null;

        $not = new JSONRPCNotification(
            jsonrpc: '2.0',
            method: $method,
            params: $params
        );
        $not->validate();
        return $not;
    }

    /**
     * Build a JSONRPCResponse object from decoded data.
     *
     * The decoded result is left as the raw associative array (including
     * any _meta payload) — typed Result subclasses are constructed
     * downstream by sendRequest()'s response handler in BaseSession, which
     * is the only place that knows which Result subclass to instantiate.
     * Wrapping in a generic Result here would lose _meta and force a
     * TypeError on the typed $_meta property.
     *
     * @param array<string, mixed> $data
     */
    private function buildResponseMessage(array $data, ?RequestId $id): JSONRPCResponse {
        $resultArr = is_array($data['result'] ?? null) ? $data['result'] : [];

        return new JSONRPCResponse(
            jsonrpc: '2.0',
            id: $id,
            result: $resultArr
        );
    }

    /**
     * Writes a JSON-RPC message to STDOUT.
     *
     * @param JsonRpcMessage $message The JSON-RPC message to send.
     *
     * @throws RuntimeException If the transport is not started or if writing fails.
     */
    public function writeMessage(JsonRpcMessage $message): void {
        if (!$this->isStarted) {
            throw new RuntimeException('Transport not started');
        }

        // Encode the JsonRpcMessage to JSON
        $json = json_encode($message, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            throw new RuntimeException('Failed to encode message as JSON: ' . json_last_error_msg());
        }

        // Append newline as per JSON-RPC over STDIO specification
        $json .= "\n";

        // Buffer the message
        $this->writeBuffer[] = $json;

        // Attempt to flush immediately for non-blocking behavior
        $this->flush();
    }

    /**
     * Flushes the write buffer by sending all buffered messages to STDOUT.
     *
     * @throws RuntimeException If writing to STDOUT fails.
     */
    public function flush(): void {
        if (!$this->isStarted) {
            return;
        }

        while (!empty($this->writeBuffer)) {
            $data = array_shift($this->writeBuffer);
            $written = fwrite($this->stdout, $data);

            if ($written === false) {
                throw new RuntimeException('Failed to write to stdout');
            }

            // Handle partial writes by re-buffering the unwritten part
            if ($written < strlen($data)) {
                $this->writeBuffer = [substr($data, $written), ...$this->writeBuffer];
            } else {
                break;
            }
        }

        // Ensure all buffered data is sent
        fflush($this->stdout);
    }

    /**
     * Creates a new instance of StdioServerTransport with default STDIN and STDOUT.
     *
     * @param resource|null $stdin  Input stream (defaults to STDIN)
     * @param resource|null $stdout Output stream (defaults to STDOUT)
     *
     * @return self
     */
    public static function create($stdin = null, $stdout = null): self {
        return new self($stdin, $stdout);
    }

    /**
     * Parses request parameters from an associative array.
     *
     * @param array<string, mixed> $params The parameters array from the JSON-RPC request.
     *
     * @return RequestParams The parsed RequestParams object.
     */
    private function parseRequestParams(array $params): RequestParams {
        $meta = isset($params['_meta']) ? $this->metaFromArray($params['_meta']) : null;

        // Correctly passing $meta as the first argument
        $requestParams = new RequestParams($meta);

        // Assign other parameters dynamically
        foreach ($params as $key => $value) {
            if ($key !== '_meta') {
                $requestParams->$key = $value;
            }
        }

        return $requestParams;
    }

    /**
     * Parses notification parameters from an associative array.
     *
     * @param array<string, mixed> $params The parameters array from the JSON-RPC notification.
     *
     * @return NotificationParams The parsed NotificationParams object.
     */
    private function parseNotificationParams(array $params): NotificationParams {
        $meta = isset($params['_meta']) ? $this->metaFromArray($params['_meta']) : null;

        // Correctly passing $meta as the first argument
        $notificationParams = new NotificationParams($meta);

        // Assign other parameters dynamically
        foreach ($params as $key => $value) {
            if ($key !== '_meta') {
                $notificationParams->$key = $value;
            }
        }

        return $notificationParams;
    }

    /**
     * Helper method to create a Meta object from an associative array.
     *
     * @param array<string, mixed> $metaArr The meta information array.
     *
     * @return \Mcp\Types\Meta The constructed Meta object.
     */
    private function metaFromArray(array $metaArr): \Mcp\Types\Meta {
        $meta = new \Mcp\Types\Meta();
        foreach ($metaArr as $key => $value) {
            $meta->$key = $value;
        }
        return $meta;
    }
}
