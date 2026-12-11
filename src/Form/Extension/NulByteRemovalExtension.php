<?php

declare(strict_types=1);

namespace App\Form\Extension;

use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Form\FormEvent;
use Symfony\Component\Form\FormEvents;

/**
 * Removes NUL bytes from every text field (textarea, email, search… inherit from text) when a form is submitted:
 * PostgreSQL refuses them in text and jsonb columns, so a message, a title or an admin field holding one would fail
 * on its way to the database. A browser never sends one from a keyboard; a pasted or crafted value may.
 */
final class NulByteRemovalExtension extends AbstractTypeExtension
{
    public static function getExtendedTypes(): iterable
    {
        return [TextType::class];
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->addEventListener(FormEvents::PRE_SUBMIT, static function (FormEvent $event): void {
            $data = $event->getData();
            if (\is_string($data) && str_contains($data, "\0")) {
                $event->setData(str_replace("\0", '', $data));
            }
        });
    }
}
