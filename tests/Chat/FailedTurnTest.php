<?php

declare(strict_types=1);

namespace App\Tests\Chat;

use App\Chat\FailedTurn;
use App\Chat\TurnFailure;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * A turn that fails after its question was stored is closed in the history, so that the model does not read a
 * task it seems to have dropped on the next turn.
 */
final class FailedTurnTest extends KernelTestCase
{
    private UuidV7 $id;

    protected function setUp(): void
    {
        $this->id = Uuid::v7();
    }

    public function testATurnStoppedAfterAToolRoundEndsWithAMarkedNoteInTheOwnersLanguage(): void
    {
        $ls = new ToolCall('0', 'run_command', ['command' => 'ls scratch']);
        $this->store()->save(MessageBag::forId($this->id, Message::ofUser('Avant'), Message::ofAssistant('Réponse'), Message::ofUser('Liste'), Message::ofAssistant($ls), Message::ofToolCall($ls, 'a.txt')));

        self::assertTrue($this->failedTurn()->close($this->id, 2, TurnFailure::FAILED, 'fr'));

        $last = array_last($this->store()->load($this->id)->getMessages());
        self::assertInstanceOf(AssistantMessage::class, $last);
        self::assertTrue(FailedTurn::is($last));
        self::assertSame(TurnFailure::FAILED, FailedTurn::kindOf($last));
        self::assertSame('[Note du harness : ce tour s\'est arrêté sur une erreur interne, avant ta réponse. L\'utilisateur ne l\'a pas reçue.]', $last->asText());
        self::assertCount(6, $this->store()->load($this->id), 'Appended: nothing before it is rewritten.');
    }

    public function testAFullContextSaysSo(): void
    {
        $this->store()->save(MessageBag::forId($this->id, Message::ofUser('Question')));

        self::assertTrue($this->failedTurn()->close($this->id, 0, TurnFailure::CONTEXT_FULL, 'en'));

        $last = array_last($this->store()->load($this->id)->getMessages());
        self::assertInstanceOf(AssistantMessage::class, $last);
        self::assertSame(TurnFailure::CONTEXT_FULL, FailedTurn::kindOf($last));
        self::assertStringContainsString('no longer fit in your context', $last->asText() ?? '');
    }

    public function testAQuestionNeverStoredLeavesTheHistoryAlone(): void
    {
        $this->store()->save(MessageBag::forId($this->id, Message::ofUser('Avant'), Message::ofAssistant('Réponse')));

        self::assertFalse($this->failedTurn()->close($this->id, 2, TurnFailure::FAILED, 'fr'), 'The TurnProgress note shows the question instead.');
        self::assertFalse($this->failedTurn()->close($this->id, null, TurnFailure::FAILED, 'fr'), 'Turn never started.');
        self::assertCount(2, $this->store()->load($this->id));
    }

    public function testATurnThatAlreadyAnsweredIsNotClosedTwice(): void
    {
        // Failed during a guard's retry, before its message was stored: the answer is there.
        $this->store()->save(MessageBag::forId($this->id, Message::ofUser('Question'), Message::ofAssistant('Réponse')));

        self::assertFalse($this->failedTurn()->close($this->id, 0, TurnFailure::FAILED, 'fr'));
        self::assertCount(2, $this->store()->load($this->id));
    }

    private function failedTurn(): FailedTurn
    {
        return self::getContainer()->get(FailedTurn::class);
    }

    private function store(): MessageStoreInterface
    {
        return self::getContainer()->get('ai.message_store.doctrine.dbal.conversations');
    }
}
