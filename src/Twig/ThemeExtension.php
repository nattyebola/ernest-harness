<?php

declare(strict_types=1);

namespace App\Twig;

use App\Entity\User;
use App\Theme\Themes;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Attribute\AsTwigFunction;

/**
 * The stylesheets and color mode of the signed-in account's theme (chosen in its preferences); the default
 * (Flatly or Darkly after the system's color scheme) for a visitor or an account without one.
 */
final readonly class ThemeExtension
{
    public function __construct(
        private Security $security,
    ) {
    }

    /**
     * Stylesheets to link, logical paths (AssetMapper, for asset()) with their media query.
     *
     * @return list<array{path: string, media: string}>
     */
    #[AsTwigFunction('theme_stylesheets')]
    public function stylesheets(): array
    {
        return Themes::stylesheets($this->theme());
    }

    /**
     * Bootstrap's color mode of the theme shown, for data-bs-theme; null for the default, set in the browser after the
     * system's color scheme.
     */
    #[AsTwigFunction('theme_color_mode')]
    public function colorMode(): ?string
    {
        return Themes::colorMode($this->theme());
    }

    private function theme(): ?string
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $user->getTheme() : null;
    }
}
