<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\User;
use App\Model\ModelAvailability;
use App\Model\ModelCatalog;
use App\Repository\UserRepository;
use App\User\UserManager;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * @extends AbstractType<User>
 */
final class UserAdminType extends AbstractType
{
    public function __construct(
        private readonly ModelCatalog $catalog,
        private readonly ModelAvailability $availability,
        private readonly UserRepository $users,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $user = $options['data'] ?? null;
        // Read before the submission maps the checkbox onto the entity.
        $wasAdmin = $user instanceof User && $user->isAdmin();

        $builder
            ->add('email', EmailType::class, ['label' => 'user.email', 'empty_data' => ''])
            ->add('admin', CheckboxType::class, [
                'label' => 'user.admin',
                'required' => false,
                // The database still holds the stored roles: the count includes this account until the flush.
                'constraints' => [new Callback(function (mixed $admin, ExecutionContextInterface $context) use ($wasAdmin): void {
                    if ($wasAdmin && true !== $admin && $this->users->countAdmins() <= 1) {
                        $context->addViolation('user.admin.last_admin');
                    }
                })],
            ]);
        LocaleTimezoneFields::add($builder);

        // Not mapped: each checkbox becomes an explicit decision on the account (ModelAvailability::setAllowedFor).
        $builder->add('models', ChoiceType::class, [
            'label' => 'user.models',
            'help' => 'user.models.help',
            'mapped' => false,
            'multiple' => true,
            'expanded' => true,
            'choices' => $this->catalog->names(),
            'choice_label' => $this->catalog->adminLabelOf(...),
            'choice_translation_domain' => false,
            'data' => $user instanceof User ? $this->availability->allowedFor($user) : [],
        ]);

        // Shares of the instance's token envelope (App\Sharing\Sharing): only weighs with a paid model granted.
        $builder->add('tokenShares', IntegerType::class, [
            'label' => 'user.token_shares',
            'help' => 'user.token_shares.help',
            'attr' => ['min' => 0],
            'empty_data' => '1',
        ]);

        // Not mapped: hashing is done by UserManager, never by the entity.
        // Optional, a new account included: left blank, the account chooses its own through a reset link created on its
        // page (UserForm, PasswordResetLink), and nobody chose it in its place.
        $builder->add('plainPassword', PasswordType::class, [
            'label' => $options['new_account'] ? 'password.new_account_optional' : 'password.new_optional',
            'mapped' => false,
            'required' => false,
            'attr' => ['autocomplete' => 'new-password'],
            'constraints' => [new Length(min: UserManager::MIN_PASSWORD_LENGTH)],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => User::class, 'new_account' => true]);
        $resolver->setAllowedTypes('new_account', 'bool');
    }
}
