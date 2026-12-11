<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Chat\TurnRequest;
use App\Chat\TurnRunner;
use App\Eval\EvalStep;
use App\Eval\SilentTurnObserver;
use App\Eval\Trial;
use App\Model\ModelCatalog;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * Action: one turn of the agent with the step's block of text as the question, through TurnRunner (the web chat's
 * turn). Several "When" steps make several turns of the same conversation. A failed turn fails the trial.
 */
#[AsTaggedItem('ask')]
final readonly class Ask implements EvalStep
{
    /**
     * @param ServiceProviderInterface<AgentInterface> $agents
     */
    public function __construct(
        #[AutowireLocator('ai.agent', indexAttribute: 'name')]
        private ServiceProviderInterface $agents,
        private TurnRunner $runner,
        private ModelCatalog $catalog,
        private MessageStoreInterface $store,
    ) {
    }

    public function run(Trial $trial, array $arguments, ?string $text): null
    {
        $question = trim($arguments['question'] ?? $text ?? throw new \InvalidArgumentException('No question: write it in quotes or as a block of text (""").'));
        $this->turn($trial, Message::ofUser($question));

        return null;
    }

    /**
     * One turn with the given question (AskWithFile: a question carrying its attachments).
     */
    public function turn(Trial $trial, UserMessage $question): void
    {
        $request = new TurnRequest($trial->connector, $trial->conversationId, $question, \count($this->store->load($trial->conversationId)), $trial->locale, $trial->timezone);
        $trial->addTurn($this->runner->run($this->agents->get($this->catalog->agentOf($trial->connector)), $request, new SilentTurnObserver()));
    }
}
