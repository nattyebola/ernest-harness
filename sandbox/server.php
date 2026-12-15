<?php

declare(strict_types=1);

/*
 * Sandbox server: receives a bash command from the worker and runs it in a bubblewrap jail (App\Sandbox\Jail).
 *
 * Started by PHP's built-in server (php -S), with no framework nor Composer: the only classes loaded are the
 * harness ones mounted read-only (src/Sandbox, src/Workspace). Reachable only from the internal "sandbox" network
 * of compose.yaml (no published port, no egress).
 *
 * Every route but /health asks for the shared token (Authorization: Bearer <secrets/sandbox_token>): 401 without it.
 *
 * POST /bash {"root": "users/10", "conversation": "<uuid>|null", "command": "grep -rn TODO | head",
 *             "timezone"?: "Europe/Paris", "timeout"?: 30, "quota_bytes"?: 524288000, "session"?: false,
 *             "library"?: "_library|_shared/conversations/<uuid>-library|null"}
 *
 * "library": the folder shown read-only at /library/admin (the admins' documents, or an eval trial's own ones).
 * "session": true keeps a shell per conversation across commands (terminal protocol: one bash session per conversation, Jail::runInSession).
 *
 * POST /session/stop {"conversation": "<uuid>", "interrupt"?: false} stops that conversation's shell now (eval trial
 * over, conversation deleted) rather than after 10 minutes idle: {"stopped": true|false}. "interrupt": true kills it
 * without waiting for its running command (the user stopped the turn): that command's request answers at once.
 * GET  /health
 */

use App\Sandbox\Jail;
use App\Sandbox\JailBusy;
use App\Sandbox\JailRefusal;
use App\Workspace\PathGuard;

require __DIR__.'/autoload.php';

const WORKSPACE = '/workspace';
const TOKEN_FILE = '/run/secrets/sandbox_token';

// php -S stops a request after max_execution_time (30 s, the default without php.ini): as long as a command, so a command
// that reached its 30 s, or a request that waited for its conversation's lock, died with an HTML fatal error the
// worker could not read, before Jail could answer "timed out". Jail bounds a request itself
// (REQUEST_SECONDS, 80 s, under the worker client's 90 s): this limit is only the net above it.
set_time_limit((int) Jail::REQUEST_SECONDS + 5);

/**
 * @param array<string, mixed> $body
 */
function respond(int $status, array $body): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_INVALID_UTF8_SUBSTITUTE);
}

$uri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url(\is_string($uri) ? $uri : '/', \PHP_URL_PATH);
if ('GET' === $_SERVER['REQUEST_METHOD'] && '/health' === $path) {
    respond(200, ['status' => 'ok']);

    return;
}
// Every other route asks for the shared token: a Compose secret given to php, worker and the sandbox
// only, sent by the sandbox.client scoped client as a bearer token. No jail mounts /run: the model never reads it.
// Without the file, nothing is served (closed, never open).
$token = @file_get_contents(TOKEN_FILE);
$token = false === $token ? '' : trim($token);
if ('' === $token) {
    error_log('The sandbox token is missing ('.TOKEN_FILE.'): run bin/secrets, then docker compose up -d.');
    respond(503, ['error' => 'The sandbox token is missing.']);

    return;
}
$authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
if (!\is_string($authorization) || !hash_equals('Bearer '.$token, $authorization)) {
    respond(401, ['error' => 'Unauthenticated caller.']);

    return;
}
// Stops a conversation's persistent shell (eval trial over, conversation deleted, turn stopped by the user):
// {"conversation": uuid, "interrupt"?: bool}.
if ('POST' === $_SERVER['REQUEST_METHOD'] && '/session/stop' === $path) {
    try {
        $request = json_decode((string) file_get_contents('php://input'), true, 2, \JSON_THROW_ON_ERROR);
        $conversation = \is_array($request) ? $request['conversation'] ?? null : null;
        $interrupt = \is_array($request) ? $request['interrupt'] ?? false : false;
        if (!\is_string($conversation)) {
            throw new InvalidArgumentException('Invalid conversation.');
        }
        if (!\is_bool($interrupt)) {
            throw new InvalidArgumentException('Invalid interrupt.');
        }
        respond(200, ['stopped' => new Jail(WORKSPACE)->stopSessionOf($conversation, $interrupt)]);
    } catch (InvalidArgumentException|JsonException $e) {
        respond(400, ['error' => $e->getMessage()]);
    } catch (JailBusy $e) {
        respond(503, ['error' => $e->getMessage(), 'code' => $e->reason]);
    } catch (Throwable $e) {
        error_log((string) $e);
        respond(500, ['error' => 'Internal error of the sandbox.']);
    }

    return;
}
if ('POST' !== $_SERVER['REQUEST_METHOD'] || '/bash' !== $path) {
    respond(404, ['error' => 'Not found.']);

    return;
}

