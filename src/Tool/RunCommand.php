<?php

declare(strict_types=1);

namespace App\Tool;

use App\Chat\StopSignal;
use App\Context\ContextWindows;
use App\Sandbox\JailBusy;
use App\Sandbox\JailRefusal;
use App\Wikipedia\WikipediaCommand;
use App\Wikipedia\WikipediaCommandLine;
use App\Workspace\Library;
use App\Workspace\Workspace;
use App\Workspace\WorkspaceScope;
use Symfony\AI\Agent\Toolbox\Attribute\AsTool;
use Symfony\AI\Agent\Toolbox\Exception\ToolExecutionExceptionInterface;
use Symfony\AI\Platform\Tool\ToolEffectHints;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsTool(
    name: RunCommand::NAME,
    // The only tool: the model usually types ```shell blocks (src/Terminal/), which become calls to it.
    // The tool name hammered in and a complete call example: without them, qwen3:14b called a phantom "extract" tool.
    // This wording is not measured on OpenRouter models yet (docs/run-command.md). The text is in the `prompts`
    // translation domain, in the turn's language (TranslatedToolbox).
    description: 'tool.run_command.description',
    // rm destroys, within scratch/ only (the jail mounts everything else read-only): honest hints, but nothing asks for
    // approval: the jail is the boundary.
    effectHints: new ToolEffectHints(readOnlyHint: false, destructiveHint: true, idempotentHint: false),
)]
final readonly class RunCommand
{
    public const string NAME = 'run_command';
    /** How often a stop request is looked at while a command runs (StopSignal reads the database at most every 0.2 s). */
    private const float STOP_CHECK_SECONDS = 0.25;
    /** The sandbox's error codes the model is told (sandbox/server.php), each a `tool.error.<code>` key. */
    private const array SANDBOX_ERRORS = [...JailBusy::REASONS, ...JailRefusal::REASONS];

    public function __construct(
        private Workspace $workspace,
        private WorkspaceScope $scope,
        private Library $library,
        #[Target('sandbox.client')]
        private HttpClientInterface $sandbox,
        private ContextWindows $windows,
        private StopSignal $stop,
        private SandboxSessions $sessions,
        private WikipediaCommand $wikipedia,
        // The turn's locale (LocaleSwitcher::runWithLocale): the note of an internal failure in the owner's language.
        private TranslatorInterface $translator,
        // Outside a turn of an account (agent:chat without --user): the jail's clock follows the app's default.
        #[Autowire(env: 'APP_TIMEZONE')]
        private string $defaultTimezone,
    ) {
    }

    /**
     * @param string $command tool.run_command.command
     */
    public function __invoke(string $command): string
    {
        try {
            return $this->run($command);
        } catch (ToolExecutionExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            // symfony/ai would only tell "An error occurred", and the model concluded the files did not exist.
            throw $this->internalFailure($e);
        }
    }

    private function run(string $command): string
    {
        // Creates the user's directory and the work directory (the sandbox would create the latter too).
        $this->workspace->workDirectory();

        // The jail has no network: a `wikipedia "Title"` call at the start is fetched here first, then
        // printed, or replaced by a cat of the article's file for the rest of the line.
        $wikipedia = $this->wikipedia->prepare($command);
        if (null !== $wikipedia?->output) {
            return $this->format(['exit_code' => 0, 'stdout' => $wikipedia->output]);
        }

        $conversationId = $this->scope->conversationId();
        $conversation = $conversationId?->toRfc4122();
        try {
            $response = $this->sandbox->request('POST', '/bash', ['json' => [
                'root' => $this->workspace->relativeRoot(),
                'conversation' => $conversation,
                'command' => $wikipedia->command ?? $command,
                'timezone' => $this->scope->user()?->getTimezone() ?? $this->defaultTimezone,
                // One shell per conversation, kept between commands like a terminal window (cd, variables).
                'session' => null !== $conversation,
                // The reference documents, read-only at /library/admin.
                'library' => $this->library->relativeRoot(),
            ]]);
            if ($conversationId instanceof Uuid) {
                $this->interruptOnStop($response, $conversationId);
            }
            /** @var array{error?: string, code?: string, exit_code?: int, stdout?: string, stderr?: string, truncated?: bool, timed_out?: bool, quota_stopped?: bool, processes_stopped?: bool, quota_bytes?: int, quota_exceeded?: bool, writes_blocked?: bool, session?: string|null, session_ended?: bool} $result */
            $result = $response->toArray(false);
        } catch (ExceptionInterface $e) {
            throw new ToolException($this->note('tool.error.unreachable', ['cause' => $e->getMessage()]), previous: $e);
        }

        if (isset($result['error'])) {
            // The sandbox speaks no language: what the model can act on (a busy sandbox, a command refused) comes with
            // a code, told in the turn's language. Anything else is the sandbox or the harness breaking (its log has
            // the cause), not the command: same note as a crash here.
            $code = $result['code'] ?? null;
            if (\in_array($code, self::SANDBOX_ERRORS, true)) {
                throw new ToolException($this->note('tool.error.'.$code));
            }

            throw $this->internalFailure(new \RuntimeException(\sprintf('Sandbox (%d): %s', $response->getStatusCode(), $result['error'])));
        }

        return $this->format($result).$this->hint($command, $result);
    }

    /**
     * A note of the harness in the turn's language. Numbers go as strings: ICU would format them by locale ("1 050").
     *
     * @param array<string, int|string> $parameters
     */
    private function note(string $key, array $parameters = []): string
    {
        return $this->translator->trans($key, array_map(strval(...), $parameters), 'prompts');
    }

    private function internalFailure(\Throwable $cause): InternalFailure
    {
        return new InternalFailure($this->translator->trans('agent.tool.internal_failure', domain: 'prompts'), $cause);
    }

    /**
     * Waits for the command in short steps: a stop asked meanwhile kills the conversation's shell, and the
     * sandbox answers at once instead of after the command. The session is lost, as
     * after a timeout; the turn ends anyway.
     *
     * @throws ExceptionInterface
     */
    private function interruptOnStop(ResponseInterface $response, Uuid $conversation): void
    {
        $interrupted = false;
        // A wait ends the stream it came from (the real client streams that response no further): a new one each time,
        // until the last chunk. The answer (session ended) follows an interruption.
        do {
            $waited = false;
            foreach ($this->sandbox->stream($response, self::STOP_CHECK_SECONDS) as $chunk) {
                if ($chunk->isTimeout()) {
                    $waited = true;
                    if (!$interrupted && $this->stop->requested()) {
                        $this->sessions->interrupt($conversation);
                        $interrupted = true;
                    }

                    break;
                }
                if ($chunk->isLast()) {
                    return;
                }
            }
        } while ($waited);
    }

    /**
     * Hint when an empty output is likely to be misread. Real case (qwen3:14b): find -name "*2026*.pdf" found
     * nothing, because the year was in the DIRECTORY name (FDP/2026/); the model concluded it was missing.
     *
     * @param array{exit_code?: int, stdout?: string, ...} $result
     */
    private function hint(string $command, array $result): string
    {
        if (1 !== preg_match('/\bfind\b.*\s-i?name\s/', $command) || '' !== trim($result['stdout'] ?? '') || 0 !== ($result['exit_code'] ?? -1)) {
            return '';
        }

        return "\n".$this->note('tool.output.find_hint');
    }

    /**
     * Output sized to the model's window: layout whitespace compressed, then cut at a whole line.
     *
     * pdftotext aligns its columns with dozens of spaces: "Salaire brut ⏘⏘⏘…⏘ 3 237,00". Only runs of 3 or more
     * blanks are reduced: the single space inside a number ("3 237,00") stays intact.
     */
    private function fitToContext(string $stdout): string
    {
        $compacted = (string) preg_replace('/[ \t\x{00A0}]{3,}/u', '  ', $stdout);
        // What the model sees is no longer the exact text: a pattern copied as is ("Cumuls  Brut") would find
        // nothing in the file (real case: 95 spaces between the two words).
        $note = $compacted === $stdout ? '' : "\n".$this->note('tool.output.spaces');
        $stdout = $compacted;
        $max = $this->windows->toolOutputBudget();
        if (mb_strlen($stdout) <= $max) {
            return $stdout.$note;
        }

        $kept = mb_substr($stdout, 0, $max);
        $kept = mb_substr($kept, 0, max(0, (int) mb_strrpos($kept, "\n")));

        return $kept."\n".$this->note('tool.output.cut', [
            'shown' => substr_count($kept, "\n") + 1,
            'total' => substr_count($stdout, "\n") + 1,
            'max' => $max,
        ]).$note;
    }

    /**
     * @param array{exit_code?: int, stdout?: string, stderr?: string, truncated?: bool, timed_out?: bool, quota_stopped?: bool, processes_stopped?: bool, quota_bytes?: int, quota_exceeded?: bool, writes_blocked?: bool, session?: string|null, session_ended?: bool} $result
     */
    private function format(array $result): string
    {
        $session = $result['session'] ?? null;
        $quota = intdiv($result['quota_bytes'] ?? 0, 1024 * 1024);
        $lines = [];
        if ($result['timed_out'] ?? false) {
            $lines[] = $this->note('tool.output.timed_out');
        }
        if ($result['quota_stopped'] ?? false) {
            $lines[] = $this->note('tool.output.quota_stopped', ['quota' => $quota]);
        }
        if ($result['processes_stopped'] ?? false) {
            $lines[] = $this->note('tool.output.processes_stopped');
        }
        if ($result['truncated'] ?? false) {
            $lines[] = $this->note('tool.output.truncated');
        }
        // sandbox/bin/wikipedia's marker, on stderr or redirected to stdout (2>&1).
        $usage = $this->note('tool.wikipedia.usage');
        $stdout = $this->fitToContext(str_replace(WikipediaCommandLine::USAGE, $usage, rtrim($result['stdout'] ?? '')));
        $stderr = str_replace(WikipediaCommandLine::USAGE, $usage, rtrim($result['stderr'] ?? ''));
        $lines[] = '' === $stdout ? $this->note('tool.output.empty') : $stdout;
        if ('' !== $stderr) {
            $lines[] = $this->note('tool.output.errors')."\n".$stderr;
        }
        // The exit code matters: grep returns 1 when it finds nothing, that is not a failure.
        $lines[] = $this->note('tool.output.exit_code', ['code' => $result['exit_code'] ?? -1]);
        if (($result['quota_exceeded'] ?? false) || ($result['writes_blocked'] ?? false)) {
            $lines[] = $this->note('tool.output.quota_exceeded', ['quota' => $quota]);
        }
        // Persistent shell: the model must know when cd and variables are gone. No cause given (another timezone, the
        // account's folder replaced, a session stopped while idle or to make room, a shell that died between commands).
        if ('restarted' === $session) {
            array_unshift($lines, $this->note('tool.output.session_restarted'));
        }
        if (null !== $session && ($result['session_ended'] ?? false)) {
            $lines[] = $this->note('tool.output.session_ended');
        }

        return implode("\n", $lines);
    }
}
