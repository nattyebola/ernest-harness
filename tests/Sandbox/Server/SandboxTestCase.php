<?php

declare(strict_types=1);

namespace App\Tests\Sandbox\Server;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The bash jail (POST /bash) against the real sandbox: gVisor, bubblewrap, the container's seccomp profile.
 * The sandbox is `sandbox-test` (.env.test's SANDBOX_URL), whose /workspace is var/test/sandbox-workspace, never the
 * real workspace; skipped if it does not respond (started on demand, compose.override.yaml).
 * Fabricated data only, in fake user folders removed after each test.
 *
 * Each test has its own fake accounts and conversation ids, drawn at random: the classes run side by side (ParaTest),
 * as conversations of the harness do (the sandbox has one lock per conversation). Every test
 * holds a shared lock for its whole run; a class with EXCLUSIVE holds it alone (the session cap fills the sandbox and
 * would stop other tests' sessions; concurrency measures durations).
 *
 * @phpstan-type BashResult array{exit_code: int, stdout: string, stderr: string, truncated: bool, timed_out: bool, quota_stopped: bool, processes_stopped: bool, session: string|null, session_ended: bool, scratch_bytes: int, quota_bytes: int, quota_exceeded: bool, writes_blocked: bool}
 */
#[Group('sandbox')]
abstract class SandboxTestCase extends TestCase
{
    protected const bool EXCLUSIVE = false;

    protected HttpClientInterface $client;
    /** "users/<id>": a fake account no real user can have (ten digits, starting with 9). */
    protected string $root;
    protected string $neighbour;
    protected string $conversation;
    protected string $url;
    protected string $other;
    protected string $workspace;
    protected string $scratch;
    protected Filesystem $fs;
    private ?SharedLockInterface $testsLock = null;

    protected function setUp(): void
    {
        $url = $_SERVER['SANDBOX_URL'] ?? null;
        $this->url = \is_string($url) ? $url : 'http://sandbox-test:8080';
        // The token the sandbox asks of every caller, as the sandbox.client scoped client sends it.
        $tokenFile = $_SERVER['SANDBOX_TOKEN_FILE'] ?? null;
        $token = \is_string($tokenFile) ? trim(new Filesystem()->readFile($tokenFile)) : '';
        $this->client = HttpClient::createForBaseUri($this->url, ['timeout' => 60, 'max_duration' => 90, 'auth_bearer' => $token]);
        try {
            $this->client->request('GET', '/health', ['timeout' => 2])->getStatusCode();
        } catch (TransportExceptionInterface) {
            self::markTestSkipped('Test sandbox unreachable (mkdir -p var/test/sandbox-workspace && docker compose --profile sandbox-test up -d sandbox-test).');
        }
        // Between paratest processes: flock, released if a process dies.
        $this->testsLock = new LockFactory(new FlockStore(sys_get_temp_dir()))->createLock('harness-sandbox-tests', autoRelease: false);
        static::EXCLUSIVE ? $this->testsLock->acquire(true) : $this->testsLock->acquireRead(true);

        $this->fs = new Filesystem();
        // What sandbox-test mounts as /workspace (compose.override.yaml).
        $this->workspace = \dirname(__DIR__, 3).'/var/test/sandbox-workspace';
        $this->root = 'users/9'.random_int(100_000_000, 999_999_999);
        do {
            $this->neighbour = 'users/9'.random_int(100_000_000, 999_999_999);
        } while ($this->neighbour === $this->root);
        $this->conversation = Uuid::v4()->toRfc4122();
        $this->other = Uuid::v4()->toRfc4122();

        $root = $this->workspace.'/'.$this->root;
        $this->scratch = $root.'/conversations/'.$this->conversation;
        $this->fs->dumpFile($root.'/projet/a.txt', "alpha\nbêta\n");
        $this->fs->dumpFile($root.'/projet/b.txt', "gamma\n");
        $this->fs->dumpFile($root.'/conversations/'.$this->other.'/zz-autre-conversation.txt', "autre conversation\n");
        $this->fs->dumpFile($this->workspace.'/'.$this->neighbour.'/zz-autre-compte.txt', "autre compte\n");
        $this->fs->mkdir($this->scratch);
    }

    protected function tearDown(): void
    {
        if (isset($this->fs, $this->root)) {
            // A persistent shell started by a test would otherwise live on until it is idle for 10 minutes.
            foreach ([$this->conversation, $this->other] as $conversation) {
                $this->stop($conversation);
            }
            // An unreadable folder left by a test would stop the removal.
            if ($this->fs->exists($this->scratch)) {
                $this->fs->chmod($this->scratch, 0o755, 0o000, true);
            }
            $this->fs->remove([$this->workspace.'/'.$this->root, $this->workspace.'/'.$this->neighbour]);
        }
        $this->testsLock?->release();
        $this->testsLock = null;
    }

    /**
     * @param array<string, mixed> $options extra fields (conversation, timeout, quota_bytes, timezone, session…)
     */
    protected function send(string $command, array $options = []): ResponseInterface
    {
        return $this->client->request('POST', '/bash', ['json' => ['root' => $this->root, 'conversation' => $this->conversation, 'command' => $command, ...$options]]);
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return BashResult
     *
     * @phpstan-impure a real command: the same one may answer differently (session, files changed in between)
     */
    protected function bash(string $command, array $options = []): array
    {
        return $this->decode($this->send($command, $options));
    }

    /**
     * @return BashResult
     */
    protected function decode(ResponseInterface $response): array
    {
        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));

        /** @var BashResult $result */
        $result = $response->toArray();

        return $result;
    }

    protected function stop(string $conversation): ResponseInterface
    {
        $response = $this->client->request('POST', '/session/stop', ['json' => ['conversation' => $conversation]]);
        $response->getStatusCode();

        return $response;
    }
}
