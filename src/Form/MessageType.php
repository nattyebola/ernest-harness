<?php

declare(strict_types=1);

namespace App\Form;

use App\Model\ModelCatalog;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Regex;

/**
 * Message input; the model (a connector) is also chosen when a conversation is created,
 * or when the conversation's model is no longer available. "transcriptions": the ModelCall ids of the questions
 * spoken into the microphone that wrote the text (microphone_controller.js), comma-separated, so that their cost
 * goes to the turn (MessageSender).
 *
 * @extends AbstractType<array{text: string, connector?: string, transcriptions?: ?string}>
 */
final class MessageType extends AbstractType
{
    /** Recordings a message may bring to its turn at most. */
    public const int MAX_TRANSCRIPTIONS = 200;

    public function __construct(
        private readonly ModelCatalog $catalog,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        if ($options['with_connector']) {
            // Only the models available to the user: ChoiceType rejects any other value sent by hand. Rendered as a
            // Bootstrap dropdown, not a <select> (chat/_message_form.html.twig).
            $builder->add('connector', ChoiceType::class, [
                'label' => 'chat.agent',
                'choices' => $options['models'],
                'choice_label' => $this->catalog->labelOf(...),
                'choice_translation_domain' => false,
                'constraints' => [new NotBlank()],
            ]);
        }
        $builder->add('text', TextareaType::class, [
            // Visually hidden (chat/_message_form.html.twig): the placeholder is a hint, never the field's name.
            'label' => 'chat.message',
            'attr' => [
                'rows' => 3,
                'placeholder' => 'chat.placeholder',
                'autofocus' => true,
                // Ctrl+Enter sends the message (assets/controllers/submit_shortcut_controller.js).
                'data-controller' => 'submit-shortcut',
                'data-action' => 'keydown->submit-shortcut#submit',
                // Where a question spoken into the microphone is written (microphone_controller.js).
                'data-microphone-target' => 'text',
            ],
            'constraints' => [new NotBlank(), new Length(max: 4000)],
        ]);
        $builder->add('transcriptions', HiddenType::class, [
            'required' => false,
            'attr' => ['data-microphone-target' => 'calls'],
            // One id per recording since the last message sent (a refused send keeps them): 200 bound the query, never
            // a real use (20 refused a long dictation without telling why: the composer shows no error of this field).
            'constraints' => [new Regex('/^\d+(,\d+){0,'.(self::MAX_TRANSCRIPTIONS - 1).'}$/')],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['with_connector' => false, 'models' => []]);
        $resolver->setAllowedTypes('with_connector', 'bool');
        $resolver->setAllowedTypes('models', 'string[]');
    }
}
