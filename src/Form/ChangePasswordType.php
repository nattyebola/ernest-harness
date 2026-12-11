<?php

declare(strict_types=1);

namespace App\Form;

use App\User\UserManager;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Security\Core\Validator\Constraints\UserPassword;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * @extends AbstractType<array{currentPassword?: string, newPassword: string}>
 */
final class ChangePasswordType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        // Ask for the current one again: a stolen session is not enough to change the password. Not right after a reset
        // link (PasswordReset): the former one is what was forgotten.
        if ($options['ask_current']) {
            $builder->add('currentPassword', PasswordType::class, [
                'label' => 'password.current',
                // The password manager offers the saved one here, and a new one below.
                'attr' => ['autocomplete' => 'current-password'],
                'constraints' => [new UserPassword(message: 'password.current.invalid')],
            ]);
        }
        $builder
            ->add('newPassword', RepeatedType::class, [
                'type' => PasswordType::class,
                'first_options' => ['label' => 'password.new', 'attr' => ['autocomplete' => 'new-password']],
                'second_options' => ['label' => 'password.repeat', 'attr' => ['autocomplete' => 'new-password']],
                'invalid_message' => 'password.mismatch',
                'constraints' => [new NotBlank(), new Length(min: UserManager::MIN_PASSWORD_LENGTH)],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefault('ask_current', true);
        $resolver->setAllowedTypes('ask_current', 'bool');
    }
}
