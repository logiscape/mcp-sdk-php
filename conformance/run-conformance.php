<?php

/**
 * MCP Conformance Test Runner
 *
 * Orchestrates the official MCP conformance test suite against this SDK's
 * everything-server.php and everything-client.php implementations.
 *
 * One tool pin (package.json), one baseline (conformance-baseline.yml).
 * Since conformance 0.2.0 a run speaks exactly one spec revision's wire: a
 * run without --spec-version covers the latest release (2026-07-28, the
 * stateless lifecycle) plus the extension scenarios, and every earlier
 * revision needs its own run. The SDK speaks every revision from 2024-11-05
 * through 2026-07-28, so the gate is a matrix: each side (server, client) is
 * run once per spec revision the tool models (SPEC_VERSION_LEGS), all against
 * the same baseline. The tool only reports a baseline entry as stale when its
 * scenario or check demonstrably passes, so an entry for a scenario that one
 * leg does not run never trips that leg.
 *
 * Usage:
 *   php conformance/run-conformance.php                     # Server and client, every leg
 *   php conformance/run-conformance.php server              # Server, every leg
 *   php conformance/run-conformance.php client              # Client, every leg
 *   php conformance/run-conformance.php server <scenario>   # One server scenario
 *   php conformance/run-conformance.php client <scenario>   # One client scenario
 *   php conformance/run-conformance.php requirements        # Tier view: the frozen requirement sets
 *
 * A single scenario runs at the revision the tool picks for it (the latest
 * release when it applies there, otherwise the newest revision it applies
 * to) unless CONFORMANCE_SPEC_VERSION names one.
 *
 * Environment variables:
 *   CONFORMANCE_PORT            Port for the test server (default: 3000)
 *   CONFORMANCE_SPEC_VERSION    Run only this revision's leg, or run a single
 *                               scenario at this revision (e.g. 2025-11-25)
 *   CONFORMANCE_SERVER_SUITE    Server suite for each leg (default: "all"; options: all, active, pending, draft)
 *   CONFORMANCE_CLIENT_SUITE    Client suite for each leg (default: "all"; options: all, core, extensions, backcompat, auth, metadata, sep-835, draft)
 *   CONFORMANCE_CLIENT_TIMEOUT  Per-scenario client timeout in ms (default: 120000)
 *   CONFORMANCE_VERBOSE         Set to "true" for verbose output
 *
 * Prerequisites:
 *   - Node.js (for @modelcontextprotocol/conformance)
 *   - npm install (installs the pinned conformance tool)
 *   - composer install (PHP dependencies)
 *
 * Upgrading the conformance tool:
 *   - Update the version in package.json and run `npm install`
 *   - Re-check SPEC_VERSION_LEGS and REQUIREMENT_SETS against the new tool
 *     (`npx conformance list`, `npx conformance list --help`)
 *   - Re-curate conformance-baseline.yml from real runs
 */

declare(strict_types=1);

$port = (int) ($_SERVER['CONFORMANCE_PORT'] ?? getenv('CONFORMANCE_PORT') ?: '3000');
$verbose = ($_SERVER['CONFORMANCE_VERBOSE'] ?? getenv('CONFORMANCE_VERBOSE') ?: 'false') === 'true';
$specVersionFilter = $_SERVER['CONFORMANCE_SPEC_VERSION'] ?? getenv('CONFORMANCE_SPEC_VERSION') ?: null;

// Server and client have different suite namespaces, so each has its own
// env var. `all` is the default on both sides: it includes the scenarios the
// tool marks pending (its own reference fixture cannot pass them yet) and the
// extension scenarios, which this SDK implements and so gates on. Names are
// lowercased here because the tool lowercases --suite itself, and legArgs()
// must compare the same name the tool will use.
$serverSuite = strtolower($_SERVER['CONFORMANCE_SERVER_SUITE'] ?? getenv('CONFORMANCE_SERVER_SUITE') ?: 'all');
$clientSuite = strtolower($_SERVER['CONFORMANCE_CLIENT_SUITE'] ?? getenv('CONFORMANCE_CLIENT_SUITE') ?: 'all');
$clientTimeout = (int) ($_SERVER['CONFORMANCE_CLIENT_TIMEOUT'] ?? getenv('CONFORMANCE_CLIENT_TIMEOUT') ?: '120000');

