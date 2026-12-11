<?php

declare(strict_types=1);

/*
 * Watches a session's scratch/ between its commands (App\Sandbox\SessionWatch), started by Jail::startSession() outside
 * the jail, detached (setsid). Arguments: the session's directory, its scratch/, the pid of its outer bwrap.
 */

use App\Sandbox\SessionWatch;

require __DIR__.'/autoload.php';

$arguments = $_SERVER['argv'] ?? [];
if (!\is_array($arguments) || 4 !== \count($arguments) || !\is_string($arguments[1] ?? null) || !\is_string($arguments[2] ?? null) || !\is_string($arguments[3] ?? null) || 1 !== preg_match('/^[1-9]\d*$/', $arguments[3])) {
    fwrite(\STDERR, "Usage: watch.php <session directory> <scratch> <pid>\n");
    exit(1);
}

new SessionWatch($arguments[1], $arguments[2], (int) $arguments[3])->run();
