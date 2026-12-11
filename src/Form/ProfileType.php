<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\User;
use App\Theme\Themes;
use App\Voice\SpeechAutoplay;
use App\Voice\TranscriptionAction;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\UX\Icons\IconRendererInterface;

use function Symfony\Component\String\u;

/**
 * The account's preferences (page "My preferences"): language, time zone and look. The only place where they are
 * chosen (not in the header, which stays small on a phone). For an account that hears
 * answers read aloud (option "speech", AccountSpeech::allows()): its voice and when answers are read without a click;
 * for an account with the microphone (option "transcription", AccountTranscription::allows()): what a spoken question
 * does once transcribed.
 *
 * @extends AbstractType<User>
 */
final class ProfileType extends AbstractType
{
    public function __construct(private readonly IconRendererInterface $icons)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        LocaleTimezoneFields::add($builder);
        $builder->add('theme', ChoiceType::class, [
            'label' => 'user.theme',
            // The empty choice is the default (null): Flatly or Darkly after the system (Themes::DEFAULT_LIGHT, DEFAULT_DARK).
            'required' => false,
            'placeholder' => 'theme.default',
            'help' => 'theme.default_help',
            // Bootswatch's names, as their authors write them.
            'choices' => array_combine(array_map(static fn (string $theme): string => u($theme)->title()->toString(), Themes::ALL), Themes::ALL),
            'choice_translation_domain' => false,
        ]);

        if ($options['transcription']) {
            $builder->add('transcriptionAction', EnumType::class, [
                'label' => 'user.transcription_action',
                'help' => 'user.transcription_action_help',
                'class' => TranscriptionAction::class,
                'choice_label' => static fn (TranscriptionAction $action): string => 'transcription.action.'.$action->value,
            ]);
        }
        if (!$options['speech']) {
            return;
        }
        /** @var list<string> $voices */
        $voices = $options['voices'];
        // The provider's own voice ids, as OpenRouter lists them; none listed: the connector's voice only.
        if ([] !== $voices) {
            $builder->add('voice', ChoiceType::class, [
                'label' => 'user.voice',
                'required' => false,
                // The empty choice is the connector's voice, which follows the admin's choice.
                'placeholder' => new TranslatableMessage('user.voice.default', ['voice' => $options['default_voice']]),
                'help' => 'user.voice_help',
                'choices' => array_combine($voices, $voices),
                'choice_translation_domain' => false,
            ]);
        }
        $builder->add('speechAutoplay', EnumType::class, [
            'label' => 'user.speech_autoplay',
            // The help shows the bubble's speaker icon next to the button's name ({icon}): HTML from our own
            // translation and ux-icons only, nothing typed by a user.
            'help' => 'user.speech_autoplay_help',
            'help_html' => true,
            'help_translation_parameters' => ['icon' => $this->icons->renderIcon('bi:volume-up')],
            'class' => SpeechAutoplay::class,
            'choice_label' => static fn (SpeechAutoplay $autoplay): string => 'speech.autoplay.'.$autoplay->value,
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => User::class, 'speech' => false, 'voices' => [], 'default_voice' => '', 'transcription' => false]);
        $resolver->setAllowedTypes('speech', 'bool');
        $resolver->setAllowedTypes('transcription', 'bool');
        $resolver->setAllowedTypes('voices', 'string[]');
        $resolver->setAllowedTypes('default_voice', 'string');
    }
}
