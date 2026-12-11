<?php

declare(strict_types=1);

namespace App\Twig\Components;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * Delete button: POST form with a CSRF token, confirmed through Turbo (data-turbo-confirm) in a Bootstrap modal
 * (assets/turbo/confirm.js).
 *
 * Usage: <twig:DeleteButton :action="path(…)" tokenId="…" :confirm="'…'|trans" />
 */
#[AsTwigComponent]
final class DeleteButton
{
    public string $action;
    public string $tokenId;
    public string $confirm;
    public bool $disabled = false;
    /** The accessible name, and the visible text unless compact; "Delete" by default. */
    public ?string $label = null;
    /** A cross instead of the label, which stays as the accessible name (narrow lists). */
    public bool $compact = false;
    /**
     * With compact, another icon than the cross (a Bootstrap Icons name written whole: the conversation title's
     * "bi:trash", next to its rename pencil and at its size).
     */
    public ?string $icon = null;
    /**
     * Id of what is deleted (a card's name…), its aria-describedby: a list of identical "Delete" buttons then says
     * which one is which, while the visible text and the confirmation's button stay short.
     */
    public ?string $describedBy = null;
    /**
     * @var array<string, string> Hidden fields sent with the form. What names the item goes here, never in the action:
     *                            an action ending in ".txt" is not HTML for Turbo, which then leaves the form to the
     *                            browser, without the confirmation (a file of the Files panel).
     */
    public array $fields = [];
}
