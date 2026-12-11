<?php

declare(strict_types=1);

namespace App\Markdown\Block;

use App\Image\ImageRequest;
use App\Repository\BankImageRepository;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Images written by the model as a fenced ```image block (docs/rendering.md): the
 * photos of a subject (its Wikipedia article's and Wikidata item's, found by the worker at the end of the turn,
 * App\Image\BankImages, and loaded by the browser from Wikimedia), or an image of the workspace, served by the file
 * manager's preview route (its type read from the content, never SVG).
 */
final readonly class ImageBlock implements ServerBlock
{
    public const string LANGUAGE = 'image';

    public function __construct(
        private BankImageRepository $photos,
        private TranslatorInterface $translator,
    ) {
    }

    public function language(): string
    {
        return self::LANGUAGE;
    }

    public function spoken(string $code): array
    {
        $request = ImageRequest::parse($code);
        $about = $request->caption ?? $request->subject ?? null;

        return [new TranslatableMessage('speech.image', ['about' => $about ?? '', 'described' => null === $about ? 'no' : 'yes'])];
    }

    /** The carousel's 4:3 frame, then its credit and buttons as two lines. */
    public function placeholder(string $code): Placeholder
    {
        return new Placeholder(new TranslatableMessage('chat.pending.image'), 4 / 3, 2, '30rem');
    }

    /**
     * Always an image: an unreadable block is still cut out, its code shown under a note. A subject's photo is looked
     * up in the reader's language, the one the worker fetched it in (the owner's).
     */
    public function read(string $code): ImageView
    {
        $request = ImageRequest::parse($code);
        if (!$request instanceof ImageRequest) {
            return new ImageView();
        }
        $photo = null === $request->subject ? null : $this->photos->ofSubject($request->subject, $this->translator->getLocale());

        return new ImageView($request->subject, $request->file, $request->caption, $photo);
    }

    /** The image, its caption and its credits, "Enlarge" and "Show the code". */
    public function template(): string
    {
        return 'chat/_image.html.twig';
    }
}
