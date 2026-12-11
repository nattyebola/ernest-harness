<?php

declare(strict_types=1);

namespace App\Tests\Context;

use App\Context\ConversationCompactor;
use App\Context\MessageText;
use App\Context\PromptOverhead;
use App\Context\TokenCalibration;
use App\Context\TokenEstimator;
use App\Entity\ModelCall;
use App\Tests\MockOllama;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\DatePoint;
use Symfony\Component\Uid\Uuid;

/**
 * The context is counted from the provider's own figures as much as possible, and estimated only for what was not
 * sent yet.
 */
final class TokenCalibrationTest extends KernelTestCase
{
    private const string MODEL = 'qwen/qwen4-max';

    protected function setUp(): void
    {
        self::bootKernel();
        MockOllama::reset();
    }

    public function testAModelsCharactersPerTokenAreLearnedFromItsCallsWithoutAttachments(): void
    {
        $calibration = self::getContainer()->get(TokenCalibration::class);
        for ($i = 0; $i < 19; ++$i) {
            $this->call(sentChars: 2200, promptTokens: 1000);
        }
        // Calls with a photo do not count: its tokens are a fixed guess, not text.
        $this->call(sentChars: 100, promptTokens: 2000, attachmentTokens: 1600);
        self::assertSame(TokenEstimator::CHARS_PER_TOKEN, $calibration->charsPerToken(self::MODEL), 'Too few calls: the default.');

        self::getContainer()->get('openrouter.cache')->clear();
        $this->call(sentChars: 2200, promptTokens: 1000);

        self::assertEqualsWithDelta(2.2, $calibration->charsPerToken(self::MODEL), 0.001);
        self::assertSame(TokenEstimator::CHARS_PER_TOKEN, $calibration->charsPerToken('qwen3:14b'), 'A local model is never recorded.');
    }

    public function testTheGaugeStartsFromTheRealTokensOfTheLastCallAndEstimatesWhatCameSince(): void
    {
        $compactor = self::getContainer()->get(ConversationCompactor::class);
        $conversation = new MessageBag(Message::ofUser('Lis le README.'));
        $conversation->getMetadata()->add(ConversationCompactor::MODEL_KEY, self::MODEL);
        self::assertTrue($conversation->getId() instanceof Uuid);
        $before = $compactor->status($conversation)->estimatedTokens;

        // The provider counted 5,000 tokens for exactly what the gauge measures now.
        $this->call(sentChars: $this->charsOf($conversation), promptTokens: 5000, conversation: $conversation->getId());
        self::assertSame(5000, $compactor->status($conversation)->estimatedTokens, sprintf('The real figure, not the estimate (%d).', $before));

        // A command's output arrives: only it is estimated (at 3.5 characters per token, the model having few calls).
        $call = new ToolCall('call_1', 'run_command', ['command' => 'cat README.md']);
        $conversation = $conversation->with(Message::ofAssistant($call))->with(Message::ofToolCall($call, str_repeat('a', 6965)));
        $added = new TokenEstimator()->estimate(\array_slice($conversation->getMessages(), 1));

        self::assertEqualsWithDelta(5000 + $added, $compactor->status($conversation)->estimatedTokens, 1);
    }

    private function charsOf(MessageBag $conversation): int
    {
        $chars = mb_strlen(self::getContainer()->get(PromptOverhead::class)->of($conversation, self::MODEL));
        foreach ($conversation->getMessages() as $message) {
            $chars += mb_strlen(MessageText::of($message));
        }

        return $chars;
    }

    private function call(int $sentChars, int $promptTokens, int $attachmentTokens = 0, ?Uuid $conversation = null): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist(new ModelCall(
            createdAt: new DatePoint(),
            model: self::MODEL,
            cost: 0.001,
            conversationId: $conversation,
            promptTokens: $promptTokens,
            completionTokens: 10,
            sentChars: $sentChars,
            attachmentTokens: $attachmentTokens,
        ));
        $entityManager->flush();
    }
}
