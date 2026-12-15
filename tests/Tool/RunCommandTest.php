<?php

declare(strict_types=1);

namespace App\Tests\Tool;

use App\Chat\StopSignal;
use App\Context\ContextWindows;
use App\Entity\User;
use App\Model\ConnectorBackends;
use App\Model\ModelCatalog;
use App\Model\ModelChoice;
use App\Model\ModelSelection;
use App\Repository\ConnectorRepository;
use App\Tests\Image\FakeWikimedia;
use App\Tests\Isolation\TestFiles;
use App\Tests\TestTranslator;
use App\Tool\InternalFailure;
use App\Tool\RunCommand;
use App\Tool\SandboxSessions;
use App\Tool\ToolException;
use App\Wikipedia\WikipediaArticles;
use App\Wikipedia\WikipediaCommand;
use App\Workspace\Library;
use App\Workspace\Workspace;
use App\Workspace\WorkspaceScope;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpClient\Chunk\ErrorChunk;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\ResponseStream;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Worker side: the tool passes the scope on to the sandbox and makes its answer readable by the model.
 */
final class RunCommandTest extends TestCase
{
    private string $base;
    private WorkspaceScope $scope;

    protected function setUp(): void
    {
        $this->base = TestFiles::directory().'/harness-run';
        new Filesystem()->mkdir($this->base);
        $this->scope = new WorkspaceScope();
    }

