<?php

declare(strict_types=1);

namespace App\Chat\Guard;

use App\Attachment\Attachments;
use App\Attachment\ReadableKinds;
use App\Chat\TurnRetry;
use App\Context\MessageText;
use App\Markdown\Block\FigureBlock;
use App\Markdown\Block\MapBlock;
use App\Markdown\Block\SceneBlock;
use App\Markdown\TextSegments;
use App\Model\ModelSelection;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\ToolCallMessage;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Guard: amounts in the answer that no tool displayed were computed in the model's head.
 *
 * Measured (qwen3:14b, synthetic payslips): even with awk and montant() available, the model often copies
 * the figures from a grep and adds them up itself, getting it wrong (bonus forgotten, a single month × 12, made-up
 * number of months). A result computed by awk, on the other hand, shows up in the tool output. The harness then
 * retries the turn once, with a message that the thread shows as a note.
 *
 * Only amounts count ("3 237,00", "43 881", "12,50"): not years, months or small integers.
 *
 * Not checked while the model sees a photo or a PDF joined to the conversation: it
 * reads amounts there that no tool can display (no OCR in the sandbox), and a retry would send it searching the files
 * for them.
 */
#[AsTaggedItem(self::NAME, priority: 10)]
final readonly class UngroundedAmounts implements AnswerGuard
{
    public const string NAME = 'ungrounded_amounts';

    // Grouped by thousands (space, no-break space, narrow no-break space, dot, comma), optional decimals; or two decimals.
    private const string AMOUNT = '/-?\d{1,3}(?:[ \x{00A0}\x{202F}.,]\d{3})+(?:[.,]\d{1,2})?(?!\d)|-?\d+[.,]\d{2}(?!\d)/u';
    // In tool outputs, also awk's bare numbers (43881.14, 43881.1 with the default %.6g format).
    // Never the tail of a grouped amount: "495.62" in "3 495.62" is precisely the $NF trap.
    private const string NUMBER = '/(?<![\d.,])(?<!\d[ \x{00A0}\x{202F}])-?\d+(?:[.,]\d+)?(?:e[+-]?\d+)?/iu';
    // What an SVG does not show as text: its style sheet, its comments, its tags with their attributes.
    private const string SVG_MARKUP = '/<style\b.*?<\/style\s*>|<!--.*?-->|<[^>]*>/is';
    // Tolerated gap: the 6 significant digits of an awk "print"; an amount without decimals, rounded to the unit.
    private const float RELATIVE_TOLERANCE = 1e-5;

    public function __construct(
        private TranslatorInterface $translator,
        private TextSegments $segments,
        private ReadableKinds $readable,
        private ModelSelection $selection,
        private Attachments $attachments,
    ) {
    }

    public function check(GuardedTurn $turn): ?GuardRetry
    {
        if ($this->seesAttachments($turn)) {
            return null;
        }
        // A map's coordinates are not amounts ("28.12 ; -15.43" would be sent back for awk), nor a scene's
        // positions and sizes; UndrawableMaps and UndrawableScenes check those blocks.
        $blocks = [...$this->segments->codesOf($turn->text, MapBlock::LANGUAGE), ...$this->segments->codesOf($turn->text, SceneBlock::LANGUAGE)];
        $text = str_replace($blocks, '', $turn->text);
        // Nor are a figure's ("0 200 200" in a viewBox); the labels it shows are read like the rest of the answer. A line
        // break in place of each tag: two labels side by side ("10", "200") never make one amount.
        foreach ($this->segments->codesOf($turn->text, FigureBlock::LANGUAGE) as $figure) {
            $text = str_replace($figure, (string) preg_replace(self::SVG_MARKUP, "\n", $figure), $text);
        }
        $ungrounded = self::in($text, $turn->conversation, $turn->turnStart);
        if ([] === $ungrounded) {
            return null;
        }

        return new GuardRetry($this->translator->trans('agent.retry.ungrounded', ['amounts' => implode(' ; ', $ungrounded)], 'prompts'), $ungrounded);
    }

    /**
     * Whether the model is shown a photo or PDF of the conversation: AttachmentsInputProcessor's own choice (its
     * connector, the kinds its model reads, the files still as they were sent).
     */
    private function seesAttachments(GuardedTurn $turn): bool
    {
        return [] !== $this->attachments->latestSent($turn->conversation->getMessages(), $this->readable->ofCalledModel($this->selection->model()));
    }

    /**
     * The answer's amounts (as written) missing from the tool results and the user's messages.
     * Empty if the turn called no tool: a conversational answer has nothing to justify.
     *
     * @param int $turnStart number of messages in the conversation before this turn
     *
     * @return list<string>
     */
    public static function in(string $answer, MessageBag $conversation, int $turnStart): array
    {
        $messages = $conversation->getMessages();
        $turn = \array_slice($messages, $turnStart);
        if ([] === array_filter($turn, static fn (MessageInterface $m): bool => $m instanceof ToolCallMessage)) {
            return [];
        }

        $known = [];
        foreach ($messages as $message) {
            $source = match (true) {
                $message instanceof ToolCallMessage => MessageText::of($message),
                // A guard's retry may quote the amounts it doubts: never a source.
                $message instanceof UserMessage && null === TurnRetry::guardOf($message) => $message->asText() ?? '',
                default => '',
            };
            array_push($known, ...self::amounts($source), ...self::numbers($source));
        }

        $ungrounded = [];
        preg_match_all(self::AMOUNT, $answer, $matches);
        foreach (array_unique($matches[0]) as $written) {
            $value = self::parse($written);
            $tolerance = max(1 === preg_match('/[.,]\d{1,2}$/', $written) ? 0.01 : 0.5, abs($value) * self::RELATIVE_TOLERANCE);
            $grounded = array_any($known, static fn (float $k): bool => abs($k - $value) <= $tolerance);
            if (!$grounded) {
                $ungrounded[] = $written;
            }
        }

        return $ungrounded;
    }

    /**
     * @return list<float>
     */
    private static function amounts(string $text): array
    {
        preg_match_all(self::AMOUNT, $text, $matches);

        return array_map(self::parse(...), $matches[0]);
    }

    /**
     * @return list<float>
     */
    private static function numbers(string $text): array
    {
        preg_match_all(self::NUMBER, $text, $matches);

        return array_map(static fn (string $n): float => (float) str_replace(',', '.', $n), $matches[0]);
    }

    /**
     * "3 237,00" → 3237.0; "3.237" (group of 3 digits) → 3237.0; "12,5" → 12.5.
     */
    private static function parse(string $written): float
    {
        $digits = (string) preg_replace('/\D/', '', $written);
        $sign = str_starts_with($written, '-') ? -1 : 1;
        if (1 === preg_match('/[.,](\d{1,2})$/', $written, $decimals)) {
            return $sign * (float) (substr($digits, 0, -\strlen($decimals[1])).'.'.$decimals[1]);
        }

        return $sign * (float) $digits;
    }
}
