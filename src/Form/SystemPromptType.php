<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\SystemPromptOverride;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * An override of the system prompt (pages "System prompt" and a connector's): the "Override" box, then one text per
 * language. Ticked, one text at least (an empty system prompt is not offered); a language left
 * blank takes the level above.
 *
 * @extends AbstractType<array{overridden: bool, texts: array<string, string|null>}>
 */
final class SystemPromptType extends AbstractType
{
    /** Each language written in its own language, as in the language switcher (LocaleTimezoneFields). */
    private const array NAMES = ['en' => 'English', 'fr' => 'Français'];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var list<string> $locales */
        $locales = $options['locales'];
        $builder->add('overridden', CheckboxType::class, [
            'label' => 'admin.system_prompt.override',
            'required' => false,
            // The texts below are shown only when it is ticked.
            'attr' => ['aria-controls' => 'system-prompt-texts'],
        ]);
        // The "one text at least" rule on the texts, not on the box: Live validates a field as soon as it changes, and
        // ticking the box must not show an error before anything was typed (only on save).
        // error_bubbling: a compound form passes its errors up by default; this one is shown with the texts.
        $texts = $builder->create('texts', FormType::class, ['label' => false, 'error_bubbling' => false, 'constraints' => [new Callback(self::oneTextWhenOverridden(...))]]);
        foreach ($locales as $locale) {
            $texts->add($locale, TextareaType::class, [
                // A language's name is not translated; the help common to every text is in the template.
                'label' => self::NAMES[$locale] ?? $locale,
                'translation_domain' => false,
                'label_attr' => ['lang' => $locale],
                'required' => false,
                'empty_data' => '',
                'attr' => ['rows' => 12, 'lang' => $locale, 'maxlength' => SystemPromptOverride::MAX_LENGTH, 'aria-describedby' => 'system-prompt-help'],
                'constraints' => [new Length(max: SystemPromptOverride::MAX_LENGTH)],
            ]);
        }
        $builder->add($texts);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('locales');
        $resolver->setAllowedTypes('locales', 'string[]');
    }

    /**
     * @param array<string, string|null>|null $texts locale => text
     */
    public static function oneTextWhenOverridden(?array $texts, ExecutionContextInterface $context): void
    {
        $root = $context->getRoot();
        $overridden = $root instanceof FormInterface && true === $root->get('overridden')->getData();
        if ($overridden && [] === array_filter($texts ?? [], static fn (?string $text): bool => '' !== trim($text ?? ''))) {
            $context->buildViolation('admin.system_prompt.empty')->setTranslationDomain('messages')->addViolation();
        }
    }
}
