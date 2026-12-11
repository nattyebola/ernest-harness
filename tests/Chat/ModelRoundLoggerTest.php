<?php

declare(strict_types=1);

namespace App\Tests\Chat;

use App\Chat\ModelRoundLogger;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\FinishReason\FinishReason;
use Symfony\AI\Platform\FinishReason\FinishReasonCase;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\Content\Thinking;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Component\ErrorHandler\BufferingLogger;

final class ModelRoundLoggerTest extends TestCase
{
    public function testOneLinePerModelCallOfTheTurnOnly(): void
    {
        $call = new ToolCall('0', 'list_files', ['path' => '.']);
        $toolRound = Message::ofAssistant($call);
        $toolRound->getMetadata()->add('finish_reason', new FinishReason(FinishReasonCase::STOP, 'stop'));
        // The real case: 564 thinking tokens, then a normal stop with neither text nor tool.
        $thinkingOnly = new AssistantMessage(new Thinking(str_repeat('je réfléchis ', 10)));
        $thinkingOnly->getMetadata()->add('finish_reason', new FinishReason(FinishReasonCase::STOP, 'stop'));
        $thinkingOnly->getMetadata()->add('token_usage', new TokenUsage(promptTokens: 1513, completionTokens: 564));

        $logger = new BufferingLogger();
        new ModelRoundLogger($logger)->log(new MessageBag(
            Message::ofUser('Tour précédent'),
            Message::ofAssistant('Réponse précédente'),
            Message::ofUser('Question'),
            $toolRound,
            Message::ofToolCall($call, 'FDP.zip'),
            $thinkingOnly,
        ), from: 2);

        self::assertSame([
            'Model call: finish stop, ? tokens generated, thinking 0 chars, text 0 chars, tools: list_files',
            'Model call: finish stop, 564 tokens generated, thinking 130 chars, text 0 chars, tools: none',
        ], array_column($logger->cleanLogs(), 1));
    }
}
