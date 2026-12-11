<?php

declare(strict_types=1);

namespace App\Tests\Attachment;

use App\Attachment\Attachment;
use App\Chat\TurnMarker;
use App\Context\TokenEstimator;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageInterface;

/**
 * Which attachments go again with a call: the latest four of the conversation that the model can read, a PDF of
 * more than 20 pages or of unknown length only named.
 */
final class AttachmentTest extends TestCase
{
    public function testTheLatestFourReadableOnesAreSentInTheConversationOrder(): void
    {
        $messages = [
            $this->question('q1', $this->image('scratch/a.jpg')),
            Message::ofAssistant('Vu.'),
            $this->question('q2', $this->image('scratch/b.jpg'), $this->pdf('scratch/c.pdf', 3)),
            Message::ofAssistant('Lu.'),
            $this->question('q3', $this->image('scratch/d.jpg'), $this->image('scratch/e.jpg')),
            $this->question('q4'),
        ];

        $sent = Attachment::latest($messages, static fn (): bool => true);

        self::assertSame([2, 4], array_keys($sent), 'The first photo is the fifth from the end: left out.');
        self::assertSame(['scratch/b.jpg', 'scratch/c.pdf'], $this->paths($sent[2]));
        self::assertSame(['scratch/d.jpg', 'scratch/e.jpg'], $this->paths($sent[4]));
    }

    public function testWhatTheModelCannotReadLeavesRoomForOlderOnes(): void
    {
        $messages = [
            $this->question('q1', $this->image('scratch/a.jpg')),
            $this->question('q2', $this->pdf('scratch/b.pdf', 2), $this->pdf('scratch/long.pdf', 21), $this->pdf('scratch/illisible.pdf', null)),
        ];

        self::assertSame([0 => ['scratch/a.jpg']], array_map($this->paths(...), Attachment::latest($messages, static fn (Attachment $attachment): bool => Attachment::IMAGE === $attachment->kind())));
        self::assertSame(['scratch/b.pdf'], $this->paths(Attachment::latest($messages, static fn (): bool => true)[1]), 'Over 20 pages, or of unknown length: only named.');
    }

    public function testAMalformedDescriptionIsIgnored(): void
    {
        $question = Message::ofUser('q');
        $question->getMetadata()->add(Attachment::METADATA_KEY, [['path' => 'scratch/a.jpg'], 'x', ['path' => 'scratch/b.txt', 'type' => 'text/plain', 'sha256' => 'f']]);

        self::assertSame([], Attachment::of($question));
        self::assertSame([], Attachment::of(Message::ofAssistant('Bonjour')));
    }

    public function testTheContextEstimateCountsTheAttachmentsSentAgain(): void
    {
        $estimator = new TokenEstimator();
        $plain = $estimator->estimate([$this->question('Lis ceci')]);

        $question = $this->question('Lis ceci', $this->image('scratch/a.jpg'), $this->pdf('scratch/b.pdf', 3));

        self::assertSame($plain + Attachment::IMAGE_TOKENS + 3 * Attachment::PDF_PAGE_TOKENS, $estimator->estimate([$question], '', [Attachment::IMAGE, Attachment::PDF]));
        self::assertSame($plain + Attachment::IMAGE_TOKENS, $estimator->estimate([$question], '', [Attachment::IMAGE]), 'A model reading photos only gets the PDF\'s name.');
        self::assertSame($plain, $estimator->estimate([$question]), 'A local model only gets their names: a 20-page PDF is not 40,000 tokens to it.');
    }

    private function question(string $text, Attachment ...$attachments): MessageInterface
    {
        return TurnMarker::question($text, 'turn-'.$text, null, array_values($attachments));
    }

    private function image(string $path): Attachment
    {
        return new Attachment($path, 'image/jpeg', hash('sha256', $path));
    }

    private function pdf(string $path, ?int $pages): Attachment
    {
        return new Attachment($path, 'application/pdf', hash('sha256', $path), $pages);
    }

    /**
     * @param list<Attachment> $attachments
     *
     * @return list<string>
     */
    private function paths(array $attachments): array
    {
        return array_map(static fn (Attachment $attachment): string => $attachment->path, $attachments);
    }
}