// The spec revisions each side is run at, newest first: every dated revision
// the pinned tool models (it has no 2024-11-05 entry). The value is the
// --spec-version passed to the tool. The latest release runs WITHOUT
// --spec-version on purpose: only a version-less run includes the extension
// scenarios (Tasks, Skills, the client_credentials / enterprise-managed /
// DPoP / WIF auth profiles), which are off the spec timeline and run at the
// latest release's wire; a dated --spec-version leaves them out. At the next
// pin bump, check that the tool's latest release is still the key below.
const SPEC_VERSION_LEGS = [
    '2026-07-28' => null,
    '2025-11-25' => '2025-11-25',
    '2025-06-18' => '2025-06-18',
    '2025-03-26' => '2025-03-26',
];

// The frozen requirement sets the pinned tool ships (requirements/*.yaml):
// what each revision requires, as SEP-1730 tier scoring counts it. Only the
// scenarios a set requires decide its exit code; extension and
// added-after-release scenarios run and are reported as not scored.
const REQUIREMENT_SETS = ['2026-07-28', '2025-11-25'];

$conformanceDir = __DIR__;
$projectDir = dirname($conformanceDir);
$baseline = $conformanceDir . DIRECTORY_SEPARATOR . 'conformance-baseline.yml';
$serverScript = $conformanceDir . DIRECTORY_SEPARATOR . 'everything-server.php';
$clientScript = $conformanceDir . DIRECTORY_SEPARATOR . 'everything-client.php';
$phpBinary = PHP_BINARY;

// Track server process for cleanup
$serverProcess = null;

// Ensure server process is always stopped, even on fatal errors or Ctrl+C
register_shutdown_function(function () use (&$serverProcess) {
    stopServer($serverProcess);
});

if (function_exists('pcntl_signal')) {
    pcntl_signal(SIGINT, function () use (&$serverProcess) {
        stopServer($serverProcess);
        exit(130);
    });
    pcntl_signal(SIGTERM, function () use (&$serverProcess) {
        stopServer($serverProcess);
        exit(143);
    });
}

// --- Main ---

$mode = $argv[1] ?? 'all';
$scenario = $argv[2] ?? null;

if ($specVersionFilter !== null && !array_key_exists($specVersionFilter, SPEC_VERSION_LEGS)) {
    fwrite(STDERR, "ERROR: CONFORMANCE_SPEC_VERSION must be one of: " . implode(', ', array_keys(SPEC_VERSION_LEGS)) . "\n");
    exit(1);
}

chdir($projectDir);

$results = [];

