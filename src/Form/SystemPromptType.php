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
 * blank takes the level above. The page "System prompt" also has the additional instructions, one text per language, all
 * optional (option "additions").
 *
 * @extends AbstractType<array{additions?: array<string, string|null>, overridden: bool, texts: array<string, string|null>}>
 */
final class SystemPromptType extends AbstractType
{
    /** Each language written in its own language, as in the language switcher (LocaleTimezoneFields). */
    private const array NAMES = ['en' => 'English', 'fr' => 'Français'];

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var list<string> $locales */
        $locales = $options['locales'];
        if (true === $options['additions']) {
            $additions = $builder->create('additions', FormType::class, ['label' => false]);
            foreach ($locales as $locale) {
                $additions->add($locale, TextareaType::class, $this->textOptions($locale, 6, 'system-prompt-additions-help'));
            }
            $builder->add($additions);
        }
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
            $texts->add($locale, TextareaType::class, $this->textOptions($locale, 12, 'system-prompt-help'));
        }
        $builder->add($texts);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('locales');
        $resolver->setAllowedTypes('locales', 'string[]');
        $resolver->setDefault('additions', false);
        $resolver->setAllowedTypes('additions', 'bool');
    }

    /**
     * @param string $help id of the help common to every text, in the template
     *
     * @return array<string, mixed>
     */
    private function textOptions(string $locale, int $rows, string $help): array
    {
        return [
            // A language's name is not translated.
            'label' => self::NAMES[$locale] ?? $locale,
            'translation_domain' => false,
            'label_attr' => ['lang' => $locale],
            'required' => false,
            'empty_data' => '',
            'attr' => ['rows' => $rows, 'lang' => $locale, 'maxlength' => SystemPromptOverride::MAX_LENGTH, 'aria-describedby' => $help],
            'constraints' => [new Length(max: SystemPromptOverride::MAX_LENGTH)],
        ];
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
