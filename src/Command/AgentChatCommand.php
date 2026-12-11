<?php

declare(strict_types=1);

namespace App\Command;

use App\Chat\FailedTurn;
use App\Chat\TurnFailure;
use App\Chat\TurnRequest;
use App\Chat\TurnRunner;
use App\Chat\Usage;
use App\Context\ContextOverflow;
use App\Context\ContextStatus;
use App\Context\ConversationCompactor;
use App\Entity\Conversation;
use App\Entity\User;
use App\Model\ConnectorType;
use App\Model\ModelAvailability;
use App\Model\ModelCatalog;
use App\Model\ModelChoice;
use App\Model\ModelSelection;
use App\Repository\ConversationRepository;
use App\Repository\UserRepository;
use App\Sharing\LimitReached;
use App\Workspace\WorkspaceScope;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\InvalidOptionException;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * Step 2: multi-turn conversation, with a context gauge after each answer.
 *
 * The command keeps no history in memory: on each turn, it only sends the new
 * message with the conversation id, and the agent reloads the rest from the MessageStore.
 */
#[AsCommand(name: 'agent:chat', description: 'Chats with an agent over several turns (/compact, /status, /new, /quit)')]
final readonly class AgentChatCommand
{
    /**
     * @param ServiceProviderInterface<AgentInterface> $agents
     */
    public function __construct(
        #[AutowireLocator('ai.agent', indexAttribute: 'name')]
        private ServiceProviderInterface $agents,
        private MessageStoreInterface $store,
        private ConversationCompactor $compactor,
        private LocaleSwitcher $localeSwitcher,
        private UserRepository $users,
        private ConversationRepository $conversations,
        private EntityManagerInterface $entityManager,
        #[Autowire(env: 'APP_TIMEZONE')]
        private string $defaultTimezone,
        private ModelAvailability $availability,
        private ModelCatalog $catalog,
        private WorkspaceScope $workspaceScope,
        private ModelChoice $modelChoice,
        private ModelSelection $selection,
        private FailedTurn $failedTurn,
        private TurnRunner $runner,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option(description: 'Connector to use (its number in the admin section "Connectors"; default: the one made the default there, else the first OpenRouter one)', shortcut: 'c')] ?string $connector = null,
        #[Option(description: 'Id of a conversation to resume')] ?string $conversation = null,
        #[Option(description: 'Email of the owner account: its language, time zone and workspace, and the conversation shows on its home page')] ?string $user = null,
        #[Option(description: 'Language without --user: en or fr')] string $locale = 'en',
        #[Option(description: 'OpenRouter connector: another model to use, any OpenRouter id (e.g. deepseek/deepseek-v4-pro)')] ?string $model = null,
        #[Option(description: 'OpenRouter connector: providers allowed to serve the model, comma-separated, no fallback (e.g. deepseek)')] ?string $provider = null,
    ): int {
        $owner = null;
        if (null !== $user) {
            $owner = $this->users->findOneByEmail($user) ?? throw new InvalidOptionException(\sprintf('Compte "%s" introuvable.', $user));
            $locale = $owner->getLocale();
        }
        $timezone = $owner?->getTimezone() ?? $this->defaultTimezone;

        $connector ??= $this->catalog->defaultName() ?? '';
        // Same rules as the website: a model disabled by an admin must not be reloaded onto the GPU from the console.
        $allowed = $owner instanceof User ? $this->availability->isAvailableFor($owner, $connector) : $this->availability->isEnabled($connector);
        if (!$this->catalog->has($connector) || !$allowed) {
            throw new InvalidOptionException(\sprintf('Connector "%s" is not in the catalog, is disabled, its service does not answer or it is not allowed for this account.', $connector));
        }
        if ((null !== $model || null !== $provider) && ConnectorType::OpenRouter !== $this->catalog->typeOf($connector)) {
            throw new InvalidOptionException('--model and --provider apply to an OpenRouter connector only.');
        }
        $assistant = $this->agents->get($this->catalog->agentOf($connector));
        $id = null !== $conversation ? Uuid::fromString($conversation) : Uuid::v7();
        if (!$id instanceof UuidV7) {
            throw new InvalidOptionException('The conversation id must be a UUID v7.');
        }

        $io->title(\sprintf('Conversation %s with connector %s (%s, %s)', $id->toRfc4122(), $connector, $locale, $timezone));
        $io->text('Commands: /status, /compact, /new, /quit');
        $this->renderStatus($io, $this->compactor->status($this->store->load($id)));

        $providers = null === $provider ? [] : array_values(array_filter(array_map(trim(...), explode(',', $provider)), static fn (string $name): bool => '' !== $name));
        // For the whole session: turns, /compact and the context gauge use this model.
        $this->modelChoice->choose($connector, $model, $providers);
        if (null !== $model || null !== $provider) {
            $io->note(\sprintf('OpenRouter model: %s, providers: %s.', $model ?? 'default', [] === $providers ? 'OpenRouter routing' : implode(', ', $providers)));
        }

        try {
            while (true) {
                $text = $this->prompt($io);
                if (null === $text) {
                    // Ctrl+D or end of input: exit cleanly.
                    return Command::SUCCESS;
                }

                switch ($text) {
                    case '':
                        continue 2;
                    case '/quit':
                    case '/exit':
                        $io->text(\sprintf('To resume: agent:chat -c %s --conversation=%s', $connector, $id->toRfc4122()));

                        return Command::SUCCESS;
                    case '/new':
                        $id = Uuid::v7();
                        $io->success('New conversation '.$id->toRfc4122());
                        continue 2;
                    case '/status':
                        $this->renderStatus($io, $this->compactor->status($this->store->load($id)));
                        continue 2;
                    case '/compact':
                        $stored = $this->store->load($id);
                        // The summary is written in the user's language (translated prompts).
                        if ($this->localeSwitcher->runWithLocale($locale, fn (): bool => $this->compactor->compact($stored, $this->selection->model() ?? $this->catalog->modelOf($connector)))) {
                            // Same messages, metadata enriched with the summary: accepted by the append-only store.
                            $this->store->save($stored);
                        }
                        $this->renderStatus($io, $this->compactor->status($stored));
                        continue 2;
                }

                // Only the new message is sent, with the user's preferences in its metadata: the same turn as the
                // worker's (TurnRunner: guards and retries included), printed once it is over.
                // Commands run in the account's folder (_shared/ without --user), with this conversation's directory as scratch/.
                $this->workspaceScope->enter($owner, $id);
                $turnStart = \count($this->store->load($id));
                try {
                    $result = $this->runner->run($assistant, new TurnRequest($connector, $id, Message::ofUser($text), $turnStart, $locale, $timezone), new ConsoleTurnObserver($io));
                } catch (\Throwable $e) {
                    // Same as the worker: a resumed conversation does not show the model a turn without an answer.
                    $this->failedTurn->close($id, $turnStart, LimitReached::in($e)->kind ?? (ContextOverflow::isCausedBy($e) ? TurnFailure::CONTEXT_FULL : TurnFailure::FAILED), $locale);

                    throw $e;
                }
                $this->track($owner, $id, $text, $connector);
                $io->writeln(['', '<info>Agent</info>', $result->answer, '']);

                $usage = $result->usage;
                if ($usage instanceof Usage) {
                    $io->text(\sprintf(
                        '<comment>Reported by the provider for the turn: %d model calls, %d input tokens, %d output tokens%s (Ollama: cache not counted)</comment>',
                        $usage->calls,
                        $usage->promptTokens ?? 0,
                        $usage->completionTokens ?? 0,
                        null === $usage->cost ? '' : \sprintf(', $%.4f', $usage->cost),
                    ));
                }
                $this->renderStatus($io, $this->compactor->status($this->store->load($id)));
            }
        } finally {
            $this->modelChoice->reset();
        }
    }

    /**
     * Attaches the conversation to its owner (title = first message) so that it shows on their home page.
     */
    private function track(?User $owner, UuidV7 $id, string $firstMessage, string $connector): void
    {
        if (!$owner instanceof User) {
            return;
        }

        $conversation = $this->conversations->find($id);
        if (null === $conversation) {
            $this->entityManager->persist(new Conversation($id, $owner, $firstMessage, $connector));
        } else {
            $conversation->touch();
        }
        $this->entityManager->flush();
    }

    /**
     * In a real terminal, readline() provides line editing (arrows, Home/End) and history (↑/↓, Ctrl+R).
     * $io->ask() reads with fgets(): arrows arrive there as raw sequences (^[[D).
     * Outside a terminal (redirected input, tests), keep ask(), which reads any stream.
     */
    private function prompt(SymfonyStyle $io): ?string
    {
        if (!\function_exists('readline') || !stream_isatty(\STDIN)) {
            $answer = $io->ask('You');

            return \is_string($answer) ? trim($answer) : null;
        }

        $line = readline('You > ');
        if (false === $line) {
            return null;
        }
        $line = trim($line);
        if ('' !== $line) {
            readline_add_history($line);
        }

        return $line;
    }

    private function renderStatus(SymfonyStyle $io, ContextStatus $status): void
    {
        $cells = 30;
        $filled = min($cells, (int) round($status->ratio() * $cells));
        $marker = (int) round($status->limit / $status->window * $cells);
        $bar = '';
        for ($i = 0; $i < $cells; ++$i) {
            $bar .= $i < $filled ? '█' : ($i === $marker ? '│' : '░');
        }

        $io->text(\sprintf(
            '<comment>Context</comment> %s ~%d/%d tokens (%d %%, summarised beyond %d) · %d messages incl. %d summaries',
            $bar,
            $status->estimatedTokens,
            $status->window,
            (int) round($status->ratio() * 100),
            $status->limit,
            $status->totalMessages,
            $status->coveredMessages,
        ));
    }
}
