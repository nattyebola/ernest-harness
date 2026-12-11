<?php

declare(strict_types=1);

namespace App\Command;

use App\Model\ModelAvailability;
use App\Model\ModelCatalog;
use App\Model\ModelChoice;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * Step 0: a single turn, no tools. Checks that the whole chain works
 * (bundle -> Agent -> Platform -> OpenRouter or Ollama bridge -> API) and shows what the harness receives.
 *
 * Leaves nothing behind: the agent stores every call in the message store (ai_conversations), so the ping's history is
 * deleted after the answer. Its cost stays recorded (ModelCall): the money is spent.
 */
#[AsCommand(name: 'agent:ping', description: 'Sends a message to the agent and shows the answer and the tokens used')]
final readonly class AgentPingCommand
{
    /**
     * @param ServiceProviderInterface<AgentInterface> $agents every agent declared in ai.yaml, indexed by name
     */
    public function __construct(
        #[AutowireLocator('ai.agent', indexAttribute: 'name')]
        private ServiceProviderInterface $agents,
        private ModelAvailability $availability,
        private ModelCatalog $catalog,
        private ModelChoice $choice,
        private MessageStoreInterface $store,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'Message to send')] string $message = 'Introduce yourself in one sentence.',
        #[Option(description: 'Connector to use (its number in the admin section "Connectors"; default: the one made the default there, else the first OpenRouter one)', shortcut: 'c')] ?string $connector = null,
    ): int {
        $connector ??= $this->catalog->defaultName() ?? '';
        if (!$this->catalog->has($connector)) {
            throw new InvalidOptionException(\sprintf('Unknown connector "%s". Available: %s', $connector, implode(', ', $this->catalog->names())));
        }

        if (!$this->availability->isEnabled($connector)) {
            throw new InvalidOptionException(\sprintf('Connector "%s" is disabled by an administrator, or its service does not answer (Ollama stopped, no OpenRouter key).', $connector));
        }

        $io->note(\sprintf('Connector %s: %s', $connector, $this->catalog->adminLabelOf($connector)));
        // hrtime(): a monotonic duration, which neither Clock nor Stopwatch (microtime) measures.
        $start = hrtime(true);
        $this->choice->choose($connector);
        try {
            return $this->ping($io, $this->agents->get($this->catalog->agentOf($connector)), $message, $start);
        } finally {
            $this->choice->reset();
        }
    }

    private function ping(SymfonyStyle $io, AgentInterface $agent, string $message, float $start): int
    {
        $execution = $agent->call($message);

        // call() is lazy: the loop (model -> tools -> model) only runs on the first asText().
        $io->section('Agent loop');
        $answer = $execution->asText();

        $io->section('Model answer');
        $io->writeln($answer);

        // The metadata is what the harness "sees" besides the text: the basis of all observability.
        $usage = $execution->getMetadata()->get('token_usage');
        $io->section('What the harness sees');
        $io->definitionList(
            ['Status' => $execution->getStatus()->name],
            ['Duration' => \sprintf('%.1f s', (hrtime(true) - $start) / 1e9)],
            ['Input tokens' => $usage instanceof TokenUsageInterface ? $usage->getPromptTokens() : 'n/a'],
            ['Output tokens' => $usage instanceof TokenUsageInterface ? $usage->getCompletionTokens() : 'n/a'],
            ['Messages in the context' => \count($execution->getMessages())],
        );

        $this->store->delete($execution->getMessages()->getId());

        return Command::SUCCESS;
    }
}
