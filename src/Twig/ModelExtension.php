<?php

declare(strict_types=1);

namespace App\Twig;

use App\Model\ModelCatalog;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Attribute\AsTwigFunction;

/**
 * The name users see for a model (a connector's key): its model and provider, or "removed model" once its connector
 * was deleted (a conversation keeps the key).
 */
final readonly class ModelExtension
{
    public function __construct(
        private ModelCatalog $catalog,
        private TranslatorInterface $translator,
    ) {
    }

    #[AsTwigFunction('model_label')]
    public function label(string $name): string
    {
        return $this->catalog->has($name) ? $this->catalog->labelOf($name) : $this->translator->trans('model.removed');
    }

    /**
     * For admin pages: the pseudonym followed by the technical name.
     */
    #[AsTwigFunction('model_admin_label')]
    public function adminLabel(string $name): string
    {
        return $this->catalog->has($name) ? $this->catalog->adminLabelOf($name) : $this->translator->trans('model.removed');
    }
}
