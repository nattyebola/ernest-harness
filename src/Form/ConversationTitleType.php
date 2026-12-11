<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\Conversation;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * The title of a conversation, renamed by its owner (ConversationTitle).
 *
 * @extends AbstractType<array{title: string}>
 */
final class ConversationTitleType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('title', TextType::class, [
            'label' => 'conversation.title',
            'label_attr' => ['class' => 'visually-hidden'],
            'attr' => [
                'class' => 'conversation-title-input',
                'maxlength' => Conversation::TITLE_LENGTH,
                'autofocus' => true,
                // Only for its connect(): takes the focus when the re-render puts the field in (autofocus works on
                // page load only). Enter submits the form natively.
                'data-controller' => 'submit-shortcut',
                // Escape cancels the edit (Live's own action, through Stimulus' key filter); prevented, so the page's
                // Escape → Stop shortcut leaves the running turn alone.
                'data-action' => 'keydown.esc->live#action:prevent',
                'data-live-action-param' => 'cancel',
            ],
            'constraints' => [new NotBlank(normalizer: 'trim'), new Length(max: Conversation::TITLE_LENGTH, normalizer: 'trim')],
        ]);
    }
}
