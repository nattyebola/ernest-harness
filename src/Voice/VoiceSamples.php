<?php

declare(strict_types=1);

namespace App\Voice;

use App\Model\VoiceConnectors;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A short sentence read by a speech model, provider and voice, for the admin to hear a voice before choosing it
 * (admin section "Voice", button "Listen"). Kept on disk per model, provider, voice and language: hearing it again costs
 * nothing.
 */
final readonly class VoiceSamples
{
    public function __construct(
        private VoiceConnectors $connectors,
        private SpeechSynthesizer $synthesizer,
        private TranslatorInterface $translator,
        #[Autowire(param: 'app.voice_samples_dir')]
        private string $directory,
        private Filesystem $filesystem = new Filesystem(),
    ) {
    }

    /**
     * The sample's MP3 file, synthesized the first time.
     *
     * @throws \InvalidArgumentException                                  when OpenRouter does not list this model at this provider with this voice
     * @throws \Symfony\AI\Platform\Exception\ExceptionInterface          when OpenRouter refuses or fails
     * @throws \Symfony\Contracts\HttpClient\Exception\ExceptionInterface when OpenRouter's lists cannot be read
     * @throws \App\Sharing\LimitReached                                  when the harness's monthly dollars are spent
     */
    public function path(string $model, string $provider, string $voice): string
    {
        $voice = $this->connectors->speechVoice($model, $provider, $voice);
        $text = $this->translator->trans('admin.voice.sample_text');
        // The text is in the key: another wording, or language, is another sample.
        $path = $this->directory.'/'.hash('xxh3', implode("\0", [$model, $provider, $voice, $text])).'.mp3';
        if (!is_file($path)) {
            $this->filesystem->dumpFile($path, $this->synthesizer->synthesize($text, $model, $provider, $voice));
        }

        return $path;
    }
}
