<?php

declare(strict_types=1);

namespace App\Twig;

use App\Tool\RunCommand;
use Symfony\AI\Platform\Result\ToolCall;
use Twig\Attribute\AsTwigFilter;

/**
 * Every run_command call is a bash command line: the page shows it as one (a ```bash block under the tool's name) rather than as the JSON the model sent.
 */
final readonly class ShellCommandExtension
{
    /**
     * The command line of a run_command call, null for anything else (another tool, older arguments such as
     * "args"): those keep their JSON.
     */
    #[AsTwigFilter('shell_command')]
    public function shellCommand(ToolCall $call): ?string
    {
        $arguments = $call->getArguments();

        return RunCommand::NAME === $call->getName() && ['command'] === array_keys($arguments) && \is_string($arguments['command'])
            ? $arguments['command']
            : null;
    }

    /**
     * A Markdown fence the command cannot close: three backticks, or more than its longest run of them.
     */
    #[AsTwigFilter('code_fence')]
    public function codeFence(string $code): string
    {
        preg_match_all('/`+/', $code, $runs);
        $longest = max([0, ...array_map(strlen(...), $runs[0])]);

        return str_repeat('`', max(3, $longest + 1));
    }

    /**
     * A block's code as Markdown again, between fences it cannot close ("Show the code" under a figure, a map…): a
     * block opened with four backticks may hold three.
     */
    #[AsTwigFilter('fenced_code')]
    public function fencedCode(string $code, string $language): string
    {
        $fence = $this->codeFence($code);

        return $fence.$language."\n".rtrim($code)."\n".$fence;
    }
}