switch ($mode) {
    case 'server':
        $conformanceCmd = resolveConformanceTool($projectDir, '@modelcontextprotocol' . DIRECTORY_SEPARATOR . 'conformance');
        if ($scenario !== null) {
            exit(runServerTests($port, singleScenarioArgs($conformanceCmd, 'server', $scenario, $specVersionFilter), $verbose, $baseline, $serverScript, $phpBinary, $conformanceCmd, $serverProcess));
        }
        $exitCode = runServerLegs($port, $serverSuite, $specVersionFilter, $verbose, $baseline, $serverScript, $phpBinary, $conformanceCmd, $serverProcess, $results);
        printLegSummary($results);
        exit($exitCode);

    case 'client':
        $conformanceCmd = resolveConformanceTool($projectDir, '@modelcontextprotocol' . DIRECTORY_SEPARATOR . 'conformance');
        if ($scenario !== null) {
            exit(runClientTests(singleScenarioArgs($conformanceCmd, 'client', $scenario, $specVersionFilter), $clientTimeout, $verbose, $baseline, $clientScript, $phpBinary, $conformanceCmd));
        }
        $exitCode = runClientLegs($clientSuite, $specVersionFilter, $clientTimeout, $verbose, $baseline, $clientScript, $phpBinary, $conformanceCmd, $results);
        printLegSummary($results);
        exit($exitCode);

    case 'all':
        $conformanceCmd = resolveConformanceTool($projectDir, '@modelcontextprotocol' . DIRECTORY_SEPARATOR . 'conformance');
        $serverExit = runServerLegs($port, $serverSuite, $specVersionFilter, $verbose, $baseline, $serverScript, $phpBinary, $conformanceCmd, $serverProcess, $results);
        $clientExit = runClientLegs($clientSuite, $specVersionFilter, $clientTimeout, $verbose, $baseline, $clientScript, $phpBinary, $conformanceCmd, $results);
        printLegSummary($results);
        exit($serverExit !== 0 ? $serverExit : $clientExit);

    case 'requirements':
        // No baseline here on purpose. The tool scores a requirement set on its
        // own terms (only required scenarios decide the exit code, a baselined
        // failure still counts against the set) and prints the not-scored
        // breakdown only on that path: with --expected-failures it exits
        // through the baseline check instead.
        $conformanceCmd = resolveConformanceTool($projectDir, '@modelcontextprotocol' . DIRECTORY_SEPARATOR . 'conformance');
        $exitCode = 0;
        foreach (REQUIREMENT_SETS as $revision) {
            $label = "requirements $revision";
            echo "\n=== Server conformance: $label ===\n";
            $results["server, $label"] = runServerTests($port, ['--requirements', $revision], $verbose, null, $serverScript, $phpBinary, $conformanceCmd, $serverProcess);
            echo "\n=== Client conformance: $label ===\n";
            $results["client, $label"] = runClientTests(['--requirements', $revision], $clientTimeout, $verbose, null, $clientScript, $phpBinary, $conformanceCmd);
        }
        foreach ($results as $code) {
            if ($code !== 0 && $exitCode === 0) {
                $exitCode = $code;
            }
        }
        printLegSummary($results);
        exit($exitCode);

    default:
        fwrite(STDERR, "Usage: php conformance/run-conformance.php [server|client|all|requirements] [scenario]\n");
        exit(1);
}

// --- Functions ---

/**
 * Resolve a locally-installed conformance tool (pinned in package.json) to a
 * shell-ready command. The entry script is read from the package's own
 * manifest and run through node, which avoids the platform-specific
 * node_modules/.bin shims (a .cmd wrapper on Windows).
 */
function resolveConformanceTool(string $projectDir, string $packageDirName): string
{
    $packageDir = $projectDir . DIRECTORY_SEPARATOR . 'node_modules' . DIRECTORY_SEPARATOR . $packageDirName;
    $manifestPath = $packageDir . DIRECTORY_SEPARATOR . 'package.json';
    if (!file_exists($manifestPath)) {
        fwrite(STDERR, "ERROR: Conformance tool not installed at node_modules/$packageDirName. Run 'npm install' first.\n");
        exit(1);
    }

    $manifest = json_decode((string) file_get_contents($manifestPath), true);
    $bin = $manifest['bin'] ?? null;
    $entry = is_array($bin) ? ($bin['conformance'] ?? reset($bin)) : $bin;
    if (!is_string($entry) || $entry === '') {
        fwrite(STDERR, "ERROR: Could not resolve the conformance entry script from $manifestPath.\n");
        exit(1);
    }

    $entryPath = $packageDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $entry);
    if (!file_exists($entryPath)) {
        fwrite(STDERR, "ERROR: Conformance entry script missing: $entryPath. Run 'npm install' first.\n");
        exit(1);
    }

    return 'node ' . escapeshellarg($entryPath);
}