    public function testSendsTheScopeAndFormatsTheResult(): void
    {
        $user = new User();
        new \ReflectionProperty(User::class, 'id')->setValue($user, 7);
        $conversation = Uuid::v7();
        $this->scope->enter($user, $conversation);

        $sent = null;
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): JsonMockResponse {
            $body = $options['body'];
            \assert(\is_string($body));
            $sent = [$method, $url, json_decode($body, true)];

            return new JsonMockResponse(['exit_code' => 1, 'stdout' => '', 'stderr' => '', 'truncated' => false, 'timed_out' => false]);
        }, 'http://sandbox:8080');

        $output = $this->runCommand($client)("grep -rn 'absent' . | head");

        self::assertSame(['POST', 'http://sandbox:8080/bash', ['root' => 'users/7', 'conversation' => $conversation->toRfc4122(), 'command' => "grep -rn 'absent' . | head", 'timezone' => $user->getTimezone(), 'session' => true, 'library' => '_library']], $sent);
        self::assertSame("(aucune sortie)\n[code de sortie 1]", $output);
        self::assertDirectoryExists($this->base.'/users/7/conversations/'.$conversation->toRfc4122(), 'The working directory exists before the call.');
    }

    private function runCommand(HttpClientInterface $client, int $window = 16384, StopSignal $stop = new StopSignal(), FakeWikimedia $wikimedia = new FakeWikimedia()): RunCommand
    {
        // No model chosen (outside a turn): the default window applies, the catalog is never read.
        $catalog = new ModelCatalog(self::createStub(ConnectorRepository::class), new ServiceLocator([]), new ConnectorBackends(new MockHttpClient(), new ArrayAdapter(), new NullLogger()));
        $windows = new ContextWindows(['default' => $window], new ModelSelection(new ModelChoice(), $catalog), $catalog);

        $workspace = new Workspace($this->base, $this->scope);
        $translator = TestTranslator::create('fr');
        $wikipedia = new WikipediaCommand(new WikipediaArticles(new MockHttpClient($wikimedia)), $workspace, $this->scope, $translator, new MockClock('2026-12-08 10:00'), new Filesystem());

        return new RunCommand($workspace, $this->scope, new Library($workspace, $this->scope, $this->base.'/shipped'), $client, $windows, $stop, new SandboxSessions($client, new NullLogger()), $wikipedia, $translator, 'UTC');
    }

    /**
     * The user stops the turn while a command runs. Its shell is killed at once, and the sandbox's answer
     * (session ended) comes back without waiting for the command.
     */
    public function testAStopDuringACommandInterruptsItsShell(): void
    {
        $conversation = $this->enterAConversation();
        $requests = [];
        $sandbox = $this->sandboxRunningACommand(5, ['exit_code' => -1, 'stdout' => '', 'stderr' => '', 'truncated' => false, 'timed_out' => false, 'session' => 'continued', 'session_ended' => true], $requests);
        $checks = 0;
        $stop = new StopSignal();
        // Asked during the command, at its third wait.
        $stop->watch(static function () use (&$checks): bool {
            return ++$checks >= 3;
        });

        $output = $this->runCommand($sandbox, stop: $stop)('sleep 20');

        self::assertSame(['/bash', '/session/stop'], array_column($requests, 0));
        self::assertSame(['conversation' => $conversation->toRfc4122(), 'interrupt' => true], $requests[1][1]['json'] ?? null);
        self::assertStringEndsWith('[la session bash a été arrêtée : la prochaine commande repart de zéro (répertoire courant, variables)]', $output);
        self::assertSame(3, $checks, 'Interrupted once, then the answer is awaited.');
    }

    public function testWithoutAStopTheCommandIsNeverInterrupted(): void
    {
        $this->enterAConversation();
        $requests = [];
        $sandbox = $this->sandboxRunningACommand(2, ['exit_code' => 0, 'stdout' => 'ok', 'stderr' => '', 'truncated' => false, 'timed_out' => false], $requests);

        self::assertSame("ok\n[code de sortie 0]", $this->runCommand($sandbox)('echo ok'));
        self::assertSame(['/bash'], array_column($requests, 0));
    }

    private function enterAConversation(): \Symfony\Component\Uid\UuidV7
    {
        $user = new User();
        new \ReflectionProperty(User::class, 'id')->setValue($user, 7);
        $conversation = Uuid::v7();
        $this->scope->enter($user, $conversation);

        return $conversation;
    }

    /**
     * A sandbox whose command takes $waits short waits before its answer. Not a MockHttpClient: its '' is an idle
     * timeout that fails the response, where the real client's waits (stream() with a timeout) only end that stream.
     *
     * @param array<string, mixed>                      $answer
     * @param list<array{string, array<string, mixed>}> $requests filled with each request's path and options
     */
    private function sandboxRunningACommand(int $waits, array $answer, array &$requests): HttpClientInterface
    {
        $command = self::createStub(ResponseInterface::class);
        $command->method('toArray')->willReturn($answer);
        $stopped = self::createStub(ResponseInterface::class);
        $stopped->method('getStatusCode')->willReturn(200);
        $sandbox = self::createStub(HttpClientInterface::class);
        $sandbox->method('request')->willReturnCallback(static function (string $method, string $url, array $options) use (&$requests, $command, $stopped): ResponseInterface {
            $requests[] = [$url, $options];

            return '/session/stop' === $url ? $stopped : $command;
        });
        // Like the real client: one wait per stream, which then ends; the next stream gives the next wait.
        $left = $waits;
        $sandbox->method('stream')->willReturnCallback(static function () use ($command, &$left): ResponseStream {
            return new ResponseStream((static function () use ($command, &$left): \Generator {
                if ($left-- > 0) {
                    yield $command => new ErrorChunk(0, 'Idle timeout reached.');
                }
            })());
        });

        return $sandbox;
    }

    public function testALongOutputIsCompactedThenCutToAShareOfTheModelWindow(): void
    {
        // Like pdftotext -layout: columns aligned by dozens of spaces, an amount with a single space.
        $line = static fn (int $i): string => \sprintf('scratch/FDP-txt/2025/%02d.txt:12:   Salaire brut%s3 237,00', $i % 12 + 1, str_repeat(' ', 90));
        $stdout = implode("\n", array_map($line, range(1, 226)));
        $client = new MockHttpClient(new JsonMockResponse(['exit_code' => 0, 'stdout' => $stdout, 'stderr' => '', 'truncated' => false, 'timed_out' => false]), 'http://sandbox:8080');

        $output = $this->runCommand($client, window: 2000)("grep -rn 'Salaire brut' scratch/FDP-txt");

        self::assertStringContainsString('Salaire brut  3 237,00', $output, 'Layout whitespace collapsed, the number\'s space intact.');
        self::assertMatchesRegularExpression('/\[sortie tronquée : \d+ lignes affichées sur 226, limite de 1050 caractères pour ce modèle\. Affine/', $output);
        self::assertLessThan(1500, mb_strlen($output));
        self::assertStringContainsString('écris " +" entre les mots, ex. "Salaire +brut"]', $output, 'The model knows the display is not the exact text.');
        foreach (explode("\n", $output) as $kept) {
            self::assertTrue(str_starts_with($kept, 'scratch/') || str_starts_with($kept, '['), 'Cut at a whole line: '.$kept);
        }
    }

    /**
     * One shell per conversation, and the model is told when it
     * lost its current directory and variables.
     */
    public function testAPersistentShellIsAskedForAndItsRestartsAreReported(): void
    {
        $this->scope->enter(null, Uuid::v7());
        $sent = null;
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): JsonMockResponse {
            $body = $options['body'];
            \assert(\is_string($body));
            $sent = json_decode($body, true);

            return new JsonMockResponse(['exit_code' => 0, 'stdout' => 'ok', 'stderr' => '', 'truncated' => false, 'timed_out' => false, 'session' => 'restarted']);
        }, 'http://sandbox:8080');

        $output = $this->runCommand($client)('pwd');

        self::assertIsArray($sent);
        self::assertTrue($sent['session']);
        self::assertStringStartsWith('(nouvelle session bash : répertoire courant et variables remis à zéro)', $output);

        $stopped = new JsonMockResponse(['exit_code' => -1, 'stdout' => '', 'stderr' => '', 'truncated' => false, 'timed_out' => true, 'session' => 'continued', 'session_ended' => true]);
        self::assertStringEndsWith('[la session bash a été arrêtée : la prochaine commande repart de zéro (répertoire courant, variables)]', $this->runCommand(new MockHttpClient($stopped, 'http://sandbox:8080'))('sleep 60'));

        // `exit 3`: the shell's own exit code (bwrap's status), and the session is gone all the same.
        $exited = new JsonMockResponse(['exit_code' => 3, 'stdout' => '', 'stderr' => '', 'truncated' => false, 'timed_out' => false, 'session' => 'continued', 'session_ended' => true]);
        $output = $this->runCommand(new MockHttpClient($exited, 'http://sandbox:8080'))('exit 3');
        self::assertStringContainsString('[code de sortie 3]', $output);
        self::assertStringEndsWith('[la session bash a été arrêtée : la prochaine commande repart de zéro (répertoire courant, variables)]', $output);
    }

    public function testTheModelLearnsAJailWithTooManyProcessesWasStopped(): void
    {
        $stopped = new JsonMockResponse(['exit_code' => -1, 'stdout' => '', 'stderr' => '', 'truncated' => false, 'timed_out' => false, 'processes_stopped' => true, 'session' => 'continued', 'session_ended' => true]);

        $output = $this->runCommand(new MockHttpClient($stopped, 'http://sandbox:8080'))('bomb() { bomb | bomb & }; bomb');

        self::assertStringStartsWith('(commande arrêtée : plus de 64 processus en même temps)', $output);
        self::assertStringEndsWith('[la session bash a été arrêtée : la prochaine commande repart de zéro (répertoire courant, variables)]', $output);
    }

    public function testARefusalReachesTheModelAsAToolError(): void
    {
        $client = new MockHttpClient(new JsonMockResponse(['error' => 'Invalid command.', 'code' => 'command_invalid'], ['http_code' => 400]), 'http://sandbox:8080');

        $this->expectException(ToolException::class);
        $this->expectExceptionMessageIsOrContains('Commande invalide (texte non vide, au plus 10 000 octets).');
        $this->runCommand($client)(' ');
    }

    public function testABusySandboxIsReportedToTheModel(): void
    {
        $client = new MockHttpClient(new JsonMockResponse(['error' => 'Busy.', 'code' => 'busy'], ['http_code' => 503]), 'http://sandbox:8080');

        $this->expectException(ToolException::class);
        $this->expectExceptionMessageIsOrContains('La sandbox est occupée par une autre commande, réessaie dans un instant.');
        $this->runCommand($client)('ls');
    }

    /**
     * An internal error is not a missing file: a sandbox that breaks (500) is not the
     * command's fault, the model reads the harness's note, never the cause. So does a refusal without a code the model
     * could act on: a mistake of the harness.
     */
    public function testABrokenSandboxIsAnInternalFailure(): void
    {
        foreach ([500 => 'Internal error of the sandbox.', 400 => 'Invalid root.'] as $status => $error) {
            $client = new MockHttpClient(new JsonMockResponse(['error' => $error], ['http_code' => $status]), 'http://sandbox:8080');
            try {
                $this->runCommand($client)('ls scratch');
                self::fail('A broken or refused request must not look like a result.');
            } catch (InternalFailure $e) {
                self::assertStringStartsWith('[Note du harness : cette commande n\'a pas pu s\'exécuter', $e->getToolCallResult());
                self::assertStringContainsString($error, $e->getMessage(), 'The cause stays in the log.');
            }
        }
    }

    public function testACrashInTheHarnessIsAnInternalFailure(): void
    {
        // A real case: the worker require()s a compiled container that a cache:clear just removed.
        $crash = new \ErrorException('require(/app/var/cache/dev/Container.php): Failed to open stream: No such file or directory');
        $client = new MockHttpClient(static fn (): never => throw $crash, 'http://sandbox:8080');

        try {
            $this->runCommand($client)('ls scratch');
            self::fail('A crash must reach the model as a note.');
        } catch (InternalFailure $e) {
            self::assertStringStartsWith('[Note du harness : cette commande n\'a pas pu s\'exécuter', $e->getToolCallResult());
            self::assertSame($crash, $e->getPrevious());
        }
    }

    public function testAnUnreachableSandboxKeepsItsOwnMessage(): void
    {
        $client = new MockHttpClient(static fn (): never => throw new TransportException('Connection refused'), 'http://sandbox:8080');

        $this->expectException(ToolException::class);
        $this->expectExceptionMessageIsOrContains('la sandbox ne répond pas');
        $this->runCommand($client)('ls');
    }

    public function testTheModelLearnsWhyItCanNoLongerWrite(): void
    {
        $stopped = new JsonMockResponse(['exit_code' => -1, 'stdout' => '', 'stderr' => '', 'truncated' => false, 'timed_out' => false, 'quota_stopped' => true, 'quota_bytes' => 500 * 1024 * 1024, 'quota_exceeded' => true, 'writes_blocked' => false]);
        $output = $this->runCommand(new MockHttpClient($stopped, 'http://sandbox:8080'))('bsdtar -xf scratch/gros.zip -C scratch');
        self::assertStringStartsWith('(commande arrêtée : scratch/ a dépassé son quota de 500 Mo)', $output);
        self::assertStringEndsWith('[scratch/ dépasse son quota de 500 Mo : plus aucune écriture possible tant que tu ne supprimes pas des fichiers (rm)]', $output);

        $fine = new JsonMockResponse(['exit_code' => 0, 'stdout' => 'ok', 'stderr' => '', 'truncated' => false, 'timed_out' => false, 'quota_stopped' => false, 'quota_bytes' => 500 * 1024 * 1024, 'quota_exceeded' => false, 'writes_blocked' => false]);
        self::assertSame("ok\n[code de sortie 0]", $this->runCommand(new MockHttpClient($fine, 'http://sandbox:8080'))('echo ok'));
    }

    /**
     * Real case: the year was in the folder name (FDP/2026/), find -name "*2026*.pdf" found nothing,
     * and the model concluded that 2026 was missing.
     */
    public function testAnEmptyFindByNameSuggestsSearchingTheFolders(): void
    {
        $empty = new JsonMockResponse(['exit_code' => 0, 'stdout' => '', 'stderr' => '', 'truncated' => false, 'timed_out' => false]);
        $found = new JsonMockResponse(['exit_code' => 0, 'stdout' => "scratch/FDP/2026/janvier.pdf\n", 'stderr' => '', 'truncated' => false, 'timed_out' => false]);

        $output = $this->runCommand(new MockHttpClient($empty, 'http://sandbox:8080'))("find scratch/FDP/ -type f -name '*2026*.pdf'");
        self::assertStringContainsString('-name ne compare que le NOM du fichier', $output);
        self::assertStringContainsString("find scratch -path '*2026*'", $output, 'With the follow-up command to write.');

        self::assertStringNotContainsString('-name ne compare', $this->runCommand(new MockHttpClient($found, 'http://sandbox:8080'))("find scratch/FDP/ -name '*.pdf'"), 'Nothing to report when find finds something.');
        self::assertStringNotContainsString('-name ne compare', $this->runCommand(new MockHttpClient($empty, 'http://sandbox:8080'))("find scratch/FDP/ -path '*2026*'"), 'Nor without -name.');
        self::assertStringNotContainsString('-name ne compare', $this->runCommand(new MockHttpClient($empty, 'http://sandbox:8080'))('grep -rn -- -name scratch'), 'Nor for another command.');
    }

    /**
     * The call alone is answered by the worker (the jail has no
     * network), the article written in scratch/wikipedia/ for later commands.
     */
    public function testWikipediaAloneShowsTheOverviewAndKeepsTheArticle(): void
    {
        $conversation = $this->enterConversation();
        $client = new MockHttpClient(static fn (): never => throw new \LogicException('Nothing to run in the jail.'), 'http://sandbox:8080');

        $output = $this->runCommand($client, wikimedia: $this->okapi())('wikipedia "un okapi"');

        self::assertStringStartsWith("Wikipédia (fr) : Okapi, https://fr.wikipedia.org/wiki/Okapi\nArticle entier dans /work/scratch/wikipedia/Okapi.txt", $output, 'An absolute path: the commands it suggests work after a cd too.');
        self::assertStringContainsString("- Description\n", $output);
        self::assertStringContainsString("grep -n -i 'mot' /work/scratch/wikipedia/Okapi.txt]", $output);
        self::assertStringEndsWith('[code de sortie 0]', $output);
        self::assertStringEqualsFile(
            $this->base.'/users/7/conversations/'.$conversation.'/wikipedia/Okapi.txt',
            "Okapi\nSource : Wikipédia (fr), https://fr.wikipedia.org/wiki/Okapi\nLicence : CC BY-SA 4.0, texte lu le 2026-12-08\n\nL'okapi vit en forêt.\n\n== Description ==\nRayures.\n",
        );
    }

    public function testWikipediaFollowedByAPipeRunsTheRestOnTheFile(): void
    {
        $conversation = $this->enterConversation();
        $sent = null;
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): JsonMockResponse {
            \assert(\is_string($options['body']));
            $sent = json_decode($options['body'], true);

            return new JsonMockResponse(['exit_code' => 0, 'stdout' => "Rayures.\n", 'stderr' => '', 'truncated' => false, 'timed_out' => false]);
        }, 'http://sandbox:8080');

        $output = $this->runCommand($client, wikimedia: $this->okapi())('wikipedia Okapi | grep -i rayures');

        self::assertIsArray($sent);
        self::assertSame("cat '/work/scratch/wikipedia/Okapi.txt' | grep -i rayures", $sent['command'], 'An absolute path: the session may have changed directory.');
        self::assertSame("Rayures.\n[code de sortie 0]", $output);
        self::assertFileExists($this->base.'/users/7/conversations/'.$conversation.'/wikipedia/Okapi.txt');
    }

    /**
     * "C++" and "C" both became C.txt: the second article replaced the first one.
     */
    public function testTwoTitlesNeverShareAFile(): void
    {
        $conversation = $this->enterConversation();
        $wikimedia = new FakeWikimedia(articles: ['fr' => [
            'C' => ['text' => 'La lettre C.'],
            'C++' => ['text' => 'Un langage.'],
            'Tour Eiffel' => ['text' => 'Une tour.'],
        ]]);
        $command = $this->runCommand($this->noJail(), wikimedia: $wikimedia);

        $command('wikipedia C');
        $command('wikipedia "C++"');
        $command('wikipedia "Tour Eiffel"');

        $files = [];
        foreach (new Finder()->files()->in($this->base.'/users/7/conversations/'.$conversation.'/wikipedia')->sortByName() as $file) {
            $files[] = $file->getFilename();
        }
        self::assertCount(3, $files);
        self::assertMatchesRegularExpression('/^C-[0-9a-f]{8}\.txt$/', $files[0], 'A character dropped: a hash of the title follows.');
        self::assertSame('C.txt', $files[1]);
        self::assertSame('Tour_Eiffel.txt', $files[2], 'A space is an "_" in Wikipedia\'s titles: nothing to add.');
    }

    public function testWikipediaFallsBackToEnglish(): void
    {
        $this->enterConversation();
        $wikimedia = new FakeWikimedia(articles: ['en' => ['Quokka' => ['text' => 'A small wallaby.']]]);

        $output = $this->runCommand($this->noJail(), wikimedia: $wikimedia)('wikipedia Quokka');

        self::assertStringStartsWith('Wikipédia (en) : Quokka, https://en.wikipedia.org/wiki/Quokka', $output);
    }

    public function testWikipediaSaysWhenNoArticleIsFound(): void
    {
        $this->enterConversation();

        $this->expectException(ToolException::class);
        $this->expectExceptionMessageIsOrContains('aucun article Wikipédia pour « Atlantide engloutie » (cherché en fr puis en en)');
        $this->runCommand($this->noJail())('wikipedia "Atlantide engloutie" | head');
    }

    public function testWikipediaSaysWhenWikimediaCannotBeReached(): void
    {
        $this->enterConversation();
        $wikimedia = $this->okapi();
        $wikimedia->down = true;

        $this->expectException(ToolException::class);
        $this->expectExceptionMessageIsOrContains('Wikipédia ne répond pas');
        $this->runCommand($this->noJail(), wikimedia: $wikimedia)('wikipedia Okapi');
    }

    public function testWikipediaNeverWritesThroughALink(): void
    {
        $conversation = $this->enterConversation();
        $directory = $this->base.'/users/7/conversations/'.$conversation;
        $elsewhere = $this->base.'/ailleurs';
        new Filesystem()->mkdir([$directory, $elsewhere]);
        new Filesystem()->symlink($elsewhere, $directory.'/wikipedia');

        try {
            $this->runCommand($this->noJail(), wikimedia: $this->okapi())('wikipedia Okapi');
            self::fail('A link is refused.');
        } catch (ToolException $e) {
            self::assertStringContainsString("scratch/wikipedia n'est pas un dossier", $e->getMessage());
        }
        self::assertFileDoesNotExist($elsewhere.'/Okapi.txt');
    }

    public function testWikipediaNeedsAConversation(): void
    {
        $this->expectException(ToolException::class);
        $this->expectExceptionMessageIsOrContains('qui n\'existe que dans une conversation');
        $this->runCommand($this->noJail(), wikimedia: $this->okapi())('wikipedia Okapi');
    }

    public function testAnotherUseOfWikipediaGoesToTheJailAsTyped(): void
    {
        $this->enterConversation();
        $sent = null;
        $client = new MockHttpClient(static function (string $method, string $url, array $options) use (&$sent): JsonMockResponse {
            \assert(\is_string($options['body']));
            $sent = json_decode($options['body'], true);

            return new JsonMockResponse(['exit_code' => 2, 'stdout' => '', 'stderr' => 'wikipedia : …', 'truncated' => false, 'timed_out' => false]);
        }, 'http://sandbox:8080');

        $this->runCommand($client, wikimedia: $this->okapi())('cd scratch && wikipedia Okapi');

        self::assertIsArray($sent);
        self::assertSame('cd scratch && wikipedia Okapi', $sent['command'], 'sandbox/bin/wikipedia explains the call there.');
    }

    private function enterConversation(): string
    {
        $user = new User();
        new \ReflectionProperty(User::class, 'id')->setValue($user, 7);
        $conversation = Uuid::v7();
        $this->scope->enter($user, $conversation);

        return $conversation->toRfc4122();
    }

    private function noJail(): MockHttpClient
    {
        return new MockHttpClient(static fn (): never => throw new \LogicException('Nothing to run in the jail.'), 'http://sandbox:8080');
    }

    private function okapi(): FakeWikimedia
    {
        return new FakeWikimedia(
            articles: ['fr' => ['Okapi' => ['text' => "L'okapi vit en forêt.\n\n\n== Description ==\nRayures.\n\n== Liens externes ==\n"]]],
            search: ['fr' => ['un okapi' => 'Okapi']],
        );
    }
}
