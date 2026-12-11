<?php

declare(strict_types=1);

namespace App\Tests\Terminal;

use App\Terminal\TerminalBlockListener;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Event\ResultConvertedEvent;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\MultiPartResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallComplete;
use Symfony\AI\Platform\Result\Stream\Delta\ToolCallStart;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Result\ToolCall;
use Symfony\AI\Platform\Result\ToolCallResult;
use Symfony\AI\Platform\Tool\ExecutionReference;
use Symfony\AI\Platform\Tool\Tool;

/**
 * The listener as the platform calls it, once a model's answer is converted.
 */
final class TerminalBlockListenerTest extends TestCase
{
    private const string ANSWER = "Je compte les lignes.\n```shell\nwc -l scratch/*.txt\n```\n10 scratch/a.txt (sortie imaginée)";

    /**
     * @param array<string, mixed> $options
     */
    private function convert(ResultInterface $result, array $options = ['tools' => ['run_command']]): ResultInterface
    {
        $event = new ResultConvertedEvent(new Model('qwen3:14b'), $result, $options);
        new TerminalBlockListener()($event);

        return $event->getResult();
    }

    public function testABashBlockBecomesARunCommandCallAndTheTextStopsAfterIt(): void
    {
        $text = new TextResult(self::ANSWER);
        $text->getMetadata()->add('token_usage', 'kept');

        $result = $this->convert($text, ['tools' => [new Tool(new ExecutionReference(self::class), 'run_command', 'x')]]);

        self::assertInstanceOf(MultiPartResult::class, $result);
        [$kept, $calls] = $result->getContent();
        self::assertInstanceOf(TextResult::class, $kept);
        self::assertSame("Je compte les lignes.\n```shell\nwc -l scratch/*.txt\n```", $kept->getContent());
        self::assertInstanceOf(ToolCallResult::class, $calls);
        $call = $calls->getContent()[0];
        self::assertSame('run_command', $call->getName());
        self::assertSame(['command' => 'wc -l scratch/*.txt'], $call->getArguments());
        self::assertSame('kept', $result->getMetadata()->get('token_usage'));

        // The tools option as the platform has already formatted it for Ollama when the result is converted.
        $ollama = ['tools' => [['type' => 'function', 'function' => ['name' => 'run_command', 'parameters' => []]]]];
        self::assertInstanceOf(MultiPartResult::class, $this->convert(new TextResult(self::ANSWER), $ollama));
    }

    public function testNothingChangesWithoutRunCommandOrWhenTheModelAlreadyCallsATool(): void
    {
        $text = new TextResult(self::ANSWER);
        self::assertSame($text, $this->convert($text, []), 'A summary request offers no tool.');
        self::assertSame($text, $this->convert($text, ['tools' => ['read_file']]));

        $json = new ToolCallResult([new ToolCall('0', 'run_command', ['command' => 'ls'])]);
        self::assertSame($json, $this->convert($json));

        $plain = new TextResult('Voici la réponse, sans commande.');
        self::assertSame($plain, $this->convert($plain));

        // An example written for the user stays an answer.
        $example = new TextResult("Pour lister un dossier :\n```bash\nls -la\n```\nL'option -a montre aussi les fichiers cachés.");
        self::assertSame($example, $this->convert($example));
    }

    public function testAStreamedBlockEmitsTheCallWhenItClosesAndDropsWhatFollows(): void
    {
        $chunks = ["Je compte.\n```she", "ll\nwc -l scratch/*.txt\n``", "`\n10 scratch/a.txt", ' (imaginé)'];
        $stream = new StreamResult((static function () use ($chunks): \Generator {
            foreach ($chunks as $chunk) {
                yield new TextDelta($chunk);
            }
        })());

        $result = $this->convert($stream);
        $deltas = iterator_to_array($result instanceof StreamResult ? $result->getContent() : [], false);

        $text = implode('', array_map(static fn (\Symfony\AI\Platform\Result\Stream\Delta\DeltaInterface $delta): string => $delta instanceof TextDelta ? $delta->getText() : '', $deltas));
        self::assertSame("Je compte.\n```shell\nwc -l scratch/*.txt\n```", $text);
        $last = end($deltas);
        self::assertInstanceOf(ToolCallComplete::class, $last);
        self::assertSame(['command' => 'wc -l scratch/*.txt'], $last->getToolCalls()[0]->getArguments());

        // What the history keeps: the text up to the block, and the call.
        self::assertInstanceOf(StreamResult::class, $result);
        $message = $result->getAssistantMessage();
        self::assertTrue($message->hasToolCalls());
        self::assertStringNotContainsString('imaginé', (string) $message->asText());
    }

    /**
     * A real run: the model typed the block AND called the tool for the same command; both ran.
     */
    public function testABlockFollowedByANativeCallRunsOnce(): void
    {
        $native = new ToolCall('call_1', 'run_command', ['command' => 'echo x >> scratch/a.csv']);

        $calls = $this->streamedCalls([new TextDelta("Ajout :\n```shell\necho x >> scratch/a.csv\n```\n"), new ToolCallStart('call_1', 'run_command'), new ToolCallComplete([$native])]);

        self::assertCount(1, $calls);
        self::assertStringStartsWith('terminal-', $calls[0]->getId());
    }

    public function testANativeCallFirstWinsAndTheTextAfterItIsNotConverted(): void
    {
        $native = new ToolCall('call_1', 'run_command', ['command' => 'ls']);

        $calls = $this->streamedCalls([new ToolCallStart('call_1', 'run_command'), new ToolCallComplete([$native]), new TextDelta("```shell\nrm -rf scratch/*\n```")]);

        self::assertSame([$native], $calls);
    }

    /**
     * @param list<\Symfony\AI\Platform\Result\Stream\Delta\DeltaInterface> $deltas
     *
     * @return list<ToolCall>
     */
    private function streamedCalls(array $deltas): array
    {
        $result = $this->convert(new StreamResult((static function () use ($deltas): \Generator {
            yield from $deltas;
        })()));
        self::assertInstanceOf(StreamResult::class, $result);

        $calls = [];
        foreach ($result->getContent() as $delta) {
            if ($delta instanceof ToolCallComplete) {
                $calls = [...$calls, ...$delta->getToolCalls()];
            }
        }

        return $calls;
    }
}