function startServer(int $port, string $serverScript, string $phpBinary, &$serverProcess): void
{
    // Check for port conflicts, tolerating the brief window in which a
    // just-stopped server releases its socket. The leg matrix starts and
    // stops a server per leg back-to-back; even after stopServer() has
    // signalled the whole process tree, the OS may take a moment to free the
    // listening socket. Poll for a few seconds before giving up so a genuine
    // external conflict still fails, but our own teardown lag does not.
    $waited = 0;
    while (($conn = @fsockopen('localhost', $port, $errno, $errstr, 1)) !== false) {
        fclose($conn);
        if ($waited >= 5) {
            fwrite(STDERR, "ERROR: Port $port is already in use. Set CONFORMANCE_PORT to use a different port.\n");
            exit(1);
        }
        sleep(1);
        $waited++;
    }

    // Windows: PHP_CLI_SERVER_WORKERS is fork-based and POSIX-only, so a lone
    // built-in server can answer only one request at a time and the
    // concurrent-stream checks could never be exercised locally. Get the same
    // concurrency — with the same process isolation the POSIX forked workers
    // already impose — from several single-worker backends behind a
    // connection-level round-robin proxy (connection-proxy.js; Node is
    // already a hard dependency of the conformance tool). Everything the
    // scenarios share across requests is file-backed (sessions, subscription
    // bus, task store), so the shared-nothing topology is the one the SDK
    // targets in production.
    if (PHP_OS_FAMILY === 'Windows') {
        startWindowsMultiWorkerServer($port, $serverScript, $phpBinary, $serverProcess);
        return;
    }

    echo "Starting conformance test server on port $port...\n";

    // Pass argv as an array so proc_open launches PHP directly instead of
    // wrapping it in /bin/sh. On Linux CI the shell indirection can otherwise
    // hide the built-in server's worker grandchildren from cleanup.
    $cmd = [$phpBinary, '-S', "localhost:$port", $serverScript];
    $descriptors = [
        0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'],
        1 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'],
        2 => ['pipe', 'w'],
    ];

    // The subscriptions/listen scenarios hold an SSE stream open on one
    // request while a second concurrent tools/call triggers a change, and
    // server-sse-multiple-streams makes three parallel POSTs — a
    // single-worker built-in server would deadlock. On POSIX the built-in
    // server forks request workers; Windows never reaches this path (it took
    // the multi-process proxy branch above, since the env var is ignored
    // there).
    $env = getenv();
    $env['PHP_CLI_SERVER_WORKERS'] = $env['PHP_CLI_SERVER_WORKERS'] ?? '4';

    $serverProcess = proc_open($cmd, $descriptors, $pipes, null, $env);
    if (!is_resource($serverProcess)) {
        fwrite(STDERR, "ERROR: Failed to start PHP built-in server\n");
        exit(1);
    }

    $stderrPipe = $pipes[2];

    // Wait for server to be ready
    $maxWait = 30;
    for ($i = 0; $i < $maxWait; $i++) {
        $status = proc_get_status($serverProcess);
        if (!$status['running']) {
            $stderr = stream_get_contents($stderrPipe);
            fclose($stderrPipe);
            fwrite(STDERR, "ERROR: Server process exited unexpectedly\n");
            if ($stderr) {
                fwrite(STDERR, $stderr);
            }
            $serverProcess = null;
            exit(1);
        }

        $conn = @fsockopen('localhost', $port, $errno, $errstr, 1);
        if ($conn) {
            fclose($conn);
            fclose($stderrPipe);
            $pid = $status['pid'];
            echo "Server ready (PID $pid)\n";
            return;
        }

        sleep(1);
    }

    fclose($stderrPipe);
    fwrite(STDERR, "ERROR: Server failed to start on port $port after {$maxWait}s\n");
    stopServer($serverProcess);
    $serverProcess = null;
    exit(1);
}

function stopServer(&$serverProcess): void
{
    if ($serverProcess === null) {
        return;
    }

    // Windows multi-worker shape from startWindowsMultiWorkerServer():
    // ['proxy' => resource|null, 'backends' => resource[]]. Each entry is its
    // own process tree; taskkill /T covers any children.
    if (is_array($serverProcess)) {
        $procs = $serverProcess['backends'];
        if ($serverProcess['proxy'] !== null) {
            array_unshift($procs, $serverProcess['proxy']);
        }
        $serverProcess = null;

        echo "Stopping conformance test server (proxy + backends)...\n";
        foreach ($procs as $proc) {
            if (!is_resource($proc)) {
                continue;
            }
            $status = proc_get_status($proc);
            if ($status['running']) {
                exec("taskkill /F /T /PID {$status['pid']} 2>NUL");
            }
            proc_close($proc);
        }
        return;
    }

    if (!is_resource($serverProcess)) {
        return;
    }

    $status = proc_get_status($serverProcess);
    if ($status['running']) {
        $pid = $status['pid'];
        echo "Stopping conformance test server (PID $pid)...\n";

        // On Windows, proc_terminate sends taskkill which handles the process tree
        if (PHP_OS_FAMILY === 'Windows') {
            // Kill the process tree so child php-cgi workers are also stopped
            exec("taskkill /F /T /PID $pid 2>NUL", $output, $exitCode);
        } else {
            // PHP's built-in server in PHP_CLI_SERVER_WORKERS mode (set on
            // POSIX in startServer) forks workers that inherit and keep the
            // listening socket bound. proc_terminate signals ONLY the process
            // proc_open is tracking, so descendants can survive and hold the
            // port, causing the next startServer call to fail with "Port
            // already in use". Collect the full tree BEFORE terminating the
            // parent (afterwards children may reparent to init), then signal
            // every descendant as well as the tracked process.
            $descendants = posixDescendantPids($pid);

            proc_terminate($serverProcess, 15); // SIGTERM master
            foreach ($descendants as $descendant) {
                posixKill($descendant, 15);
            }

            // Give the tree a moment to exit gracefully, then SIGKILL any
            // straggler (harmless for already-exited PIDs).
            usleep(500_000);
            if (proc_get_status($serverProcess)['running']) {
                proc_terminate($serverProcess, 9); // SIGKILL master
            }
            foreach ($descendants as $descendant) {
                if (posixAlive($descendant)) {
                    posixKill($descendant, 9);
                }
            }
        }
    }

    proc_close($serverProcess);
    $serverProcess = null;
}

