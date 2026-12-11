<?php

declare(strict_types=1);

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\MoneyType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\NotNull;
use Symfony\Component\Validator\Constraints\PositiveOrZero;

/**
 * The instance's limits (admin section "Token quotas"): envelope and turn budget in tokens, safety net in dollars.
 *
 * @extends AbstractType<array{monthlyTokens: int, turnTokens: int, monthlyDollars: float}>
 */
final class SharingType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $constraints = [new NotNull(), new PositiveOrZero()];
        $builder
            ->add('monthlyTokens', IntegerType::class, ['label' => 'admin.sharing.monthly_tokens', 'help' => 'admin.sharing.monthly_tokens.help', 'constraints' => $constraints])
            ->add('turnTokens', IntegerType::class, ['label' => 'admin.sharing.turn_tokens', 'help' => 'admin.sharing.turn_tokens.help', 'constraints' => $constraints])
            ->add('monthlyDollars', MoneyType::class, ['label' => 'admin.sharing.monthly_dollars', 'help' => 'admin.sharing.monthly_dollars.help', 'currency' => 'USD', 'constraints' => $constraints]);
    }
}
