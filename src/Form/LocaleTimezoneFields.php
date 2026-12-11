<?php

declare(strict_types=1);

namespace App\Form;

use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\TimezoneType;
use Symfony\Component\Form\FormBuilderInterface;

/**
 * Language + timezone fields, shared by the profile and account administration.
 */
final class LocaleTimezoneFields
{
    /**
     * @template T
     *
     * @param FormBuilderInterface<T> $builder
     */
    public static function add(FormBuilderInterface $builder): void
    {
        $builder
            ->add('locale', ChoiceType::class, [
                'label' => 'user.locale',
                // Each language is written in its own language: the convention for a switcher.
                'choices' => ['English' => 'en', 'Français' => 'fr'],
                'choice_translation_domain' => false,
                // …and marked so: a screen reader then reads "Français" with a French voice on an English page.
                'choice_attr' => static fn (string $locale): array => ['lang' => $locale],
            ])
            ->add('timezone', TimezoneType::class, ['label' => 'user.timezone']);
    }
}