/**
 * Windows counterpart of the POSIX PHP_CLI_SERVER_WORKERS path: N
 * single-worker `php -S` backends on the ports directly above $port, with
 * conformance/connection-proxy.js relaying each inbound connection
 * round-robin on $port itself. $serverProcess receives
 * ['proxy' => resource|null, 'backends' => resource[]] — populated as the
 * processes start, so the shutdown handler can tear down a half-built set.
 */
function startWindowsMultiWorkerServer(int $port, string $serverScript, string $phpBinary, &$serverProcess): void
{
    $workerCount = max(1, (int) (getenv('PHP_CLI_SERVER_WORKERS') ?: 4));
    $backendPorts = range($port + 1, $port + $workerCount);

    echo "Starting conformance test server on port $port ($workerCount Windows backends behind connection-proxy.js)...\n";

    $serverProcess = ['proxy' => null, 'backends' => []];

    foreach ($backendPorts as $backendPort) {
        // Tolerate our own teardown lag, exactly like the $port check in
        // startServer(): the leg matrix restarts the server per leg
        // back-to-back and the OS may take a moment to free each socket.
        $waited = 0;
        while (($conn = @fsockopen('127.0.0.1', $backendPort, $errno, $errstr, 1)) !== false) {
            fclose($conn);
            if ($waited >= 5) {
                fwrite(STDERR, "ERROR: Backend port $backendPort is already in use. Set CONFORMANCE_PORT to move the whole port block.\n");
                stopServer($serverProcess);
                exit(1);
            }
            sleep(1);
            $waited++;
        }

        $serverProcess['backends'][] = windowsSpawnAndAwait(
            [$phpBinary, '-S', "127.0.0.1:$backendPort", $serverScript],
            $backendPort,
            "PHP backend on port $backendPort",
            $serverProcess
        );
    }

    $proxyScript = __DIR__ . DIRECTORY_SEPARATOR . 'connection-proxy.js';
    $serverProcess['proxy'] = windowsSpawnAndAwait(
        array_merge(['node', $proxyScript, (string) $port], array_map('strval', $backendPorts)),
        $port,
        'connection proxy (is Node.js on PATH?)',
        $serverProcess
    );

    echo 'Server ready (proxy on ' . $port . ' -> backends ' . implode(', ', $backendPorts) . ")\n";
}

/**
 * Start one process of the Windows multi-worker set and wait until its port
 * accepts connections. Mirrors the POSIX startServer() readiness loop: stderr
 * is piped for startup diagnostics and closed once the port is live (the
 * built-in server's request log keeps writing harmlessly afterwards, exactly
 * as on the single-server path). On failure, everything already recorded in
 * $serverProcess is stopped and the runner exits.
 *
 * @param list<string> $cmd
 * @return resource
 */
