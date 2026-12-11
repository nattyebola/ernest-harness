<?php

declare(strict_types=1);

namespace App\Tests\Image;

use App\Image\ImageRequest;
use App\Tests\Markdown\Blocks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\TranslatableMessage;

/**
 * An ```image block as the model writes it: exactly one of `subject:` or `file:`, an optional `caption:`; anything else
 * leaves its code on the page.
 */
final class ImageRequestTest extends TestCase
{
    /**
     * @return iterable<string, array{string, array{?string, ?string, ?string}|null}>
     */
    public static function blocks(): iterable
    {
        yield 'a subject' => ["subject: Eiffel Tower\n", ['Eiffel Tower', null, null]];
        yield 'with a caption, spaces and a list marker' => ["- Subject :  Grand   Canyon \n\ncaption: Carved by the Colorado", ['Grand Canyon', null, 'Carved by the Colorado']];
        yield 'a file' => ['file: scratch/plot.png', [null, 'scratch/plot.png', null]];
        yield 'a file as the model sees it from /work' => ['file: "/work/scratch/plot.png"', [null, 'scratch/plot.png', null]];
        yield 'a file of the account' => ['file: ./photos/cat.jpg', [null, 'photos/cat.jpg', null]];
        yield 'both' => ["subject: Lion\nfile: scratch/lion.png", null];
        yield 'neither' => ['caption: Nothing to show', null];
        yield 'an unknown key' => ["subject: Lion\nurl: https://example.com/lion.jpg", null];
        yield 'twice the same key' => ["subject: Lion\nsubject: Tiger", null];
        yield 'an empty value' => ['subject:', null];
        yield 'an empty path' => ['file: "/work/"', null];
        yield 'a line without a key' => ["subject: Lion\nA lion is a big cat.", null];
        yield 'too long' => ['subject: '.str_repeat('a', ImageRequest::MAX_TEXT + 1), null];
    }

    /**
     * @param array{?string, ?string, ?string}|null $expected
     */
    #[DataProvider('blocks')]
    public function testParse(string $code, ?array $expected): void
    {
        $request = ImageRequest::parse($code);

        self::assertSame($expected, $request instanceof ImageRequest ? [$request->subject, $request->file, $request->caption] : null);
    }

    public function testReadAloudByItsCaptionOrSubject(): void
    {
        self::assertSame(['about' => 'The king of beasts', 'described' => 'yes'], $this->spoken("subject: Lion\ncaption: The king of beasts"));
        self::assertSame(['about' => 'Lion', 'described' => 'yes'], $this->spoken('subject: Lion'));
        self::assertSame(['about' => '', 'described' => 'no'], $this->spoken('file: scratch/x.png'));
    }

    /**
     * @return array<mixed> the parameters of the sentence said in place of the block
     */
    private function spoken(string $code): array
    {
        $sentence = Blocks::image()->spoken($code)[0] ?? null;
        self::assertInstanceOf(TranslatableMessage::class, $sentence);

        return $sentence->getParameters();
    }
}
