<?php

/**
 * Model Context Protocol SDK for PHP
 *
 * (c) 2025 Logiscape LLC <https://logiscape.com>
 *
 * Developed by:
 * - Josh Abbott
 * - Claude 3.7 Sonnet (Anthropic AI model)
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
 * Filename: Client/Transport/SseConnection.php
 */

 declare(strict_types=1);

 namespace Mcp\Client\Transport;
 
 use Mcp\Types\JsonRpcMessage;
 use Mcp\Types\JSONRPCRequest;
 use Mcp\Types\JSONRPCNotification;
 use Mcp\Types\JSONRPCResponse;
 use Mcp\Types\JSONRPCError;
 use Mcp\Types\RequestId;
use Mcp\Types\JsonRpcErrorObject;
use Mcp\Types\NotificationParams;
use Mcp\Types\RequestParams;
use Mcp\Types\Meta;
 use Psr\Log\LoggerInterface;
 use Psr\Log\NullLogger;
 use RuntimeException;
 
 /**
  * Manages a Server-Sent Events (SSE) connection to an MCP server.
  * 
  * This class handles establishing the connection, parsing SSE events,
  * and converting them into JsonRpcMessage objects.
  */
 class SseConnection {
     /**
      * Maximum buffer size for incomplete SSE events
      */
     private const MAX_BUFFER_SIZE = 1048576; // 1MB
     
     /**
      * The HTTP configuration
      */
     private HttpConfiguration $config;
     
     /**
      * The session manager
      */
     private HttpSessionManager $sessionManager;
     
     /**
      * The logger instance
      */
     private LoggerInterface $logger;
     
     /**
      * The cURL handle for the SSE connection
      */
     private ?\CurlHandle $curlHandle = null;
     
     /**
      * Buffer for incomplete SSE events
      */
     private string $buffer = '';
     
     /**
      * Queue of parsed JsonRpcMessage objects
      *
      * @var list<JsonRpcMessage>
      */
     private array $messageQueue = [];
     
     /**
      * The last event ID received
      */
     private ?string $lastEventId = null;
     
     /**
      * Whether the connection is active
      */
     private bool $active = false;
     
     /**
      * Whether we're using a background process
      */
     private bool $usingBackground = false;
     
     /**
      * The cURL multi handle for non-blocking operation
      */
     private ?\CurlMultiHandle $multiHandle = null;

     /**
      * PID of the background process if used
      */
     private ?int $backgroundPid = null;
     
     /**
      * File handle for IPC with background process
      *
      * @var resource|null
      */
     private $ipcHandle = null;
     
     /**
      * Path to the IPC file
      */
     private ?string $ipcPath = null;

     /**
      * Bytes read from the IPC pipe that do not yet form a complete frame.
      * A frame is a 4-byte big-endian length followed by a serialized
      * payload (see {@see writeIpcFrame()}).
      */
     private string $ipcBuffer = '';

     /**
      * Set once the background process has been reaped. The pipe is drained
      * one last time after that so frames written just before the child
      * terminated (e.g. the decline report) are not lost.
      */
     private bool $backgroundExited = false;

     /**
      * Key that marks an IPC frame as a status report from the background
      * process rather than a JsonRpcMessage.
      */
     private const IPC_STATUS_KEY = 'sseStatus';

     /**
      * SAPIs under which forking a helper process is safe. Only a SAPI that
      * owns no in-flight client connection qualifies: a forked copy of a
      * PHP-FPM, mod_php, or built-in-server worker inherits the request's
      * socket, and PHP's request shutdown in that copy would end the
      * response the parent is still writing (issue #65).
      */
     private const FORK_SAFE_SAPIS = ['cli', 'phpdbg'];

     /**
      * Extra HTTP headers to include on the SSE GET request (e.g.
      * Mcp-Session-Id, MCP-Protocol-Version). Merged *after* the default
      * header bag so callers can override Accept or other defaults if
      * absolutely necessary.
      *
      * @var array<string, string>
      */
     private array $extraHeaders = [];

     /**
      * Optional synchronous dispatcher for parsed JsonRpcMessages.
      *
      * When set, messages arriving on this connection are handed directly
      * to the dispatcher instead of being enqueued in {@see $messageQueue}.
      * This is how the standalone GET SSE stream delivers server-initiated
      * requests/notifications into the session without waiting for the
      * next readStream drain — critical for interleaved request/response
      * patterns (e.g. a server-initiated elicitation/create fired while a
      * client POST is in flight).
      *
      * Only applied in foreground mode (dispatcher lives in the parent
      * process). The forked child in background mode continues to queue
      * and serialize over IPC; the parent's pumpOnce() reads the IPC and
      * dispatches from there.
      *
      * @var \Closure|null Closure(JsonRpcMessage): void
      */
     private ?\Closure $messageDispatcher = null;

     /**
      * Cursor-update strategy for incoming event ids.
      *
      * - 'post'  — update the POST-stream cursor on the shared session
      *             manager (legacy behaviour for pre-init probe).
      * - 'standalone' — update the standalone-GET cursor only. Used by the
      *             post-init standalone stream so the POST cursor does not
      *             collide with the standalone one; the two streams have
      *             independent event-id namespaces per the MCP spec.
      */
     private string $cursorScope = 'post';

     /**
      * Whether the server returned a non-SSE response (e.g. 405 Method Not
      * Allowed). When true, the stream is permanently unavailable — callers
      * should stop attempting to use it and fall back to per-request SSE
      * only.
      */
     private bool $serverDeclinedStream = false;

     /**
      * HTTP status captured from the GET response headers. Used for 405 /
      * 2xx discrimination in foreground mode.
      */
     private ?int $responseStatus = null;

     /**
      * Content-Type captured from the GET response headers. Only an
      * `text/event-stream` response is treated as a live SSE stream.
      */
     private ?string $responseContentType = null;

     /**
      * Whether the GET's final response headers have arrived: a live
      * stream or a decline. Interim (1xx) responses and redirects that curl
      * follows do not count. See {@see awaitResponseHeaders()}.
      */
     private bool $headersComplete = false;

     /**
      * Whether the header block being received carries a Location header,
      * which makes a 3xx a redirect curl follows, not the final answer.
      */
     private bool $headerBlockHasLocation = false;

     /**
      * Set once the foreground transfer has finished for any reason, so
      * {@see awaitResponseHeaders()} stops waiting for headers that can no
      * longer arrive.
      */
     private bool $transferFinished = false;

     /**
      * Called once, when the final response headers have arrived. Only the
      * forked helper sets it, to report a live stream to the parent.
      *
      * @var \Closure|null Closure(): void
      */
     private ?\Closure $headersCompleteListener = null;

     /**
      * Creates a new SSE connection manager.
      *
      * @param HttpConfiguration $config Configuration for the HTTP connection
      * @param HttpSessionManager $sessionManager Session manager for tracking state
      * @param LoggerInterface|null $logger PSR-3 compatible logger
      * @param array<string, string> $extraHeaders Additional request headers
      *        (e.g. Mcp-Session-Id, MCP-Protocol-Version, Last-Event-ID) to
      *        send on the GET. Required for the post-init standalone stream.
      * @param \Closure|null $messageDispatcher When provided, messages parsed
      *        in the parent process are dispatched immediately via this
      *        callable instead of being enqueued. See {@see $messageDispatcher}.
      * @param string $cursorScope 'post' (default, legacy) or 'standalone'.
      */
     public function __construct(
         HttpConfiguration $config,
         HttpSessionManager $sessionManager,
         ?LoggerInterface $logger = null,
         array $extraHeaders = [],
         ?\Closure $messageDispatcher = null,
         string $cursorScope = 'post'
     ) {
         $this->config = $config;
         $this->sessionManager = $sessionManager;
         $this->logger = $logger ?? new NullLogger();
         $this->extraHeaders = $extraHeaders;
         $this->messageDispatcher = $messageDispatcher;
         $this->cursorScope = $cursorScope === 'standalone' ? 'standalone' : 'post';
         // Seed the connection-local cursor from any restored session state
         // so the first SSE GET can resume via Last-Event-ID. After this
         // point the cursor is tracked locally and is not re-read from the
         // shared session manager.
         $this->lastEventId = $this->cursorScope === 'standalone'
             ? $sessionManager->getStandaloneLastEventId()
             : $sessionManager->getLastEventId();
     }
     
     /**
      * Starts the SSE connection.
      * 
      * This method establishes a connection to the MCP server for
      * receiving Server-Sent Events.
      * 
      * @throws RuntimeException If the connection fails
      */
     public function start(): void {
         $this->logger->info("Starting SSE connection to {$this->config->getEndpoint()}");

         $this->resetStreamState();

         if ($this->canUseBackgroundProcess()) {
             $this->startBackgroundConnection();
         } else {
             $this->startForegroundConnection();
         }
     }

     /**
      * Clear every per-attempt flag so a stop()/start() cycle on the same
      * instance behaves like a fresh connection. Without this, a reaped
      * helper (backgroundExited) or an earlier decline (serverDeclinedStream)
      * would mark the restarted stream inactive on its first poll.
      */
     private function resetStreamState(): void
     {
         $this->backgroundExited = false;
         $this->ipcBuffer = '';
         $this->buffer = '';
         $this->messageQueue = [];
         $this->serverDeclinedStream = false;
         $this->responseStatus = null;
         $this->responseContentType = null;
         $this->headersComplete = false;
         $this->headerBlockHasLocation = false;
         $this->transferFinished = false;
     }

     /**
      * Is forking a helper process safe under the given SAPI?
      *
      * Only `cli` and `phpdbg` qualify. Every web SAPI (`fpm-fcgi`,
      * `apache2handler`, `cgi-fcgi`, `cli-server`, `litespeed`, ...) owns
      * the client connection for the current request; a forked child would
      * share it and could finish the parent's response on shutdown.
      *
      * @internal Exposed for tests; not part of the public API.
      */
     public static function isForkSafeSapi(string $sapi): bool
     {
         return in_array($sapi, self::FORK_SAFE_SAPIS, true);
     }

     /**
      * Decide between the forked background helper and the in-process
      * non-blocking stream. Requires ext-pcntl + ext-posix *and* a SAPI
      * where forking cannot interfere with an in-flight HTTP response.
      */
     private function canUseBackgroundProcess(): bool
     {
         if (!function_exists('pcntl_fork') || !function_exists('posix_setsid')) {
             $this->logger->debug('SSE background process unavailable: ext-pcntl/ext-posix not loaded');
             return false;
         }

         if (!self::isForkSafeSapi(PHP_SAPI)) {
             $this->logger->info(
                 "SSE background process disabled under the '" . PHP_SAPI
                 . "' SAPI; using the in-process stream instead"
             );
             return false;
         }

         return true;
     }
     
     /**
      * Starts an SSE connection in a background process using pcntl_fork.
      * 
      * This allows the connection to run independently and process events
      * without blocking the main process.
      * 
      * @throws RuntimeException If forking fails
      */
     private function startBackgroundConnection(): void {
         // Create a temporary file for IPC
         $this->ipcPath = sys_get_temp_dir() . '/mcp_sse_' . uniqid() . '.fifo';
         
         // Create a named pipe for IPC
         if (!posix_mkfifo($this->ipcPath, 0600)) {
             throw new RuntimeException("Failed to create named pipe at {$this->ipcPath}");
         }
         
         // Fork a child process
         $pid = pcntl_fork();
         
         if ($pid === -1) {
             // Fork failed
             @unlink($this->ipcPath);
             throw new RuntimeException('Failed to fork process for SSE connection');
         }
         
         if ($pid === 0) {
             // Child process. Every path below must end in
             // terminateChildProcess(): the child is a copy of the parent
             // (output buffers, shutdown functions, destructors and any
             // inherited sockets included), so a normal exit() would run
             // PHP's request shutdown a second time on the parent's behalf.
             $pipe = false;
             try {
                 // Detach from parent
                 posix_setsid();

                 // Open the IPC pipe for writing
                 $pipe = fopen($this->ipcPath, 'w');
                 if ($pipe === false) {
                     $this->terminateChildProcess(1, null);
                 }

                 // Establish SSE connection (blocks until the stream ends)
                 $this->establishSseConnection($pipe);
             } catch (\Throwable $e) {
                 error_log("SSE connection error: {$e->getMessage()}");
                 $this->terminateChildProcess(1, $pipe);
             }

             $this->terminateChildProcess(0, $pipe);
         } else {
             // Parent process
             $this->logger->info("Started SSE connection in background process (PID: {$pid})");
             $this->backgroundPid = $pid;
             $this->usingBackground = true;
             $this->active = true;
             
             // Open the IPC pipe for reading (non-blocking)
             $this->ipcHandle = fopen($this->ipcPath, 'r');
             if ($this->ipcHandle === false) {
                 $this->killBackgroundProcess();
                 throw new RuntimeException('Failed to open IPC pipe for reading');
             }
             
             stream_set_blocking($this->ipcHandle, false);
         }
     }
     
     /**
      * Terminate the forked SSE helper without running PHP's request
      * shutdown.
      *
      * The child is a fork of the caller's process. A plain exit() would
      * flush the output buffers it inherited, run the application's shutdown
      * functions and destructors a second time (closing sockets the parent
      * still uses, e.g. a database connection), and under a web SAPI finish
      * the FastCGI/HTTP request the parent is still writing — the parent's
      * remaining output is then silently discarded (issue #65). SIGKILL to
      * self skips all of that; anything already fflush()ed into the FIFO
      * stays readable for the parent.
      *
      * @param resource|false|null $pipe The IPC pipe, if it was opened
      */
     private function terminateChildProcess(int $exitCode, $pipe): never
     {
         if (is_resource($pipe)) {
             @fflush($pipe);
             @fclose($pipe);
         }

         if ($this->ipcPath !== null) {
             @unlink($this->ipcPath);
         }

         if (function_exists('posix_kill') && function_exists('posix_getpid')) {
             posix_kill(posix_getpid(), SIGKILL);
         }

         // Only reached when the hard kill is unavailable or failed.
         exit($exitCode);
     }

     /**
      * Starts an SSE connection in the foreground (same process).
      * 
      * This is used when background processing is not available.
      * It sets up a non-blocking connection that can be polled.
      * 
      * @throws RuntimeException If the connection fails
      */
     private function startForegroundConnection(): void {
         $this->logger->info("Starting SSE connection in foreground (no background process available)");

         $this->curlHandle = $this->createCurlHandle();

         // Configure cURL for non-blocking operation
         curl_setopt($this->curlHandle, CURLOPT_WRITEFUNCTION, function($ch, $data) {
             // If we've already seen a non-SSE response, short-write so curl
             // aborts quickly instead of buffering a body we do not care
             // about (e.g. an HTML 405 body).
             if ($this->serverDeclinedStream) {
                 return 0;
             }
             // If status/content-type headers have been seen and declined
             // the stream, mark it and stop consuming.
             if ($this->responseStatus !== null && !$this->responseStatusIndicatesLiveStream()) {
                 $this->serverDeclinedStream = true;
                 return 0;
             }
             return $this->processSseData($data);
         });

         // Start the connection (but don't wait for it to complete)
         $mh = curl_multi_init();
         curl_multi_add_handle($mh, $this->curlHandle);

         // Execute once to start the request
         curl_multi_exec($mh, $running);

         // Don't remove the handle - we'll use curl_multi_exec in receiveMessage
         $this->multiHandle = $mh;
         $this->active = true;
     }

     /**
      * Was the response status + content-type consistent with a live SSE
      * stream? Anything else (most commonly 405 Method Not Allowed for the
      * standalone GET) signals the server does not offer the stream and the
      * caller should stop trying to use it.
      */
     private function responseStatusIndicatesLiveStream(): bool
     {
         if ($this->responseStatus === null) {
             // Headers not yet parsed; give the transfer the benefit of the
             // doubt and let the WRITEFUNCTION decide on the next chunk.
             return true;
         }
         if ($this->responseStatus < 200 || $this->responseStatus >= 300) {
             return false;
         }
         if ($this->responseContentType === null) {
             return true; // 2xx with no Content-Type — treat as live, parser will decide
         }
         return stripos($this->responseContentType, 'text/event-stream') !== false;
     }

     /**
      * Drive one tick of I/O on this connection non-blockingly.
      *
      * Called by the transport from inside blocking send paths (POST
      * WRITEFUNCTION / XFERINFOFUNCTION) so server-initiated messages on
      * the standalone stream are dispatched concurrently with the POST —
      * the scenario the MCP Streamable HTTP spec exercises when it says
      * the server MAY send server→client requests on a GET SSE stream
      * "unrelated to any concurrently-running JSON-RPC request from the
      * client".
      *
      * In foreground mode this runs one curl_multi_exec tick; any parsed
      * messages are dispatched synchronously inside that call via the
      * WRITEFUNCTION chain (see {@see processMessageData()}).
      *
      * In background mode this drains any complete messages already
      * serialized to IPC by the forked child and dispatches them.
      */
     public function pumpOnce(): void
     {
         if (!$this->active) {
             return;
         }

         if ($this->serverDeclinedStream) {
             $this->active = false;
             return;
         }

         if ($this->usingBackground) {
             // Drain all available messages from IPC in one go so we do not
             // leave server-initiated requests sitting in the pipe while the
             // outer POST is still blocked. receiveMessageFromBackground()
             // already returns null when no complete message is ready.
             while (($msg = $this->receiveMessageFromBackground()) !== null) {
                 if ($this->messageDispatcher !== null) {
                     try {
                         ($this->messageDispatcher)($msg);
                         continue;
                     } catch (\Throwable $e) {
                         $this->logger->error(
                             'Standalone SSE dispatch failed, falling back to queue: '
                             . $e->getMessage()
                         );
                     }
                 }
                 $this->messageQueue[] = $msg;
             }
             return;
         }

         if ($this->multiHandle !== null && $this->curlHandle !== null) {
             curl_multi_exec($this->multiHandle, $running);
             // If the transfer completed with a non-SSE status, surface it
             // so the transport can tear the stream down.
             $info = curl_multi_info_read($this->multiHandle);
             if ($info !== false && $info['handle'] === $this->curlHandle) {
                 $this->transferFinished = true;
                 if (!$this->responseStatusIndicatesLiveStream()) {
                     $this->serverDeclinedStream = true;
                     $this->active = false;
                 } elseif ($info['result'] !== CURLE_OK) {
                     // A failed transfer (refused, reset, timed out) is dead.
                     // This notice is handed out only once, so apply what
                     // receiveMessageFromForeground() would have, letting the
                     // transport detach the stream and start a new one later.
                     $this->logger->warning('SSE connection error: ' . curl_error($this->curlHandle));
                     $this->active = false;
                 }
             }
         }
     }

     /**
      * Did the server decline to open a standalone stream? True when the
      * GET response was something other than 2xx + text/event-stream (most
      * commonly a 405 Method Not Allowed).
      */
     public function wasDeclinedByServer(): bool
     {
         return $this->serverDeclinedStream;
     }

     /**
      * Return the captured HTTP response status (null until headers arrive).
      */
     public function getResponseStatus(): ?int
     {
         return $this->responseStatus;
     }

     /**
      * Wait, for at most $timeoutSeconds, until the server has answered the
      * GET: its final response headers arrived, opening the stream or
      * declining it.
      *
      * A server may send server-initiated requests on the standalone stream
      * as soon as the client's next request arrives, and one without an
      * event store drops anything sent before the stream exists. Waiting
      * here keeps the client's next request from overtaking its own GET.
      *
      * The connection keeps being pumped while waiting, so a message that
      * arrives meanwhile is dispatched or queued as usual, never lost.
      * Giving up leaves the connection exactly as it was.
      *
      * The bound covers waiting for the answer, not handling messages: a
      * server request that arrives together with the headers is dispatched
      * before this returns, and the dispatcher's own run time (a slow
      * elicitation handler, say) is not counted against $timeoutSeconds.
      * Deferring it is not an option: it is the very request this wait
      * exists to deliver.
      *
      * @return bool True if the server answered in time; false if the time
      *              ran out or the stream ended without an answer.
      */
     public function awaitResponseHeaders(float $timeoutSeconds): bool
     {
         $deadline = microtime(true) + max(0.0, $timeoutSeconds);
         while (true) {
             $this->pumpOnce();
             // A decline recorded when the transfer ended (an authentication
             // challenge curl did not retry) is an answer too.
             if ($this->headersComplete || $this->serverDeclinedStream) {
                 return true;
             }
             if (!$this->active || $this->transferFinished) {
                 return false;
             }
             $remaining = $deadline - microtime(true);
             if ($remaining <= 0) {
                 return false;
             }
             $this->waitForIo(min($remaining, 0.05));
         }
     }

     /**
      * Sleep until this connection has I/O to process or $seconds pass.
      * Falls back to a plain sleep where the handle cannot be selected on.
      */
     private function waitForIo(float $seconds): void
     {
         $microseconds = max(1, (int) ($seconds * 1_000_000));
         if ($this->usingBackground) {
             if (is_resource($this->ipcHandle)) {
                 $read = [$this->ipcHandle];
                 $write = null;
                 $except = null;
                 try {
                     if (@stream_select($read, $write, $except, 0, $microseconds) !== false) {
                         return;
                     }
                 } catch (\ValueError) {
                     // Not a selectable stream; fall back to sleeping.
                 }
             }
         } elseif ($this->multiHandle !== null) {
             if (curl_multi_select($this->multiHandle, $seconds) !== -1) {
                 return;
             }
         }
         usleep($microseconds);
     }

     /**
      * Record one line from the GET's response headers.
      *
      * Captures the status and Content-Type so the caller can tell a live
      * SSE stream from a 405 Method Not Allowed or other error (the MCP spec
      * lets a server return 405 to decline a standalone GET stream), and
      * marks the headers complete at the end of the final header block.
      *
      * A final answer that is not a live stream is a definitive decline:
      * it is recorded at once and the transfer is aborted, so neither mode
      * waits for a body that may be slow or never come.
      *
      * @return bool False to abort the transfer.
      */
     private function handleResponseHeaderLine(string $header): bool
     {
         // Each header block starts with a status line (e.g. "HTTP/1.1 200 OK").
         if (preg_match('#^HTTP/[0-9.]+\s+(\d{3})#', $header, $m) === 1) {
             $this->responseStatus = (int) $m[1];
             $this->responseContentType = null;
             $this->headerBlockHasLocation = false;
             return true;
         }

         // A blank line ends the block. It is the final answer unless it
         // was interim (1xx), a redirect curl is about to follow, or an
         // authentication challenge (401, or 407 from a proxy): curl may
         // retry that with credentials, so only the end of the transfer
         // tells, and the decline handling there applies as before.
         if (trim($header) === '') {
             $status = $this->responseStatus;
             if ($status === null || $this->headersComplete) {
                 return true;
             }
             $interim = $status < 200;
             $followedRedirect = $status >= 300 && $status < 400 && $this->headerBlockHasLocation;
             $authChallenge = $status === 401 || $status === 407;
             if (!$interim && !$followedRedirect && !$authChallenge) {
                 $this->headersComplete = true;
                 if ($this->headersCompleteListener !== null) {
                     ($this->headersCompleteListener)();
                 }
                 if (!$this->responseStatusIndicatesLiveStream()) {
                     // The forked helper reports this decline once curl_exec
                     // returns, which the abort makes immediate.
                     $this->serverDeclinedStream = true;
                     $this->active = false;
                     return false;
                 }
             }
             return true;
         }

         $parts = explode(':', $header, 2);
         if (count($parts) === 2) {
             $name = strtolower(trim($parts[0]));
             if ($name === 'content-type') {
                 $this->responseContentType = trim($parts[1]);
             } elseif ($name === 'location') {
                 $this->headerBlockHasLocation = true;
             }
         }
         return true;
     }
     
     /**
      * Establishes an SSE connection and processes events.
      * 
      * This method is called in the background process and runs
      * continuously, forwarding parsed messages to the parent process.
      * 
      * @param resource $pipe The IPC pipe for sending messages to the parent
      */
     private function establishSseConnection($pipe): void {
         $ch = $this->createCurlHandle();

         // Configure cURL for blocking operation in the child process
         curl_setopt($ch, CURLOPT_WRITEFUNCTION, function($ch, $data) use ($pipe) {
             // Mirror the foreground path: a non-2xx / non-event-stream
             // response (most commonly 405 Method Not Allowed) is not a
             // stream. Short-write so curl aborts instead of feeding an HTML
             // body to the SSE parser; the decline is reported below.
             if (!$this->responseStatusIndicatesLiveStream()) {
                 return 0;
             }

             $processed = $this->processSseData($data, true);

             // Send any complete messages back to the parent process
             while (!empty($this->messageQueue)) {
                 $message = array_shift($this->messageQueue);
                 $this->writeIpcFrame($pipe, $message);
             }

             return $processed;
         });

         // Report a live stream's final response headers as soon as they
         // arrive, so the parent learns the GET was answered while the stream
         // stays open (see awaitResponseHeaders()). A decline is reported
         // below, once the transfer has ended.
         $this->headersCompleteListener = function () use ($pipe): void {
             if ($this->responseStatusIndicatesLiveStream()) {
                 $this->writeIpcFrame($pipe, [
                     self::IPC_STATUS_KEY => $this->responseStatus,
                     'contentType' => $this->responseContentType,
                     'declined' => false,
                 ]);
             }
         };

         // Execute the request (this will block until completion or error)
         curl_exec($ch);

         // Report a declined stream to the parent so wasDeclinedByServer() /
         // getResponseStatus() behave as they do in foreground mode. This
         // runs after curl_exec so a body-less 405 (Content-Length: 0, where
         // the WRITEFUNCTION never fires) is reported too.
         if ($this->responseStatus !== null && !$this->responseStatusIndicatesLiveStream()) {
             $this->writeIpcFrame($pipe, [
                 self::IPC_STATUS_KEY => $this->responseStatus,
                 'contentType' => $this->responseContentType,
                 'declined' => true,
             ]);
         }

         // Clean up
         curl_close($ch);
     }

     /**
      * Write one length-prefixed frame to the IPC pipe (child side).
      *
      * @param resource $pipe
      * @param JsonRpcMessage|array<string, mixed> $payload
      */
     private function writeIpcFrame($pipe, JsonRpcMessage|array $payload): void
     {
         $serialized = serialize($payload);
         fwrite($pipe, pack('N', strlen($serialized)) . $serialized);
         fflush($pipe);
     }

     /**
      * Read one complete frame from the IPC pipe (parent side), buffering
      * partial reads across calls. Returns null when no complete frame is
      * available yet.
      */
     private function readIpcFrame(): ?string
     {
         if ($this->ipcHandle === null) {
             return null;
         }

         $chunk = fread($this->ipcHandle, 65536);
         if (is_string($chunk) && $chunk !== '') {
             $this->ipcBuffer .= $chunk;
         }

         if (strlen($this->ipcBuffer) < 4) {
             return null;
         }

         $size = unpack('N', $this->ipcBuffer)[1];
         if (strlen($this->ipcBuffer) < 4 + $size) {
             return null;
         }

         $frame = substr($this->ipcBuffer, 4, $size);
         $this->ipcBuffer = substr($this->ipcBuffer, 4 + $size);

         return $frame;
     }

     /**
      * Decode a frame received from the background process. Returns the
      * JsonRpcMessage it carried, or null for a status report (which is
      * applied to this connection's state) or an unrecognised payload.
      */
     private function handleIpcFrame(string $serialized): ?JsonRpcMessage
     {
         try {
             $payload = @unserialize($serialized);
         } catch (\Throwable $e) {
             $this->logger->warning("Failed to unserialize message from IPC pipe: {$e->getMessage()}");
             return null;
         }

         if ($payload instanceof JsonRpcMessage) {
             return $payload;
         }

         if (is_array($payload) && array_key_exists(self::IPC_STATUS_KEY, $payload)) {
             $status = $payload[self::IPC_STATUS_KEY];
             $this->responseStatus = is_int($status) ? $status : null;
             $contentType = $payload['contentType'] ?? null;
             $this->responseContentType = is_string($contentType) ? $contentType : null;
             // The helper reports a status only once the final response
             // headers have arrived.
             $this->headersComplete = true;

             if (($payload['declined'] ?? false) === true) {
                 $this->serverDeclinedStream = true;
                 $this->active = false;
                 $this->logger->info(
                     'SSE stream declined by server (status='
                     . ($this->responseStatus ?? 'unknown') . ')'
                 );
             }

             return null;
         }

         $this->logger->warning('Unrecognized payload received from SSE background process');

         return null;
     }
     
     /**
      * Creates and configures a cURL handle for the SSE connection.
      *
      * @return \CurlHandle The configured cURL handle
      * @throws RuntimeException If cURL initialization fails
      */
     private function createCurlHandle(): \CurlHandle {
         $endpoint = $this->config->getEndpoint();
         $headers = $this->prepareRequestHeaders();

         $ch = curl_init($endpoint);
         if ($ch === false) {
             throw new RuntimeException('Failed to initialize cURL for SSE connection');
         }

         // Capture response status and content-type so the caller can tell a
         // live SSE stream from a 405 Method Not Allowed / 4xx error. The MCP
         // spec specifically allows the server to return 405 to decline a
         // standalone GET stream.
         curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, $header) {
             // Returning less than the line length aborts the transfer.
             return $this->handleResponseHeaderLine($header) ? strlen($header) : 0;
         });

         // Configure the cURL handle for SSE
         curl_setopt($ch, CURLOPT_HTTPGET, true);
         curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
         curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
         curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
         curl_setopt($ch, CURLOPT_CONNECTTIMEOUT_MS, (int)($this->config->getConnectionTimeout() * 1000));
         curl_setopt($ch, CURLOPT_TIMEOUT_MS, (int)($this->config->getSseIdleTimeout() * 1000));
         
         // Configure TLS verification
         if ($this->config->isVerifyTlsEnabled()) {
             curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
             curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
             
             // Use custom CA file if provided
             if ($this->config->getCaFile() !== null) {
                 curl_setopt($ch, CURLOPT_CAINFO, $this->config->getCaFile());
             }
         } else {
             curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
             curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
         }
         
         // Through a proxy tunnel, keep the proxy's CONNECT response out of the
         // header callback: it answers the CONNECT, not the GET, and must not
         // be mistaken for the server's answer (see awaitResponseHeaders()).
         if (defined('CURLOPT_SUPPRESS_CONNECT_HEADERS')) {
             curl_setopt($ch, CURLOPT_SUPPRESS_CONNECT_HEADERS, true);
         }

         // Apply any additional cURL options from configuration
         foreach ($this->config->getCurlOptions() as $option => $value) {
             curl_setopt($ch, $option, $value);
         }
         
         return $ch;
     }
     
     /**
      * Prepares HTTP headers for the SSE request.
      *
      * @return list<string> HTTP headers in cURL format
      */
     private function prepareRequestHeaders(): array {
         // Start with headers from configuration
         $headers = $this->config->getHeaders();

         // Add SSE-specific headers
         $headers['Accept'] = 'text/event-stream';

         // Add session headers if available
         if ($this->sessionManager->isInitialized()) {
             $headers = array_merge($headers, $this->sessionManager->getRequestHeaders());
         }

         // Add Last-Event-ID if available for reconnection
         if ($this->lastEventId !== null) {
             $headers['Last-Event-ID'] = $this->lastEventId;
         }

         // Merge caller-supplied extras last so they can set Mcp-Session-Id
         // or MCP-Protocol-Version explicitly at stream-open time (useful when
         // the shared session manager is not yet marked initialized but the
         // caller knows the ids from a different context).
         $headers = array_merge($headers, $this->extraHeaders);

         // Convert to cURL format (array of "Name: Value" strings)
         $curlHeaders = [];
         foreach ($headers as $name => $value) {
             $curlHeaders[] = "{$name}: {$value}";
         }

         return $curlHeaders;
     }
     
     /**
      * Processes raw SSE data and parses it into JsonRpcMessage objects.
      * 
      * @param string $data The raw SSE data chunk
      * @param bool $isBackground Whether this is running in a background process
      * @return int The number of bytes processed (for cURL write callback)
      */
     private function processSseData(string $data, bool $isBackground = false): int {
         // Add the new data to our buffer
         $this->buffer .= $data;
         
         // Limit buffer size to prevent memory issues
         if (strlen($this->buffer) > self::MAX_BUFFER_SIZE) {
             $this->logger->warning("SSE buffer exceeded maximum size, truncating");
             $this->buffer = substr($this->buffer, -self::MAX_BUFFER_SIZE);
         }
         
         // Parse any complete events from the buffer
         $this->parseEvents($isBackground);
         
         // Return length for cURL write callback
         return strlen($data);
     }
     
     /**
      * Parses SSE events from the buffer.
      * 
      * @param bool $isBackground Whether this is running in a background process
      */
     private function parseEvents(bool $isBackground = false): void {
         // Split the buffer by double newlines (end of an event)
         $parts = preg_split('/\r\n\r\n|\n\n|\r\r/', $this->buffer);
         
         // If we have more than one part, we have at least one complete event
         if (count($parts) > 1) {
             // The last part might be incomplete, keep it in the buffer
             $this->buffer = array_pop($parts);
             
             // Process each complete event
             foreach ($parts as $eventData) {
                 $this->processEvent($eventData, $isBackground);
             }
         }
     }
     
     /**
      * Processes a single SSE event.
      * 
      * @param string $eventData The raw event data
      * @param bool $isBackground Whether this is running in a background process
      */
     private function processEvent(string $eventData, bool $isBackground = false): void {
         $lines = preg_split('/\r\n|\n|\r/', $eventData);
         $event = [
             'id' => null,
             'event' => 'message', // Default event type
             'data' => '',
             'retry' => null
         ];
         
         foreach ($lines as $line) {
             // Skip comments and empty lines
             if (empty($line) || $line[0] === ':') {
                 continue;
             }
             
             // Parse field: value
             if (strpos($line, ':') !== false) {
                 list($field, $value) = explode(':', $line, 2);
                 // Remove leading space from value if present
                 if (isset($value[0]) && $value[0] === ' ') {
                     $value = substr($value, 1);
                 }
                 
                 switch ($field) {
                     case 'id':
                         $event['id'] = $value;
                         break;
                     case 'event':
                         $event['event'] = $value;
                         break;
                     case 'data':
                         $event['data'] .= $value . "\n";
                         break;
                     case 'retry':
                         $event['retry'] = (int)$value;
                         break;
                 }
             }
         }
         
         // Remove trailing newline from data
         if (!empty($event['data'])) {
             $event['data'] = rtrim($event['data'], "\n");
         }
         
         // Update last event ID if present. The cursor is tracked both in
         // this connection's local state (for the next SSE reconnect GET
         // header) and in the shared session manager (so toArray() /
         // fromArray() session restore can resume from the latest position).
         // This does NOT leak onto unrelated POSTs or DELETEs because
         // HttpSessionManager::getRequestHeaders() deliberately excludes
         // Last-Event-ID from the session-wide header bag.
         //
         // Note: in background mode this update happens in the forked child
         // process and does not propagate back to the parent's session
         // manager. That is a pre-existing limitation of the background
         // transport path — only foreground mode is fully compatible with
         // toArray()-based session restore.
         if ($event['id'] !== null) {
             $this->lastEventId = $event['id'];
             if ($this->cursorScope === 'standalone') {
                 $this->sessionManager->updateStandaloneLastEventId($event['id']);
             } else {
                 $this->sessionManager->updateLastEventId($event['id']);
             }
         }
         
         // Only process data events
         if ($event['event'] === 'message' && !empty($event['data'])) {
             $this->processMessageData($event['data'], $isBackground);
         }
     }
     
     /**
      * Processes JSON-RPC message data from an SSE event.
      * 
      * @param string $data The raw message data
      * @param bool $isBackground Whether this is running in a background process
      */
     private function processMessageData(string $data, bool $isBackground = false): void {
         try {
             // Decode the JSON data
             $jsonData = json_decode($data, true, 512, JSON_THROW_ON_ERROR);

             // Convert to JsonRpcMessage
             $message = $this->convertToJsonRpcMessage($jsonData);

             if ($message !== null) {
                 // In foreground mode with a dispatcher, deliver directly to
                 // the session so server-initiated requests can be serviced
                 // synchronously (e.g. elicitation/create arriving on the
                 // standalone stream while a POST is in flight). Without
                 // dispatch, the message would only be picked up by the
                 // session's read loop on the next idle tick, which may
                 // never come if the read loop is blocked on a POST that is
                 // itself waiting for the server to consume this request's
                 // response.
                 //
                 // In background mode the dispatcher is unset in the forked
                 // child (it was a closure captured by value in the parent),
                 // so we always queue-then-serialize here; the parent's
                 // pumpOnce() drains IPC and dispatches from the parent
                 // process side.
                 if (!$isBackground && $this->messageDispatcher !== null) {
                     try {
                         ($this->messageDispatcher)($message);
                         return;
                     } catch (\Throwable $e) {
                         $this->logger->error(
                             'SSE synchronous dispatch failed, falling back to queue: '
                             . $e->getMessage()
                         );
                     }
                 }

                 // Add to the message queue
                 $this->messageQueue[] = $message;

                 if (!$isBackground) {
                     $this->logger->debug('Parsed JsonRpcMessage from SSE event');
                 }
             }
         } catch (\JsonException $e) {
             $this->logger->warning("Failed to parse SSE event data as JSON: {$e->getMessage()}");
         } catch (\Exception $e) {
             $this->logger->warning("Error processing SSE message: {$e->getMessage()}");
         }
     }
     
     /**
      * Converts raw JSON data to a JsonRpcMessage object.
      *
      * @param array<string|int, mixed> $data The decoded JSON data
      * @return JsonRpcMessage|null The converted message or null on error
      */
     private function convertToJsonRpcMessage(array $data): ?JsonRpcMessage {
         return $this->convertSingleMessage($data);
     }
     
     /**
      * Converts a single JSON-RPC message.
      *
      * @param array<string, mixed> $data The decoded JSON data
      * @return JsonRpcMessage|null The converted message or null on error
      */
     private function convertSingleMessage(array $data): ?JsonRpcMessage {
         // Validate JSON-RPC version
         if (!isset($data['jsonrpc']) || $data['jsonrpc'] !== '2.0') {
             $this->logger->warning('Invalid JSON-RPC version in SSE message');
             return null;
         }
         
         if (isset($data['method'])) {
             // Request or notification
            if (isset($data['id'])) {
                // Request
                $params = null;
                if (isset($data['params']) && is_array($data['params'])) {
                    $params = $this->parseRequestParams($data['params']);
                } elseif (isset($data['params'])) {
                    $params = $data['params'];
                }

                return new JsonRpcMessage(new JSONRPCRequest(
                    jsonrpc: '2.0',
                    id: new RequestId($data['id']),
                    method: $data['method'],
                    params: $params
                ));
            } else {
                // Notification
                $params = null;
                if (isset($data['params']) && is_array($data['params'])) {
                    $params = $this->parseNotificationParams($data['params']);
                } elseif (isset($data['params'])) {
                    $params = $data['params'];
                }

                return new JsonRpcMessage(new JSONRPCNotification(
                    jsonrpc: '2.0',
                    method: $data['method'],
                    params: $params
                ));
            }
         } elseif (isset($data['id'])) {
             // Response or error
             if (isset($data['error'])) {
                 // Error
                 $error = $data['error'];
                 return new JsonRpcMessage(new JSONRPCError(
                     jsonrpc: '2.0',
                     id: new RequestId($data['id']),
                     error: new JsonRpcErrorObject(
                         code: $error['code'],
                         message: $error['message'],
                         data: $error['data'] ?? null
                     )
                 ));
             } else {
                 // Response
                 return new JsonRpcMessage(new JSONRPCResponse(
                     jsonrpc: '2.0',
                     id: new RequestId($data['id']),
                     result: $data['result'] ?? null
                 ));
             }
         }
         
        $this->logger->warning('Invalid JSON-RPC message format in SSE event');
        return null;
    }

    /**
     * Parses notification parameters into a NotificationParams object.
     *
     * @param array<string, mixed> $params
     */
    private function parseNotificationParams(array $params): NotificationParams {
        $meta = isset($params['_meta']) && is_array($params['_meta'])
            ? $this->metaFromArray($params['_meta'])
            : null;

        $notificationParams = new NotificationParams($meta);
        foreach ($params as $key => $value) {
            if ($key !== '_meta') {
                $notificationParams->$key = $value;
            }
        }

        return $notificationParams;
    }

    /**
     * Parses request parameters into a RequestParams object.
     *
     * @param array<string, mixed> $params
     */
    private function parseRequestParams(array $params): RequestParams
    {
        $meta = isset($params['_meta']) && is_array($params['_meta'])
            ? $this->metaFromArray($params['_meta'])
            : null;

        $requestParams = new RequestParams($meta);
        foreach ($params as $key => $value) {
            if ($key !== '_meta') {
                $requestParams->$key = $value;
            }
        }

        return $requestParams;
    }

    /**
     * Helper to create a Meta object from an associative array.
     *
     * @param array<string, mixed> $metaArr
     */
    private function metaFromArray(array $metaArr): Meta {
        $meta = new Meta();
        foreach ($metaArr as $key => $value) {
            $meta->$key = $value;
        }
        return $meta;
    }
     
     /**
      * Receives the next available message from the SSE connection.
      * 
      * @return JsonRpcMessage|null The next message or null if none available
      */
     public function receiveMessage(): ?JsonRpcMessage {
         if (!$this->active) {
             return null;
         }
         
         if ($this->usingBackground) {
             // Background mode - read from IPC pipe
             return $this->receiveMessageFromBackground();
         } else {
             // Foreground mode - process cURL events
             return $this->receiveMessageFromForeground();
         }
     }
     
     /**
      * Receives a message from the background process via IPC.
      * 
      * @return JsonRpcMessage|null The next message or null if none available
      */
     private function receiveMessageFromBackground(): ?JsonRpcMessage {
         if ($this->ipcHandle === null) {
             return null;
         }

         // Drain the pipe before checking whether the child is still alive:
         // the helper writes its final frames (e.g. the decline report)
         // immediately before terminating, and a FIFO keeps written bytes
         // readable after the writer is gone.
         $frame = $this->readIpcFrame();
         if ($frame !== null) {
             return $this->handleIpcFrame($frame);
         }

         // Check if the background process is still running
         if ($this->backgroundPid !== null) {
             $result = pcntl_waitpid($this->backgroundPid, $status, WNOHANG);
             if ($result === $this->backgroundPid) {
                 if (pcntl_wifsignaled($status)) {
                     // The helper ends itself with SIGKILL (see
                     // terminateChildProcess()); this is the normal outcome.
                     $this->logger->debug('SSE background process ended (signal ' . pcntl_wtermsig($status) . ')');
                 } elseif (pcntl_wexitstatus($status) !== 0) {
                     $this->logger->warning('SSE background process exited with status: ' . pcntl_wexitstatus($status));
                 } else {
                     $this->logger->debug('SSE background process exited normally');
                 }
                 // Reaped: never signal this pid again (it may be recycled).
                 $this->backgroundPid = null;
                 $this->backgroundExited = true;
             }
         }

         if ($this->backgroundExited) {
             // One last drain for frames written between the read above and
             // the reap, then mark the stream ended.
             $frame = $this->readIpcFrame();
             if ($frame !== null) {
                 return $this->handleIpcFrame($frame);
             }
             $this->active = false;
         }

         return null;
     }
     
     /**
      * Receives a message from the foreground cURL connection.
      * 
      * @return JsonRpcMessage|null The next message or null if none available
      */
     private function receiveMessageFromForeground(): ?JsonRpcMessage {
         if ($this->curlHandle === null || $this->multiHandle === null) {
             return null;
         }
         
         // Process any pending cURL events
         curl_multi_exec($this->multiHandle, $running);
         
         // Check for cURL errors
         $info = curl_multi_info_read($this->multiHandle);
         if ($info !== false && $info['result'] !== CURLE_OK) {
             $error = curl_error($this->curlHandle);
             $this->logger->warning("SSE connection error: {$error}");
             $this->active = false;
             return null;
         }
         
         // Check if any messages were parsed during processing
         if (!empty($this->messageQueue)) {
             return array_shift($this->messageQueue);
         }
         
         return null;
     }
     
     /**
      * Checks if the SSE connection is active.
      * 
      * @return bool True if the connection is active, false otherwise
      */
     public function isActive(): bool {
         return $this->active;
     }
     
     /**
      * Gets the last event ID.
      * 
      * @return string|null The last event ID or null if none
      */
     public function getLastEventId(): ?string {
         return $this->lastEventId;
     }
     
     /**
      * Stops the SSE connection.
      */
     public function stop(): void {
         $this->logger->info("Stopping SSE connection");
         
         // Set inactive
         $this->active = false;
         
         if ($this->usingBackground) {
             // Clean up background resources
             $this->killBackgroundProcess();
             
             if ($this->ipcHandle !== null) {
                 fclose($this->ipcHandle);
                 $this->ipcHandle = null;
             }
             
             if ($this->ipcPath !== null && file_exists($this->ipcPath)) {
                 @unlink($this->ipcPath);
                 $this->ipcPath = null;
             }
         } else {
             // Clean up foreground resources
             if ($this->curlHandle !== null && $this->multiHandle !== null) {
                 curl_multi_remove_handle($this->multiHandle, $this->curlHandle);
                 curl_close($this->curlHandle);
                 curl_multi_close($this->multiHandle);
                 $this->curlHandle = null;
                 $this->multiHandle = null;
             }
         }
         
         // Clear any pending messages
         $this->messageQueue = [];
     }
     
     /**
      * Kills the background process if it's running.
      */
     private function killBackgroundProcess(): void {
         if ($this->backgroundPid !== null) {
             $this->logger->info("Terminating SSE background process (PID: {$this->backgroundPid})");
             
             // Try to terminate gracefully
             if (posix_kill($this->backgroundPid, SIGTERM)) {
                 // Wait briefly for graceful termination
                 usleep(100000); // 100ms
                 
                 // Force kill if still running
                 if (posix_kill($this->backgroundPid, 0)) {
                     posix_kill($this->backgroundPid, SIGKILL);
                 }
             }
             
             // Clean up zombie
             pcntl_waitpid($this->backgroundPid, $status, WNOHANG);
             $this->backgroundPid = null;
         }
     }
     
     /**
      * Destructor to ensure resources are cleaned up.
      */
     public function __destruct() {
         $this->stop();
     }
 }
 