function windowsSpawnAndAwait(array $cmd, int $port, string $what, array &$serverProcess)
{
    $descriptors = [
        0 => ['file', 'NUL', 'r'],
        1 => ['file', 'NUL', 'w'],
        2 => ['pipe', 'w'],
    ];

    $proc = proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($proc)) {
        fwrite(STDERR, "ERROR: Failed to start $what\n");
        stopServer($serverProcess);
        exit(1);
    }
    $stderrPipe = $pipes[2];

    for ($i = 0; $i < 30; $i++) {
        $status = proc_get_status($proc);
        if (!$status['running']) {
            $stderr = stream_get_contents($stderrPipe);
            fclose($stderrPipe);
            proc_close($proc);
            fwrite(STDERR, "ERROR: $what exited unexpectedly\n");
            if ($stderr) {
                fwrite(STDERR, $stderr);
            }
            stopServer($serverProcess);
            exit(1);
        }

        $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 1);
        if ($conn) {
            fclose($conn);
            fclose($stderrPipe);
            return $proc;
        }

        sleep(1);
    }

    fclose($stderrPipe);
    fwrite(STDERR, "ERROR: $what failed to accept connections on port $port after 30s\n");
    exec('taskkill /F /T /PID ' . proc_get_status($proc)['pid'] . ' 2>NUL');
    proc_close($proc);
    stopServer($serverProcess);
    exit(1);
}

/**
 * Best-effort list of every descendant PID of $pid on POSIX. This covers both
 * the PHP built-in server's worker children and any shell/process wrapper that
 * may exist on a particular PHP/OS combination.
 *
 * @return list<int>
 */
function posixDescendantPids(int $pid): array
{
    if (PHP_OS_FAMILY === 'Windows' || $pid <= 1) {
        return [];
    }

    $descendants = [];
    $queue = [$pid];

    while ($queue !== []) {
        $current = array_shift($queue);
        foreach (posixChildPids($current) as $child) {
            if (isset($descendants[$child])) {
                continue;
            }
            $descendants[$child] = $child;
            $queue[] = $child;
        }
    }

    // Kill deepest descendants first so workers are signalled before parents
    // reparent them during shutdown.
    return array_reverse(array_values($descendants));
}

/**
 * Best-effort list of direct child PIDs for a POSIX process.
 *
 * @return list<int>
 */
function posixChildPids(int $pid): array
{
    $raw = @file_get_contents("/proc/$pid/task/$pid/children");
    if (!is_string($raw) || trim($raw) === '') {
        $raw = @shell_exec('pgrep -P ' . $pid . ' 2>/dev/null');
    }
    if (!is_string($raw) || trim($raw) === '') {
        return [];
    }

    $pids = [];
    foreach (preg_split('/\s+/', trim($raw)) ?: [] as $token) {
        if ($token !== '' && ctype_digit($token)) {
            $pids[] = (int) $token;
        }
    }

    return $pids;
}

/**
 * Send a signal to a POSIX PID, preferring ext-posix and falling back to the
 * `kill` utility. Best-effort: signalling an already-dead PID is ignored.
 */
function posixKill(int $pid, int $signal): void
{
    if ($pid <= 1) {
        return;
    }
    if (function_exists('posix_kill')) {
        @posix_kill($pid, $signal);
        return;
    }
    @exec('kill -' . (int) $signal . ' ' . $pid . ' 2>/dev/null');
}

/**
 * Whether a POSIX PID is still alive (signal 0 is a liveness probe, not a
 * delivered signal). False when the process is gone or cannot be probed.
 */
function posixAlive(int $pid): bool
{
    if ($pid <= 1) {
        return false;
    }
    if (function_exists('posix_kill')) {
        return @posix_kill($pid, 0);
    }
    @exec('kill -0 ' . $pid . ' 2>/dev/null', $output, $code);
    return $code === 0;
}

/**
 * The tool arguments for one named scenario.
 *
 * Without CONFORMANCE_SPEC_VERSION the tool picks the revision itself: the
 * latest release when the scenario applies there, otherwise the newest
 * revision it applies to. With it, the run honors exactly that revision:
 *
 *   - A dated older revision becomes `--spec-version X`.
 *   - The latest release (mapped to null in SPEC_VERSION_LEGS) needs two
 *     cases. An extension scenario runs version-less, because a dated
 *     `--spec-version` makes the tool skip it, and extension scenarios run
 *     at the latest release's wire anyway. Any other scenario gets the
 *     explicit `--spec-version`: version-less, the tool would quietly run a
 *     legacy-only scenario at an older revision instead. Explicit, it
 *     reports the scenario as SKIPPED (not applicable at that revision).
 *
 * @param 'server'|'client' $side
 * @return list<string>
 */
