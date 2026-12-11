<?php

declare(strict_types=1);

namespace App\Chat;

use App\Markdown\Block\Choices;
use App\Markdown\TextSegment;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What the user answered to the ```choices blocks of an agent's text: sent as the next message, a plain text every
 * model reads ("1. No\n2. x = 4"), and kept in that message's metadata so that the questions show the answers ticked
 * once answered (ChoicesForm).
 */
final readonly class ChoiceAnswers
{
    public const string METADATA_KEY = 'harness_answers';

    /** A free answer longer than this is cut (the field says so with its maxlength). */
    public const int MAX_OTHER_LENGTH = 1000;

    /**
     * @param string                                        $asked   id of the stored agent message holding the questions
     * @param list<array{chosen: list<int>, other: string}> $answers one per question, in order
     */
    public function __construct(
        public string $asked,
        public array $answers,
    ) {
    }

    /**
     * The answers as submitted by the page, kept only where they fit the questions: an option out of range, a second
     * option for a one-answer question or a free answer where none is offered come from a forged request, and are left
     * out.
     *
     * @param list<TextSegment>   $questions TextSegments::questions() of the asked text
     * @param array<mixed, mixed> $chosen    by question number: an option index (radio) or a list of them (check boxes)
     * @param array<mixed, mixed> $others    by question number: the free answer
     */
    public static function submitted(string $asked, array $questions, array $chosen, array $others): self
    {
        $answers = [];
        foreach ($questions as $question) {
            $choices = $question->block;
            \assert($choices instanceof Choices);
            $picked = $chosen[$question->number] ?? [];
            $indexes = [];
            foreach (\is_array($picked) ? $picked : [$picked] as $index) {
                if (\is_scalar($index) && 1 === preg_match('/^\d+$/', (string) $index) && isset($choices->options[(int) $index])) {
                    $indexes[] = (int) $index;
                }
            }
            $indexes = array_values(array_unique($indexes));
            sort($indexes);
            $other = $others[$question->number] ?? '';
            $other = $choices->free && \is_string($other) ? mb_substr(trim($other), 0, self::MAX_OTHER_LENGTH) : '';
            $answers[] = ['chosen' => $choices->multiple ? $indexes : \array_slice($indexes, 0, 1), 'other' => $other];
        }

        return new self($asked, $answers);
    }

    /**
     * The answers kept with a user message, null for any other message.
     */
    public static function of(MessageInterface $message): ?self
    {
        return $message instanceof UserMessage ? self::fromMetadata($message->getMetadata()->get(self::METADATA_KEY)) : null;
    }

    /**
     * Read back from metadata (or from the queued turn, AgentTurn): null when absent or not in this shape.
     */
    public static function fromMetadata(mixed $value): ?self
    {
        if (!\is_array($value) || !\is_string($value['asked'] ?? null) || !\is_array($value['answers'] ?? null)) {
            return null;
        }
        $answers = [];
        foreach ($value['answers'] as $answer) {
            if (!\is_array($answer) || !\is_array($answer['chosen'] ?? null) || !\is_string($answer['other'] ?? null)) {
                return null;
            }
            $answers[] = ['chosen' => array_values(array_filter($answer['chosen'], \is_int(...))), 'other' => $answer['other']];
        }

        return new self($value['asked'], $answers);
    }

    /**
     * @return array{asked: string, answers: list<array{chosen: list<int>, other: string}>}
     */
    public function toMetadata(): array
    {
        return ['asked' => $this->asked, 'answers' => $this->answers];
    }

    /** Nothing chosen nor typed: nothing to send. */
    public function isEmpty(): bool
    {
        return !array_any($this->answers, static fn (array $answer): bool => [] !== $answer['chosen'] || '' !== $answer['other']);
    }

    /**
     * The message sent to the model and shown in the user's bubble: the answer alone for one question, else one
     * numbered line per question (the model wrote them in that order).
     *
     * @param list<TextSegment> $questions
     */
    public function text(array $questions, TranslatorInterface $translator): string
    {
        $lines = [];
        foreach ($questions as $position => $question) {
            $choices = $question->block;
            \assert($choices instanceof Choices);
            $answer = $this->answers[$position] ?? ['chosen' => [], 'other' => ''];
            $said = implode(', ', array_map(static fn (int $index): string => $choices->options[$index] ?? '', $answer['chosen']));
            // One question: the free answer as typed; in a list, on the question's line.
            $other = 1 === \count($questions) ? $answer['other'] : trim(preg_replace('/\s+/u', ' ', $answer['other']) ?? '');
            $said = match (true) {
                '' !== $said && '' !== $other => $said.' — '.$other,
                '' !== $said => $said,
                '' !== $other => $other,
                default => $translator->trans('chat.choices.no_answer'),
            };
            $lines[] = 1 === \count($questions) ? $said : ($position + 1).'. '.$said;
        }

        return implode("\n", $lines);
    }

    /**
     * The answer to one question (ChoicesForm, once answered).
     *
     * @return array{chosen: list<int>, other: string}
     */
    public function answer(int $number): array
    {
        return $this->answers[$number] ?? ['chosen' => [], 'other' => ''];
    }
}
