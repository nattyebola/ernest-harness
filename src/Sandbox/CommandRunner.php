<?php

declare(strict_types=1);

namespace App\Sandbox;

/**
 * Runs a validated command, without a shell, with a bounded timeout and output size.
 *
 * Plain PHP (runs in the sandbox). proc_open receives an array: direct execution (execvp), no string
 * is ever interpreted by /bin/sh, so neither ";", nor "$( )", nor redirection is possible.
 */
final readonly class CommandRunner
{
    public function __construct(
        private float $timeout = 10.0,
        private int $maxBytes = 100_000,
    ) {
    }

    /**
     * @param non-empty-list<string>     $argv
     * @param array<int, string>         $inputs  extra file descriptors (fd >= 3) the command reads, each fed this data
     *                                            then closed (bwrap reads its arguments and its seccomp filter that way)
     * @param (\Closure(): ?string)|null $watch   called about every $watchInterval seconds while the command runs;
     *                                            a reason kills it (CommandResult::$stoppedBy)
     * @param array<int, string>         $outputs extra file descriptors (fd >= 3) the command writes, each appended to
     *                                            this file (bwrap's --json-status-fd)
     */
    public function run(array $argv, string $cwd, array $inputs = [], ?\Closure $watch = null, float $watchInterval = 1.0, array $outputs = []): CommandResult
    {
        $descriptors = [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        foreach (array_keys($inputs) as $fd) {
            if ($fd < 3) {
                throw new \InvalidArgumentException('Extra inputs start at file descriptor 3.');
            }
            $descriptors[$fd] = ['pipe', 'r'];
        }
        foreach ($outputs as $fd => $file) {
            if ($fd < 3 || isset($descriptors[$fd])) {
                throw new \InvalidArgumentException('Extra outputs start at file descriptor 3, apart from the inputs.');
            }
            $descriptors[$fd] = ['file', $file, 'a'];
        }
        // Minimal environment: nothing from the container leaks to the command (and there is no secret anyway).
        $process = proc_open($argv, $descriptors, $pipes, $cwd, ['PATH' => '/usr/local/bin:/usr/bin:/bin', 'LC_ALL' => 'C.UTF-8']);
        if (!\is_resource($process)) {
            throw new \RuntimeException('Cannot start the command.');
        }
        // Written before reading the output: bwrap reads these first, before it runs anything that could fill
        // stdout. A write error (the command exited early) is ignored: its exit code and stderr tell why.
        foreach ($inputs as $fd => $data) {
            @fwrite($pipes[$fd], $data);
            fclose($pipes[$fd]);
        }

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $output = [1 => '', 2 => ''];
        $truncated = false;
        $timedOut = false;
        $stoppedBy = null;
        $deadline = microtime(true) + $this->timeout;
        $nextWatch = microtime(true) + $watchInterval;

        // Both streams are read in parallel until they close: reading one after the other can block
        // if the command fills the other's buffer.
        $open = [1 => $pipes[1], 2 => $pipes[2]];
        while ([] !== $open) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                $timedOut = true;
                break;
            }
            $read = array_values($open);
            $write = $except = null;
            if (false === stream_select($read, $write, $except, 0, (int) min(200_000, $remaining * 1_000_000))) {
                break;
            }
            foreach ($open as $fd => $pipe) {
                $chunk = fread($pipe, 8192);
                if (false !== $chunk && '' !== $chunk) {
                    $output[$fd] .= $chunk;
                }
                if (feof($pipe)) {
                    unset($open[$fd]);
                }
            }
            if (\strlen($output[1]) + \strlen($output[2]) > $this->maxBytes) {
                $truncated = true;
                break;
            }
            if ($watch instanceof \Closure && microtime(true) >= $nextWatch) {
                $stoppedBy = $watch();
                if (null !== $stoppedBy) {
                    break;
                }
                $nextWatch = microtime(true) + $watchInterval;
            }
        }
        $stopped = null !== $stoppedBy;

        if ($timedOut || $truncated || $stopped) {
            proc_terminate($process, 9);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        return new CommandResult(
            $timedOut || $truncated || $stopped ? -1 : $exitCode,
            substr($output[1], 0, $this->maxBytes),
            substr($output[2], 0, $this->maxBytes),
            $truncated,
            $timedOut,
            $stoppedBy,
        );
    }
}