function singleScenarioArgs(string $conformanceCmd, string $side, string $scenario, ?string $specVersion): array
{
    $args = ['--scenario', $scenario];
    if ($specVersion === null) {
        return $args;
    }
    // array_key_exists, not ??: the latest release maps to null on purpose,
    // and ?? would treat that null as missing.
    $toolVersion = array_key_exists($specVersion, SPEC_VERSION_LEGS)
        ? SPEC_VERSION_LEGS[$specVersion]
        : $specVersion;
    if ($toolVersion === null) {
        if (isExtensionScenario($conformanceCmd, $side, $scenario)) {
            return $args;
        }
        $toolVersion = $specVersion;
    }
    return [...$args, '--spec-version', $toolVersion];
}

/**
 * Whether the pinned tool tags a scenario as an extension scenario (off the
 * spec timeline), read from its `list` output (`  - <name> [extension]`). If
 * the listing cannot be read, the answer is false, so the caller passes an
 * explicit `--spec-version`: at worst the tool skips the scenario visibly,
 * never runs it at the wrong revision.
 *
 * @param 'server'|'client' $side
 */
function isExtensionScenario(string $conformanceCmd, string $side, string $scenario): bool
{
    exec($conformanceCmd . ' list --' . $side . ' 2>&1', $output, $exitCode);
    if ($exitCode !== 0) {
        return false;
    }
    $pattern = '/^\s*-\s+' . preg_quote($scenario, '/') . '\s+\[extension\]\s*$/';
    foreach ($output as $line) {
        if (preg_match($pattern, $line) === 1) {
            return true;
        }
    }
    return false;
}

/**
 * The legs to run: every entry of SPEC_VERSION_LEGS, or only the one named by
 * CONFORMANCE_SPEC_VERSION.
 *
 * @return array<string, string|null>
 */
function selectedLegs(?string $specVersionFilter): array
{
    if ($specVersionFilter === null) {
        return SPEC_VERSION_LEGS;
    }
    return [$specVersionFilter => SPEC_VERSION_LEGS[$specVersionFilter]];
}

/**
 * The tool arguments for one leg of the matrix.
 *
 * A dated leg passes `--spec-version`. The latest-release leg (null in
 * SPEC_VERSION_LEGS) runs version-less so the extension scenarios are
 * included, but only for a suite where that is safe. Version-less, the
 * tool retargets a suite with nothing at the latest release (and no
 * extension scenarios) to whatever older revision its scenarios live at,
 * such as client `backcompat` to 2025-03-26, and the leg would then report
 * that revision's results under the latest release's label. Two suites can
 * never be retargeted: `all`, which always holds latest-release scenarios,
 * and client `extensions`, which holds only extension scenarios. Every
 * other suite gets an explicit `--spec-version`, which keeps the leg on the
 * latest release but drops that suite's extension scenarios; a note says so.
 *
 * @param 'server'|'client' $side
 * @return list<string>
 */
function legArgs(string $side, string $suite, string $label, ?string $toolVersion): array
{
    $args = ['--suite', $suite];
    if ($toolVersion !== null) {
        return [...$args, '--spec-version', $toolVersion];
    }
    if ($suite === 'all' || ($side === 'client' && $suite === 'extensions')) {
        return $args;
    }
    echo "Note: suite '$suite' runs this leg with an explicit --spec-version $label, so the tool cannot retarget it to an older revision. Extension scenarios run on this leg only with the suite 'all'" . ($side === 'client' ? " or 'extensions'" : '') . ".\n";
    return [...$args, '--spec-version', $label];
}

/**
 * Run the server side at every selected revision. A fresh server is started
 * for each leg so no file-backed state (sessions, task store, subscription
 * bus) carries from one leg into the next. Every leg runs even after one
 * fails; the first non-zero exit code is returned.
 *
 * @param array<string, int> $results Exit code per leg, appended to
 */
