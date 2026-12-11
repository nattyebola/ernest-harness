<?php

declare(strict_types=1);

namespace App\Eval\Step;

use App\Attachment\Attachment;
use App\Attachment\Attachments;
use App\Attachment\PhotoReducer;
use App\Chat\TurnMarker;
use App\Eval\EvalStep;
use App\Eval\Trial;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

use function Symfony\Component\String\u;

/**
 * Action: like Ask, with a file of evals/ (synthetic data only) joined to the question as the composer joins it
 * (MessageSender): copied into scratch/, a photo reduced, named at the end of the question in
 * the trial's language, and a photo or PDF described for the model (AttachmentsInputProcessor).
 */
#[AsTaggedItem('ask_with_file')]
final readonly class AskWithFile implements EvalStep
{
    public function __construct(
        private Ask $ask,
        private Attachments $attachments,
        private PhotoReducer $photos,
        private TranslatorInterface $translator,
        #[Autowire('%kernel.project_dir%/evals')]
        private string $evals,
    ) {
    }

    public function run(Trial $trial, array $arguments, ?string $text): null
    {
        $source = Path::canonicalize($this->evals.'/'.u($arguments['file'])->trimPrefix('evals/')->toString());
        if (!Path::isBasePath($this->evals, $source) || !is_file($source)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not a file of evals/.', $arguments['file']));
        }
        $name = basename($source);
        $target = $trial->path($name);
        new Filesystem()->copy($source, $target, true);
        $type = (string) MimeTypes::getDefault()->guessMimeType($target);
        if (Attachment::IMAGE === Attachment::kindOf($type)) {
            $this->photos->reduce($target, $type);
        }

        $path = 'scratch/'.$name;
        $question = trim($arguments['question'])."\n\n".$this->translator->trans('chat.attachment', ['path' => $path], 'messages', $trial->locale);
        $this->ask->turn($trial, TurnMarker::question($question, Uuid::v7()->toRfc4122(), null, $this->attachments->describe([$path])));

        return null;
    }
}
