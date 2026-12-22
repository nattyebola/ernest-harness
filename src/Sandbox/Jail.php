<?php

declare(strict_types=1);

namespace App\Sandbox;

use App\Workspace\PathGuard;

/**
 * Runs a bash command written by the model in a bubblewrap jail (docs/architecture/sandbox.md).
 * Plain PHP (runs in the sandbox, under gVisor).
 *
 * What the command sees, at /work: the account's files read-only, its conversation's work directory as scratch/
 * (the only place it can write), nothing of other conversations, other accounts, the network or the harness; and at
 * /library, outside the account, the reference documents, read-only (App\Workspace\Library).
 * The account is bound whole, an empty tmpfs over its conversations/ and the work directory over an empty scratch/
 * left on the disk as its mount point (bound entry by entry, any change at the top of the account would restart every
 * session).
 *
 * Limits: rlimits set by prlimit (memory per process, CPU time; file size inside the jail), a tmpfs /tmp and a small
 * /dev/shm (every other mount bwrap makes is read-only: it would have the container's memory for only limit), a
 * wall-clock timeout, a quota on scratch/ and a number of processes per jail, both watched during each command.
 *
 * Two locks. Starting and stopping a jail take the sandbox's lock: under gVisor, jails
 * started together sometimes fail to set up their network namespace (3 out of 90, six at a time). A command
 * sent to a session already started only takes its conversation's lock, always before the sandbox's one: commands of
 * different conversations run side by side.
 */