function runServerLegs(
    int $port,
    string $suite,
    ?string $specVersionFilter,
    bool $verbose,
    string $baseline,
    string $serverScript,
    string $phpBinary,
    string $conformanceCmd,
    &$serverProcess,
    array &$results
): int {
    $exitCode = 0;
    foreach (selectedLegs($specVersionFilter) as $label => $toolVersion) {
        echo "\n=== Server conformance: $label (suite: $suite) ===\n";
        $args = legArgs('server', $suite, $label, $toolVersion);
        $legExit = runServerTests($port, $args, $verbose, $baseline, $serverScript, $phpBinary, $conformanceCmd, $serverProcess);
        $results["server, $label"] = $legExit;
        if ($legExit !== 0 && $exitCode === 0) {
            $exitCode = $legExit;
        }
    }
    return $exitCode;
}

/**
 * Run the client side at every selected revision. Every leg runs even after
 * one fails; the first non-zero exit code is returned.
 *
 * @param array<string, int> $results Exit code per leg, appended to
 */
function runClientLegs(
    string $suite,
    ?string $specVersionFilter,
    int $timeout,
    bool $verbose,
    string $baseline,
    string $clientScript,
    string $phpBinary,
    string $conformanceCmd,
    array &$results
): int {
    $exitCode = 0;
    foreach (selectedLegs($specVersionFilter) as $label => $toolVersion) {
        echo "\n=== Client conformance: $label (suite: $suite) ===\n";
        $args = legArgs('client', $suite, $label, $toolVersion);
        $legExit = runClientTests($args, $timeout, $verbose, $baseline, $clientScript, $phpBinary, $conformanceCmd);
        $results["client, $label"] = $legExit;
        if ($legExit !== 0 && $exitCode === 0) {
            $exitCode = $legExit;
        }
    }
    return $exitCode;
}

/**
 * One server run of the tool: start everything-server.php, run the tool with
 * the given selection arguments (--suite / --spec-version / --scenario /
 * --requirements), stop the server. A null $baseline omits --expected-failures.
 *
 * @param list<string> $selection
 */
function runServerTests(
    int $port,
    array $selection,
    bool $verbose,
    ?string $baseline,
    string $serverScript,
    string $phpBinary,
    string $conformanceCmd,
    &$serverProcess
): int {
    startServer($port, $serverScript, $phpBinary, $serverProcess);

    $cmd = sprintf(
        '%s server --url %s',
        $conformanceCmd,
        escapeshellarg("http://localhost:$port")
    );
    if ($baseline !== null) {
        $cmd .= ' --expected-failures ' . escapeshellarg($baseline);
    }
    foreach ($selection as $arg) {
        $cmd .= ' ' . escapeshellarg($arg);
    }
    if ($verbose) {
        $cmd .= ' --verbose';
    }

    passthru($cmd, $exitCode);

    stopServer($serverProcess);

    return $exitCode;
}

/**
 * One client run of the tool: the tool starts its own mock server per
 * scenario and spawns everything-client.php against it. A null $baseline
 * omits --expected-failures.
 *
 * @param list<string> $selection
 */
function runClientTests(
    array $selection,
    int $timeout,
    bool $verbose,
    ?string $baseline,
    string $clientScript,
    string $phpBinary,
    string $conformanceCmd
): int {
    // Build the command string that the conformance tool will execute.
    // Do not escapeshellarg the individual parts — the whole string gets
    // escaped once when passed as --command to the conformance tool below.
    $clientCommand = "$phpBinary $clientScript";

    $cmd = sprintf(
        '%s client --command %s --timeout %d',
        $conformanceCmd,
        escapeshellarg($clientCommand),
        $timeout
    );
    if ($baseline !== null) {
        $cmd .= ' --expected-failures ' . escapeshellarg($baseline);
    }
    foreach ($selection as $arg) {
        $cmd .= ' ' . escapeshellarg($arg);
    }
    if ($verbose) {
        $cmd .= ' --verbose';
    }

    passthru($cmd, $exitCode);

    return $exitCode;
}

/**
 * Print one line per leg, so a failure deep in a long matrix run is easy to
 * find. Skipped when only a single leg ran.
 *
 * @param array<string, int> $results
 */
function printLegSummary(array $results): void
{
    if (count($results) < 2) {
        return;
    }
    echo "\n=== Conformance legs ===\n";
    foreach ($results as $leg => $code) {
        echo ($code === 0 ? '  PASS  ' : "  FAIL  ") . $leg . ($code === 0 ? '' : " (exit $code)") . "\n";
    }
}
