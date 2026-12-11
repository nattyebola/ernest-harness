<?php

declare(strict_types=1);

namespace App\Form\Extension;

use Symfony\Component\Form\AbstractTypeExtension;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;

/**
 * Every form is rendered with novalidate: the browser's validation bubbles are drawn by the browser, out of reach of
 * the account's theme (everything through Bootstrap). The server validates instead and the
 * form theme shows its errors in Bootstrap's is-invalid / invalid-feedback.
 *
 * Fields keep their required attribute (the form theme's asterisk, assistive technologies): novalidate only stops
 * the browser from blocking the submission and drawing its own bubble.
 */
final class NoBrowserValidationExtension extends AbstractTypeExtension
{
    public static function getExtendedTypes(): iterable
    {
        return [FormType::class];
    }

    public function finishView(FormView $view, FormInterface $form, array $options): void
    {
        // The root only: form_start() renders its attributes on <form>.
        if (!$view->parent instanceof FormView) {
            $attr = $view->vars['attr'] ?? [];
            $view->vars['attr'] = [...\is_array($attr) ? $attr : [], 'novalidate' => 'novalidate'];
        }
    }
}