final readonly class Jail
{
    public const string HOME = '/work';
    /** The reference documents: those shipped with the harness, and those the caller names (the admins'). */
    public const string LIBRARY_ERNEST = '/library/ernest';
    public const string LIBRARY_ADMIN = '/library/admin';
    public const float MAX_TIMEOUT = 30.0;
    public const int MAX_QUOTA = 500 * 1024 * 1024;
    /** Processes of one jail at most, counted in its process tree during each command. */
    public const int MAX_PROCESSES = 64;
    /** Live sessions at most: over it, the least recently used idle one is stopped (debt X2). */
    public const int MAX_SESSIONS = 16;
    /** Reasons a command is killed by the watch (CommandResult::$stoppedBy). */
    public const string QUOTA = 'quota';
    public const string PROCESSES = 'processes';
    /** Every entry of scratch/ counts at least one block: a million empty files is not free either. */
    private const int BLOCK = 4096;
    /** A session nobody used for this long is stopped (its jail, its background jobs). */
    public const int SESSION_IDLE_SECONDS = 600;
    /**
     * How long a conversation's ".seen" marker outlives its last command: a session started again within it is
     * "restarted", and the model told its state is gone (debt X2). Past it, the next start is silent.
     */
    private const int SEEN_SECONDS = 86_400;
    /**
     * Hard CPU limit of a session's shell over its whole life. The soft limit
     * is raised before each command to what the shell already used + MAX_TIMEOUT, so the shell's own CPU no longer adds
     * up across commands, and what a command starts inherits about MAX_TIMEOUT. A command may raise its soft limit up
     * to this value itself: a background job then gets this much CPU at most.
     */
    public const int SESSION_CPU_SECONDS = 300;
    /** Written by the session's shell once bwrap has set the whole jail up: the end of a start. */
    private const string READY = "\x1eready\x1e\n";
    /**
     * The persistent shell: reads "nonce NUL command NUL" from its standard input (a FIFO), runs each command with eval
     * in the same shell (cd, variables and functions persist) and stdin closed (a command reading stdin would swallow
     * the next one), then prints a marker with the nonce and the exit code on stdout.
     * Before each command, the CPU soft limit becomes the shell's used CPU (utime + stime, fields 14 and 15 of
     * /proc/$$/stat, in ticks of 1/100 s on Linux) + 30 s, or the hard limit once that is passed; read without a fork,
     * split on spaces whatever IFS the model's commands left, and 0 for a field missing even so (set -u).
     */
    private const string SESSION_LOOP = <<<'SH'
        trap "" XFSZ
        printf "\036ready\036\n"
        while IFS= read -r -d "" __nonce && IFS= read -r -d "" __command; do
          IFS=" " read -r -a __stat < /proc/$$/stat
          ulimit -S -t $(( (${__stat[13]:-0} + ${__stat[14]:-0} + 99) / 100 + 30 )) 2>/dev/null || ulimit -S -t hard 2>/dev/null
          eval "$__command" </dev/null
          printf "\n\036%s %d\036\n" "$__nonce" "$?"
        done
        SH;
    /** The parts of the container's filesystem the command needs, read-only. /usr/local holds php. */
    private const array SYSTEM = ['/usr', '/bin', '/sbin', '/lib', '/etc'];
    /** Seconds between two calls of the watch during a command. */
    private const float WATCH_INTERVAL = 0.1;
    /**
     * One request's whole time in the jail, lock waits included: under the 90 s after
     * which the worker's HTTP client gives up (sandbox.client, config/packages/framework.yaml), so that a command that
     * ran is never reported as "the sandbox does not answer". Each wait takes what remains.
     */
    public const float REQUEST_SECONDS = 80.0;
    /** The longest start of a session's jail (until the shell's ready marker). */
    private const float START_SECONDS = 5.0;
    /** Kept for stopping a jail after its command (time, output, quota, processes): past it, killed without the lock. */
    private const float STOP_SECONDS = 5.0;

    public function __construct(
        private string $workspace = '/workspace',
        // Address space per process (prlimit --as): 512 MB, the least that imports numpy, pandas and
        // matplotlib (MemoryError at 256 MB).
        private int $memoryBytes = 512 * 1024 * 1024,
        private int $tmpBytes = 64 * 1024 * 1024,
        // Python's multiprocessing keeps its locks there (a few bytes each): small, as 16 live jails may fill theirs.
        private int $shmBytes = 16 * 1024 * 1024,
        private int $fileBytes = 100 * 1024 * 1024,
        // Processes of one jail, counted in its process tree while a command runs: over this, the jail is killed.
        private int $processes = self::MAX_PROCESSES,
        // RLIMIT_NPROC counts every process of the sandbox's single account (every jail and php -S): the sum of the
        // jails' shares, so that one jail cannot take another's (debt X3).
        private int $sharedProcesses = self::MAX_PROCESSES * self::MAX_SESSIONS,
        private int $maxSessions = self::MAX_SESSIONS,
        private int $maxOutputBytes = 100_000,
        // The sandbox's lock: starting and stopping a jail.
        private string $lockFile = '/tmp/jail.lock',
        // Persistent shells (runInSession), one directory per conversation (FIFO in, files out, pid, bwrap's status)
        // next to its lock file <conversation>.lock.
        private string $sessions = '/tmp/sessions',
        // Longer than a whole command: a second request waits for the first one instead of failing.
        private float $lockWait = self::MAX_TIMEOUT + 10.0,
        // Tests shorten it; the sandbox keeps REQUEST_SECONDS.
        private float $requestSeconds = self::REQUEST_SECONDS,
        // The documents shipped with the harness (library/ of the repository, mounted by compose.yaml).
        private string $shippedLibrary = '/srv/library',
    ) {
    }

    /**
     * One jail for one command, under the sandbox's lock from start to end (no conversation: rare).
     *
     * @param string      $root         "users/<id>" or "_shared", relative to the workspace (validated by the caller)
     * @param string|null $conversation conversation id (validated by the caller); null: no scratch/, nothing writable
     * @param string      $timezone     a valid identifier (validated by the caller)
     * @param string|null $library      the admins' documents, relative to the workspace (validated by the caller)
     */
    public function run(string $root, ?string $conversation, string $command, string $timezone = 'UTC', float $timeout = self::MAX_TIMEOUT, int $quotaBytes = self::MAX_QUOTA, ?string $library = null): JailResult
    {
        $rootDirectory = $this->workspace.'/'.$root;
        if (is_link($rootDirectory) || !is_dir($rootDirectory)) {
            throw new \InvalidArgumentException('Workspace not found.');
        }
        $scratch = $this->prepareAccount($rootDirectory, $conversation);
        $timeout = min($timeout, self::MAX_TIMEOUT);
        $quotaBytes = min($quotaBytes, self::MAX_QUOTA);

        // The whole command runs under the lock: the wait leaves it its time.
        $lock = $this->lock($this->lockFile, microtime(true) + $this->requestSeconds - $timeout);
        $status = tempnam(sys_get_temp_dir(), 'jail-status-');
        if (false === $status) {
            $this->unlock($lock);
            throw new \RuntimeException('Cannot create the jail status file.');
        }
        try {
            $writesBlocked = self::usage($scratch, $quotaBytes) > $quotaBytes;
            $argv = [
                'prlimit',
                '--as='.$this->memoryBytes,
                '--nproc='.$this->sharedProcesses,
                '--cpu='.(int) ceil($timeout),
                '--core=0',
                '--',
                // --args 3: bwrap's arguments come through a pipe, NUL-separated: neither the account nor the
                // conversation id shows in the command line (/proc/1/cmdline, ps) inside the jail. --json-status-fd 5:
                // the jail's first process (child-pid), for the watch (not inherited by the jail).
                'bwrap', '--args', '3', '--seccomp', '4', '--json-status-fd', '5',
                // The file size limit is set inside the jail: at 0, bwrap itself was killed (SIGXFSZ) while setting
                // up the jail under gVisor. Over quota, nothing can grow any more, but rm still works: the model can
                // make room by itself. Hard limit too: the command cannot raise it back.
                'prlimit', '--fsize='.($writesBlocked ? 0 : $this->fileBytes), '--',
                // SIGXFSZ ignored, and inherited as ignored by everything the command starts: a write past the limit
                // fails with "File too large" instead of killing the shell, so the rest of the command still runs.
                'bash', '-c', 'trap "" XFSZ; exec bash -c "$1"', 'bash', $command,
            ];
            $arguments = implode("\0", $this->arguments($rootDirectory, $scratch, $timezone, $library))."\0";
            // Checked during the command too: between two commands only, one archive bomb or `yes > f$i` loop could
            // write gigabytes to the host's disk within the timeout. Overshoot: what the command writes before the next
            // check (archive bomb under gVisor: 88 to 270 MB past the quota), once: the next commands run
            // with writes blocked until files are deleted. A check stops counting as soon as it passes the quota.
            $watch = $this->watch(null === $scratch || $writesBlocked ? null : $scratch, $quotaBytes, $status);
            $result = new CommandRunner($timeout, $this->maxOutputBytes)->run($argv, '/', [3 => $arguments, 4 => JailFilter::program()], $watch, self::WATCH_INTERVAL, [5 => $status]);

            return new JailResult($result, self::usage($scratch, $quotaBytes), $quotaBytes, $writesBlocked);
        } finally {
            @unlink($status);
            $this->unlock($lock);
        }
    }

    /**
     * Same jail, but a shell that lives across commands (terminal protocol): one per conversation, so that
     * cd, variables and files in /tmp persist like in a terminal. Stopped when idle (SESSION_IDLE_SECONDS) or when
     * room is needed for another one (maxSessions), and restarted, the model being told, when a command overruns (time,
     * output, quota, processes) or bwrap's arguments changed (another timezone, the account's folder itself replaced).
     * The account's files may change freely: it is bound whole, they show at once.
     */
    public function runInSession(string $root, string $conversation, string $command, string $timezone = 'UTC', float $timeout = self::MAX_TIMEOUT, int $quotaBytes = self::MAX_QUOTA, ?string $library = null): JailResult
    {
        $deadline = microtime(true) + $this->requestSeconds;
        $rootDirectory = $this->workspace.'/'.$root;
        if (is_link($rootDirectory) || !is_dir($rootDirectory)) {
            throw new \InvalidArgumentException('Workspace not found.');
        }
        $scratch = $this->prepareAccount($rootDirectory, $conversation) ?? throw new \LogicException('A session needs a conversation.');
        $timeout = min($timeout, self::MAX_TIMEOUT);
        $quotaBytes = min($quotaBytes, self::MAX_QUOTA);
        $directory = $this->sessions.'/'.$conversation;
        $list = $this->arguments($rootDirectory, $scratch, $timezone, $library);
        $arguments = implode("\0", $list)."\0";
        $signature = $arguments.$this->boundIdentities($list);
        // Lock waits end in time for a start, the whole command and its stop: past that, JailBusy (503) says at once
        // that the command did not run.
        $waitUntil = $deadline - $timeout - self::START_SECONDS - self::STOP_SECONDS;

        $lock = $this->conversationLock($conversation, $waitUntil);
        try {
            $this->stopIdleSessionsIfFree();
            // Its own session is never stopped as idle here: this request holds its lock.
            $alive = $this->sessionAlive($directory);
            if ($alive && @file_get_contents($directory.'/arguments') === $signature) {
                $session = 'continued';
            } else {
                // A session stopped while idle (SESSION_IDLE_SECONDS, makeRoom()) left its marker: the model still
                // counts on its directory and variables, and must be told they are gone (debt X2).
                $session = $alive || is_file($this->seenMarker($conversation)) ? 'restarted' : 'started';
                $start = $this->lock($this->lockFile, $waitUntil);
                try {
                    if ($alive) {
                        $this->stopSession($directory);
                    }
                    $this->makeRoom($directory);
                    $this->startSession($directory, $arguments, $signature, $scratch);
                } finally {
                    $this->unlock($start);
                }
            }

            $writesBlocked = self::usage($scratch, $quotaBytes) > $quotaBytes;
            // For its SessionWatch, which bounds what the session writes between commands.
            file_put_contents($directory.'/quota', (string) $quotaBytes);
            // Counting scratch/ may have taken some of the command's time.
            $timeout = max(1.0, min($timeout, $deadline - self::STOP_SECONDS - microtime(true)));
            [$result, $ended] = $this->sendToSession($directory, $writesBlocked ? "(ulimit -f 0\n".$command."\n)" : $command, $timeout, $this->watch($writesBlocked ? null : $scratch, $quotaBytes, $directory.'/status'), $deadline);
            // Activity, for stopIdleSessions() and makeRoom(); not once the session has ended (it would create a file).
            // An ended session was announced to the model with the command's result: no marker, the next start is
            // silent.
            if ($ended) {
                @unlink($this->seenMarker($conversation));
            } else {
                $this->markUsed($directory);
                touch($this->seenMarker($conversation));
            }

            return new JailResult($result, self::usage($scratch, $quotaBytes), $quotaBytes, $writesBlocked, $session, $ended);
        } finally {
            $this->unlock($lock);
        }
    }

    /**
     * Stops a conversation's session now (end of an eval trial, conversation deleted) instead of after
     * SESSION_IDLE_SECONDS: each one keeps a jail and its processes, and a quick series of trials piled them up to the
     * container's limits. Waits for a command in progress (its conversation's lock). False: there was none.
     *
     * $interrupt: the user stopped the turn during a command. The jail is killed
     * without waiting for any lock: the request running the command, which holds the conversation's lock, sees its shell
     * die, answers at once (session ended) and removes the session's files itself. A kill sets nothing up, hence no
     * sandbox lock either (it may be held for a whole run()).
     */
    public function stopSessionOf(string $conversation, bool $interrupt = false): bool
    {
        if (1 !== preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $conversation)) {
            throw new \InvalidArgumentException('Invalid conversation.');
        }
        if ($interrupt) {
            // One reading only: a session starting may leave the file empty in between, and kill(0) would hit the
            // sandbox server's own process group.
            $pid = (int) @file_get_contents($this->sessions.'/'.$conversation.'/pid');

            return $pid > 1 && posix_kill($pid, 0) && posix_kill($pid, 9); // SIGKILL, as stopSession()
        }
        $deadline = microtime(true) + $this->requestSeconds;
        $lock = $this->conversationLock($conversation, $deadline - self::STOP_SECONDS);
        try {
            // Stopped on purpose (end of an eval trial, conversation deleted): nobody is left to be told.
            @unlink($this->seenMarker($conversation));
            $directory = $this->sessions.'/'.$conversation;
            if (!is_dir($directory)) {
                return false;
            }
            $this->stopUnderLock($directory, $deadline);

            return true;
        } finally {
            $this->unlock($lock, $this->sessions.'/'.$conversation.'.lock');
        }
    }

    /**
     * bwrap's arguments for this account and conversation, in order.
     *
     * @return list<string>
     */
    public function arguments(string $rootDirectory, ?string $scratch, string $timezone, ?string $library = null): array
    {
        $arguments = ['--unshare-all', '--die-with-parent', '--new-session'];
        foreach (self::SYSTEM as $directory) {
            $arguments = [...$arguments, '--ro-bind', $directory, $directory];
        }
        $arguments = [
            ...$arguments,
            '--proc', '/proc',
            // /dev is a tmpfs without a size: read-only (its devices still work), but for a small /dev/shm.
            '--dev', '/dev', '--size', (string) $this->shmBytes, '--tmpfs', '/dev/shm', '--remount-ro', '/dev',
            '--size', (string) $this->tmpBytes, '--tmpfs', '/tmp',
        ];

        // The reference documents, each folder in one bind: a document added shows at once. Outside the account, so that
        // neither the files panel nor a folder of the user's meets them. A missing folder is left out.
        $shelves = [self::LIBRARY_ERNEST => $this->shippedLibrary, self::LIBRARY_ADMIN => null === $library ? null : $this->workspace.'/'.$library];
        foreach ($shelves as $destination => $directory) {
            if (null !== $directory && is_dir($directory) && !is_link($directory)) {
                $arguments = [...$arguments, '--ro-bind', $directory, $destination];
            }
        }

        // The account in one bind: a file added, removed or replaced shows at once,
        // without restarting the session. Writable until the --remount-ro below, so that the mounts on top of it find
        // their mount points; nothing runs in the jail before that. A link inside it stays a link, resolved in the
        // jail, where only the account is mounted: it reaches no other account.
        $arguments = [...$arguments, '--bind', $rootDirectory, self::HOME];
        // An empty tmpfs over conversations/ (the other conversations' work directories), read-only: --remount-ro does
        // not reach the mounts below the one it names. Mounted before scratch/, so that nothing can lead there.
        if (is_dir($rootDirectory.'/'.PathGuard::CONVERSATIONS)) {
            $conversations = self::HOME.'/'.PathGuard::CONVERSATIONS;
            $arguments = [...$arguments, '--size', '4096', '--tmpfs', $conversations, '--remount-ro', $conversations];
        }
        // The scratch/ alias hides a real "scratch" at the top of the account (prepareAccount() creates the mount point).
        if (null !== $scratch) {
            $arguments = [...$arguments, '--bind', $scratch, self::HOME.'/'.PathGuard::SCRATCH];
        }

        // The jail's root too, a tmpfs without a size that holds the mount points (/library): what is written there would
        // escape every quota and never reach the user. Last: bwrap creates the mount points above in it.
        $arguments = [...$arguments, '--remount-ro', self::HOME, '--remount-ro', '/', '--chdir', self::HOME, '--clearenv'];
        // An ordinary Linux account (D7): the model uses what it already knows.
        $environment = [
            'PATH' => '/usr/local/bin:/usr/bin:/bin',
            'HOME' => self::HOME,
            'USER' => 'user',
            'LOGNAME' => 'user',
            'SHELL' => '/bin/bash',
            'LANG' => 'C.UTF-8',
            'LC_ALL' => 'C.UTF-8',
            'TZ' => $timezone,
            'TMPDIR' => '/tmp',
            'TERM' => 'dumb',
            'PAGER' => 'cat',
            // HOME is read-only: Python would try to write __pycache__ next to the scripts and fail at every import.
            'PYTHONDONTWRITEBYTECODE' => '1',
            // numpy's OpenBLAS starts one thread per CPU at import, and stays stuck there under the address-space limit.
            'OPENBLAS_NUM_THREADS' => '1',
            // matplotlib keeps its font cache in a writable directory (HOME is read-only), and draws without a screen.
            'MPLCONFIGDIR' => '/tmp',
            'MPLBACKEND' => 'Agg',
            // Fontconfig (fonts of matplotlib and reportlab) printed "No writable cache directories" under every chart.
            'XDG_CACHE_HOME' => '/tmp',
        ];
        foreach ($environment as $name => $value) {
            $arguments = [...$arguments, '--setenv', $name, $value];
        }

        return $arguments;
    }

    /**
     * Device and inode of every bind source, in order: a bind mount holds the inode it was given, so the account's folder
     * or a work directory deleted then created again under the same name would stay the old one in a running session.
     *
     * @param list<string> $arguments bwrap's arguments
     */
    private function boundIdentities(array $arguments): string
    {
        $identities = '';
        foreach ($arguments as $index => $argument) {
            if (('--ro-bind' === $argument || '--bind' === $argument) && isset($arguments[$index + 1])) {
                $stat = @lstat($arguments[$index + 1]);
                $identities .= (false === $stat ? '-' : $stat['dev'].':'.$stat['ino'])."\0";
            }
        }

        return $identities;
    }

    /**
     * Starts the session's jail detached from this request (setsid -f): it outlives php -S's request, and its pid (the
     * outer bwrap, through the exec chain) is what stopSession() kills. Returns once the shell runs, so once bwrap has
     * set the whole jail up: that is what the sandbox's lock, held by the caller, must cover. The signature (arguments
     * and the identity of their bind sources) is what the next command compares to keep the session.
     */
    private function startSession(string $directory, string $arguments, string $signature, string $scratch): void
    {
        if (!is_dir($directory) && !@mkdir($directory, 0o700, true) && !is_dir($directory)) {
            throw new \RuntimeException('Cannot create the session directory.');
        }
        foreach (['in', 'out', 'err', 'pid', 'status', 'stopped'] as $file) {
            @unlink($directory.'/'.$file);
        }
        clearstatcache();
        if (!@posix_mkfifo($directory.'/in', 0o600) && (!file_exists($directory.'/in') || 'fifo' !== filetype($directory.'/in'))) {
            throw new \RuntimeException('Cannot create the session FIFO: '.posix_strerror(posix_get_last_error()));
        }
        if (false === file_put_contents($directory.'/arguments', $signature)) {
            throw new \RuntimeException('Cannot write the session arguments.');
        }
        foreach (['out', 'err', 'status'] as $file) {
            touch($directory.'/'.$file);
        }

        $argv = [
            // Output through pipes to a cat outside the jail, not to files: a file size limit of 0 (over quota) would
            // also stop the command from writing its own output. bwrap's JSON status (the jail's first process, then the
            // shell's exit code) goes to a file: bwrap does not pass that descriptor into the jail.
            'setsid', '-f', 'bash', '-c', 'd=$1; shift; echo $$ > "$d/pid"; exec "$@" <>"$d/in" 5>>"$d/status" > >(exec cat >> "$d/out") 2> >(exec cat >> "$d/err")', 'bash', $directory,
            // CPU: soft limit for the first command, hard limit for the shell's life (SESSION_LOOP raises the soft one).
            'prlimit', '--as='.$this->memoryBytes, '--nproc='.$this->sharedProcesses, '--cpu='.(int) self::MAX_TIMEOUT.':'.self::SESSION_CPU_SECONDS, '--core=0', '--',
            'bwrap', '--args', '3', '--seccomp', '4', '--json-status-fd', '5',
            'prlimit', '--fsize='.$this->fileBytes, '--',
            'bash', '--noprofile', '--norc', '-c', self::SESSION_LOOP,
        ];
        $null = ['file', '/dev/null', 'r'];
        $process = proc_open($argv, [0 => $null, 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w'], 3 => ['pipe', 'r'], 4 => ['pipe', 'r']], $pipes, '/', ['PATH' => '/usr/local/bin:/usr/bin:/bin', 'LC_ALL' => 'C.UTF-8']);
        if (!\is_resource($process)) {
            throw new \RuntimeException('Cannot start the session.');
        }
        fwrite($pipes[3], $arguments);
        fclose($pipes[3]);
        fwrite($pipes[4], JailFilter::program());
        fclose($pipes[4]);
        proc_close($process);

        // bwrap writes its first status line right after creating the namespaces, before setting them up (loopback,
        // mounts, seccomp): only the shell itself says the jail is ready.
        $deadline = microtime(true) + self::START_SECONDS;
        while (!str_contains((string) @file_get_contents($directory.'/out', length: 64), self::READY)) {
            if (microtime(true) > $deadline || null !== $this->exitCode($directory.'/status')) {
                $error = trim((string) @file_get_contents($directory.'/err', length: 500));
                $this->stopSession($directory);
                throw new \RuntimeException('The session did not start.'.('' === $error ? '' : ' '.$error));
            }
            usleep(20_000);
        }
        $this->markUsed($directory);
        $this->startWatch($directory, $scratch);
    }

    /**
     * The session's SessionWatch (sandbox/watch.php), detached like the session: its scratch/ is watched between
     * commands too. One more process per session, outside the jail (debt X3).
     */
    private function startWatch(string $directory, string $scratch): void
    {
        $pid = (int) @file_get_contents($directory.'/pid');
        $script = \dirname(__DIR__, 2).'/sandbox/watch.php';
        $null = ['file', '/dev/null', 'r'];
        $process = proc_open(['setsid', '-f', \PHP_BINARY, $script, $directory, $scratch, (string) $pid], [0 => $null, 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, '/', ['PATH' => '/usr/local/bin:/usr/bin:/bin']);
        if (!\is_resource($process)) {
            $this->stopSession($directory);
            throw new \RuntimeException('Cannot watch the session.');
        }
        proc_close($process);
    }

    /**
     * Sends one command to the session and waits for its marker. Whatever goes wrong (time, output size, the watch,
     * the shell exiting) ends the session: a command cannot be interrupted alone, and the next one starts a fresh shell.
     *
     * @param \Closure(): ?string $watch
     * @param float               $deadline the end of the request (REQUEST_SECONDS)
     *
     * @return array{CommandResult, bool} the result, and whether the session ended
     */
    private function sendToSession(string $directory, string $command, float $timeout, \Closure $watch, float $deadline): array
    {
        file_put_contents($directory.'/out', '');
        file_put_contents($directory.'/err', '');
        $nonce = bin2hex(random_bytes(8));
        // Read-write: a write-only open waits for a reader, forever if the jail died just before (an interruption,
        // SessionWatch). The command fits in the FIFO's buffer; a dead shell is seen below.
        $fifo = fopen($directory.'/in', 'r+');
        if (false === $fifo) {
            throw new \RuntimeException('Cannot reach the session.');
        }
        fwrite($fifo, $nonce."\0".$command."\0");
        fclose($fifo);

        $deadline = microtime(true) + $timeout;
        $nextCheck = microtime(true) + self::WATCH_INTERVAL;
        $exitCode = -1;
        [$truncated, $timedOut, $stoppedBy, $ended] = [false, false, null, false];
        while (true) {
            usleep(20_000);
            clearstatcache();
            $stdout = (string) @file_get_contents($directory.'/out', length: max(0, $this->maxOutputBytes) + 100);
            if (1 === preg_match('/\n\x1e'.$nonce.' (\d+)\x1e\n/', $stdout, $match, \PREG_OFFSET_CAPTURE)) {
                $exitCode = (int) $match[1][0];
                $stdout = substr($stdout, 0, $match[0][1]);
                // stderr has its own pipe and cat: let it catch up with the marker on stdout.
                usleep(30_000);
                break;
            }
            if (!$this->sessionAlive($directory)) {
                // `exit 3`: bwrap wrote the shell's exit code before it ended.
                $exitCode = $this->exitCode($directory.'/status') ?? -1;
                $ended = true;
                // Killed by its SessionWatch: scratch/ kept growing over the quota (a background job, a blocked command).
                $stoppedBy = Jail::QUOTA === @file_get_contents($directory.'/stopped') ? self::QUOTA : null;
                break;
            }
            if ((int) @filesize($directory.'/out') + (int) @filesize($directory.'/err') > $this->maxOutputBytes) {
                $truncated = true;
                break;
            }
            if (microtime(true) > $deadline) {
                $timedOut = true;
                break;
            }
            if (microtime(true) >= $nextCheck) {
                $stoppedBy = $watch();
                if (null !== $stoppedBy) {
                    break;
                }
                $nextCheck = microtime(true) + self::WATCH_INTERVAL;
            }
        }
        $stderr = (string) @file_get_contents($directory.'/err', length: max(0, $this->maxOutputBytes));
        if ($truncated || $timedOut || null !== $stoppedBy || $ended) {
            $this->stopUnderLock($directory, $deadline);
            $ended = true;
        }

        return [new CommandResult($exitCode, substr($stdout, 0, $this->maxOutputBytes), $stderr, $truncated, $timedOut, $stoppedBy), $ended];
    }

    /**
     * What is checked during a command, called every WATCH_INTERVAL: the jail's processes, counted in its process tree
     * from the first process bwrap's status gives (a fork bomb grows fast, and every jail shares RLIMIT_NPROC), and every 0.5 s scratch/
     * over quota (null: not watched, writes are blocked or there is none; a walk of the whole folder).
     *
     * @return \Closure(): ?string the reason to kill the jail, or null
     */
    private function watch(?string $scratch, int $quotaBytes, string $status): \Closure
    {
        $nextQuota = microtime(true) + 0.5;

        return function () use ($scratch, $quotaBytes, $status, &$nextQuota): ?string {
            if (null !== $scratch && microtime(true) >= $nextQuota) {
                if (self::usage($scratch, $quotaBytes) > $quotaBytes) {
                    return self::QUOTA;
                }
                $nextQuota = microtime(true) + 0.5;
            }
            $root = 1 === preg_match('/"child-pid": (\d+)/', (string) @file_get_contents($status, length: 4096), $match) ? (int) $match[1] : null;

            return null !== $root && $this->processesUnder($root, $this->processes) > $this->processes ? self::PROCESSES : null;
        };
    }

    /**
     * Processes of the jail whose first process (bwrap's "child-pid", the init of its pid namespace) is $root, itself
     * included, counted until it passes $limit. RLIMIT_NPROC cannot bound a jail alone: it counts every process of the
     * account, and all jails run under the same one. Every process of the jail descends from $root: an orphan is
     * adopted by the init of its pid namespace.
     *
     * Through the parent of each process (/proc/N/stat), never /proc/N/ns/pid: under gVisor (runsc 20261207.2), a
     * readlink of it while that namespace is being torn down (a jail ending, a fork bomb killed) panics the sentry and
     * the whole sandbox dies ("Incrementing non-positive count … on nsfs.Inode").
     */
    private function processesUnder(int $root, int $limit): int
    {
        if (!is_dir('/proc/'.$root)) {
            return 0;
        }
        $children = [];
        foreach (glob('/proc/[0-9]*', \GLOB_ONLYDIR | \GLOB_NOSORT) ?: [] as $process) {
            $stat = @file_get_contents($process.'/stat', length: 512);
            // The command name may hold spaces and parentheses: the fields after it follow the last ")" (state, ppid…).
            $end = false === $stat ? false : strrpos($stat, ')');
            if (false === $end) {
                continue;
            }
            $fields = explode(' ', substr($stat, $end + 2), 3);
            $children[(int) ($fields[1] ?? 0)][] = (int) basename($process);
        }

        $count = 0;
        $pending = [$root];
        while ($count <= $limit && null !== ($pid = array_pop($pending))) {
            ++$count;
            array_push($pending, ...($children[$pid] ?? []));
        }

        return $count;
    }

    /**
     * The jail's exit code, once bwrap has written it to its status file.
     */
    private function exitCode(string $status): ?int
    {
        return 1 === preg_match('/"exit-code": (-?\d+)/', (string) @file_get_contents($status, length: 4096), $match) ? (int) $match[1] : null;
    }

    /**
     * When the session last ran a command, to the microsecond: filemtime() counts whole seconds, and sessions started
     * within the same second would come out of makeRoom() in any order.
     */
    private function markUsed(string $directory): void
    {
        file_put_contents($directory.'/used', \sprintf('%.6F', microtime(true)));
    }

    private function lastUsed(string $directory): float
    {
        $used = @file_get_contents($directory.'/used');

        return false === $used ? (float) @filemtime($directory) : (float) $used;
    }

    /**
     * Left by every command of a session that did not end it, next to the session's directory (which goes with the
     * session), and kept until SEEN_SECONDS after the last one. Lost with the sandbox's tmpfs.
     */
    private function seenMarker(string $conversation): string
    {
        return $this->sessions.'/'.$conversation.'.seen';
    }

    private function sessionAlive(string $directory): bool
    {
        $pid = (int) @file_get_contents($directory.'/pid');

        return $pid > 1 && posix_kill($pid, 0);
    }

    /**
     * Kills the session's jail. The caller holds the sandbox's lock and the conversation's (or knows nobody uses it).
     */
    private function stopSession(string $directory): void
    {
        $pid = (int) @file_get_contents($directory.'/pid');
        if ($pid > 1) {
            // The outer bwrap: everything in the jail dies with it (--die-with-parent, checked by the prototype).
            posix_kill($pid, 9); // SIGKILL (no pcntl in the image, hence no constant)
        }
        foreach (['in', 'out', 'err', 'pid', 'arguments', 'status', 'used', 'quota', 'stopped'] as $file) {
            @unlink($directory.'/'.$file);
        }
        @rmdir($directory);
    }

    /**
     * stopSession() under the sandbox's lock, for a caller holding only the conversation's. A command's result must not
     * be lost to a busy lock: past the wait (or the request's deadline), the jail is killed anyway.
     */
    private function stopUnderLock(string $directory, float $deadline): void
    {
        try {
            $lock = $this->lock($this->lockFile, $deadline);
        } catch (JailBusy) {
            $lock = null;
        }
        try {
            $this->stopSession($directory);
        } finally {
            if (null !== $lock) {
                $this->unlock($lock);
            }
        }
    }

    /**
     * stopIdleSessions() when the sandbox's lock is free: never waits for another start.
     */
    private function stopIdleSessionsIfFree(): void
    {
        $lock = $this->tryLock($this->lockFile);
        if (null === $lock) {
            return;
        }
        try {
            $this->stopIdleSessions();
        } finally {
            $this->unlock($lock);
        }
    }

    /**
     * Stops the sessions idle for SESSION_IDLE_SECONDS, and removes what a session that died or never started left,
     * the lock files of conversations without a session, and the ".seen" markers older than SEEN_SECONDS. Never one whose conversation's lock is taken: a command is
     * running there. The caller holds the sandbox's lock.
     *
     * @return list<string> the live sessions left, least recently used first
     */
    private function stopIdleSessions(?string $except = null): array
    {
        $live = [];
        foreach (glob($this->sessions.'/*', \GLOB_ONLYDIR) ?: [] as $directory) {
            if ($directory === $except) {
                continue;
            }
            $used = $this->lastUsed($directory);
            if ($used >= microtime(true) - self::SESSION_IDLE_SECONDS && $this->sessionAlive($directory)) {
                $live[$directory] = $used;
                continue;
            }
            if (!$this->stopIfFree($directory)) {
                $live[$directory] = $used;
            }
        }
        foreach (glob($this->sessions.'/*.seen') ?: [] as $marker) {
            if ((int) @filemtime($marker) < time() - self::SEEN_SECONDS) {
                @unlink($marker);
            }
        }
        foreach (glob($this->sessions.'/*.lock') ?: [] as $lock) {
            $directory = substr($lock, 0, -\strlen('.lock'));
            if ($directory !== $except && !is_dir($directory)) {
                $this->stopIfFree($directory);
            }
        }
        asort($live);

        return array_keys($live);
    }

    /**
     * Stops the session and removes its conversation's lock file, unless a request holds that lock. False: it does.
     */
    private function stopIfFree(string $directory): bool
    {
        $lock = $this->tryLock($directory.'.lock');
        if (null === $lock) {
            return false;
        }
        try {
            $this->stopSession($directory);
        } finally {
            $this->unlock($lock, $directory.'.lock');
        }

        return true;
    }

    /**
     * Below maxSessions before a start: each live session keeps a jail, its processes and memory (debts X2, X3). The
     * least recently used idle sessions go first; their next command starts a fresh shell, as after SESSION_IDLE_SECONDS.
     * The caller holds the sandbox's lock.
     */
    private function makeRoom(string $directory): void
    {
        $live = $this->stopIdleSessions($directory);
        foreach ($live as $session) {
            if (\count($live) < $this->maxSessions) {
                return;
            }
            if ($this->stopIfFree($session)) {
                $live = array_values(array_diff($live, [$session]));
            }
        }
        if (\count($live) >= $this->maxSessions) {
            throw JailBusy::full();
        }
    }

    /**
     * Checks the account's mount points and returns the conversation's work directory (null without a conversation),
     * created on first use like the worker does (Workspace). With a conversation, an empty "scratch" directory is left at
     * the top of the account: the mount point of the alias, which the files panel neither lists nor lets anyone create
     * (WorkspaceFiles::RESERVED).
     */
    private function prepareAccount(string $rootDirectory, ?string $conversation): ?string
    {
        $conversations = $rootDirectory.'/'.PathGuard::CONVERSATIONS;
        // A link there would send the tmpfs that hides the work directories elsewhere in the jail, or make bwrap bind
        // whatever it points to, writable.
        if (is_link($conversations) || (file_exists($conversations) && !is_dir($conversations))) {
            throw JailRefusal::invalidWorkDirectory();
        }
        if (null === $conversation) {
            return null;
        }

        $directory = $conversations.'/'.$conversation;
        if (!is_link($directory) && !is_dir($directory)) {
            @mkdir($directory, 0o775, true);
        }
        if (is_link($directory) || !is_dir($directory)) {
            throw JailRefusal::invalidWorkDirectory();
        }

        $mountPoint = $rootDirectory.'/'.PathGuard::SCRATCH;
        if (!is_link($mountPoint) && !file_exists($mountPoint)) {
            @mkdir($mountPoint, 0o775);
        }
        if (is_link($mountPoint) || !is_dir($mountPoint)) {
            throw JailRefusal::invalidWorkDirectory();
        }

        return $directory;
    }

    /**
     * Space taken by scratch/, counted until it passes $limit (no need to walk further).
     * A directory that cannot be read (chmod 000 by the model) counts as over quota: it could hide anything.
     */
    public static function usage(?string $directory, int $limit): int
    {
        if (null === $directory) {
            return 0;
        }
        $total = 0;
        try {
            // Without FOLLOW_SYMLINKS: a link counts for itself, its target is not walked.
            $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
            foreach ($entries as $entry) {
                \assert($entry instanceof \SplFileInfo);
                $stat = lstat($entry->getPathname());
                $size = false === $stat ? 0 : $stat['size'];
                $total += self::BLOCK * max(1, intdiv($size + self::BLOCK - 1, self::BLOCK));
                if ($total > $limit) {
                    break;
                }
            }
        } catch (\UnexpectedValueException) {
            return \PHP_INT_MAX;
        }

        return $total;
    }

    /**
     * The conversation's lock, next to its session directory (<conversation>.lock). Removed with its session, by a
     * holder only: tryLock() then sees that a file it had opened is gone, and opens the new one.
     *
     * @return resource
     */
    private function conversationLock(string $conversation, float $until)
    {
        if (!is_dir($this->sessions) && !@mkdir($this->sessions, 0o700, true) && !is_dir($this->sessions)) {
            throw new \RuntimeException('Cannot create the sessions directory.');
        }

        return $this->lock($this->sessions.'/'.$conversation.'.lock', $until);
    }

    /**
     * @param float $until the request's own limit: the wait ends then if it comes before lockWait
     *
     * @return resource
     */
    private function lock(string $file, float $until)
    {
        $deadline = min(microtime(true) + $this->lockWait, $until);
        while (null === $lock = $this->tryLock($file)) {
            if (microtime(true) > $deadline) {
                throw JailBusy::busy();
            }
            usleep(50_000);
        }

        return $lock;
    }

    /**
     * @return resource|null null: someone else holds it, or removed the file meanwhile (lock() tries again)
     */
    private function tryLock(string $file)
    {
        // "e": close-on-exec. Otherwise every jail started while a lock is held (proc_open) inherits its descriptor: the
        // model's shell could flock the sandbox's lock itself (fd 7) and block every jail start, and
        // a request killed before unlock() left its conversation's lock held by the session for as long as it lived.
        $lock = fopen($file, 'ce');
        if (false === $lock) {
            throw new \RuntimeException('Cannot open the lock '.basename($file).'.');
        }
        if (!flock($lock, \LOCK_EX | \LOCK_NB)) {
            fclose($lock);

            return null;
        }
        // The holder before us may have removed the file once done (unlock()): this lock would then be on a file
        // nobody else opens any more, next to the new one.
        clearstatcache();
        $held = fstat($lock);
        $current = @stat($file);
        if (false === $held || false === $current || $held['ino'] !== $current['ino']) {
            $this->unlock($lock);

            return null;
        }

        return $lock;
    }

    /**
     * @param resource    $lock
     * @param string|null $remove the lock's file, removed before it is released (a conversation without a session)
     */
    private function unlock($lock, ?string $remove = null): void
    {
        if (null !== $remove) {
            @unlink($remove);
        }
        flock($lock, \LOCK_UN);
        fclose($lock);
    }
}