// The caller (the worker, authenticated above) is trusted, but the shape of each field is checked: a free-form "root" or "conversation"
// would be an escape.
try {
    $request = json_decode((string) file_get_contents('php://input'), true, 4, \JSON_THROW_ON_ERROR);
    if (!\is_array($request)) {
        throw new InvalidArgumentException('Invalid request.');
    }
    $root = $request['root'] ?? null;
    $conversation = $request['conversation'] ?? null;
    $command = $request['command'] ?? null;
    $timezone = $request['timezone'] ?? 'UTC';
    $timeout = $request['timeout'] ?? Jail::MAX_TIMEOUT;
    $quota = $request['quota_bytes'] ?? Jail::MAX_QUOTA;
    $session = $request['session'] ?? false;
    $library = $request['library'] ?? null;

    if (!\is_string($root) || 1 !== preg_match('#^(users/[0-9]{1,10}|_shared)$#', $root)) {
        throw new InvalidArgumentException('Invalid root.');
    }
    if (null !== $conversation && (!\is_string($conversation) || 1 !== preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $conversation))) {
        throw new InvalidArgumentException('Invalid conversation.');
    }
    if (null !== $library && (!\is_string($library) || 1 !== preg_match('#^(_library|_shared/conversations/[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}-library)\z#', $library))) {
        throw new InvalidArgumentException('Invalid library.');
    }
    if (!\is_string($command) || '' === trim($command) || \strlen($command) > 10_000 || str_contains($command, "\0")) {
        throw JailRefusal::invalidCommand();
    }
    if (!\is_string($timezone) || !\in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
        throw new InvalidArgumentException('Invalid time zone.');
    }
    // Lower than the defaults only (tests, a caller in a hurry): the jail clamps them to its maximums.
    if ((!\is_int($timeout) && !\is_float($timeout)) || $timeout < 1) {
        throw new InvalidArgumentException('Invalid timeout.');
    }
    if (!\is_int($quota) || $quota < 0) {
        throw new InvalidArgumentException('Invalid quota.');
    }
    if (!\is_bool($session) || ($session && null === $conversation)) {
        throw new InvalidArgumentException('Invalid session (a session follows a conversation).');
    }

    $jail = new Jail(WORKSPACE);
    $result = $session
        ? $jail->runInSession($root, $conversation, $command, $timezone, (float) $timeout, $quota, $library)
        : $jail->run($root, $conversation, $command, $timezone, (float) $timeout, $quota, $library);

    $directory = WORKSPACE.'/'.$root;
    // No host path, and no conversation id, may reach the model (bwrap's errors, /proc/self/mountinfo).
    // No NUL byte either (a binary file read with cat, find -print0): PostgreSQL refuses it in the history (text and
    // jsonb). It becomes U+FFFD, like the invalid UTF-8 that respond() substitutes.
    $clean = static function (string $output) use ($directory, $conversation, $library): string {
        if (null !== $library) {
            $output = str_replace(WORKSPACE.'/'.$library, Jail::LIBRARY_ADMIN, $output);
        }
        $output = str_replace('/srv/library', Jail::LIBRARY_ERNEST, $output);
        $output = str_replace([$directory.'/', $directory, "\0"], ['', '.', "\u{FFFD}"], $output);

        return null === $conversation ? $output : str_replace(PathGuard::CONVERSATIONS.'/'.$conversation, PathGuard::SCRATCH, $output);
    };

    respond(200, [
        'exit_code' => $result->command->exitCode,
        'stdout' => $clean($result->command->stdout),
        'stderr' => $clean($result->command->stderr),
        'truncated' => $result->command->truncated,
        'timed_out' => $result->command->timedOut,
        // Killed during the command: scratch/ went over quota (writes then blocked until files are deleted).
        'quota_stopped' => Jail::QUOTA === $result->command->stoppedBy,
        // Killed during the command: more processes than one jail may have.
        'processes_stopped' => Jail::PROCESSES === $result->command->stoppedBy,
        'scratch_bytes' => $result->scratchBytes,
        'quota_bytes' => $result->quotaBytes,
        'quota_exceeded' => $result->quotaExceeded(),
        'writes_blocked' => $result->writesBlocked,
        'session' => $result->session,
        // The persistent shell is gone (killed, or `exit`): the next command starts a fresh one.
        'session_ended' => $result->sessionEnded,
    ]);
} catch (JailRefusal $e) {
    // A refusal the model can act on: its code, told in the turn's language by the worker (RunCommand).
    respond(400, ['error' => $e->getMessage(), 'code' => $e->reason]);
} catch (InvalidArgumentException|JsonException $e) {
    respond(400, ['error' => $e->getMessage()]);
} catch (JailBusy $e) {
    respond(503, ['error' => $e->getMessage(), 'code' => $e->reason]);
} catch (Throwable $e) {
    error_log((string) $e);
    respond(500, ['error' => 'Internal error of the sandbox.']);
}
