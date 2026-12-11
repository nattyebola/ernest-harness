<?php

declare(strict_types=1);

namespace App\Context;

use App\Model\ModelCatalog;
use App\Model\ModelSelection;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Global rule: a conversation is summarized by its own model.
 *
 * Direct call to the platform, not to the agent: no tools, no stored history, no InputProcessors
 * (otherwise compaction would trigger itself). Holds for any model added to the catalog.
 */
#[AsAlias(Summarizer::class)]
final readonly class PlatformSummarizer implements Summarizer
{
    public function __construct(
        private ModelCatalog $catalog,
        private TranslatorInterface $translator,
        private ModelSelection $selection,
    ) {
    }

    public function summarize(string $model, string $prompt): string
    {
        $current = $this->selection->model() === $model;
        $name = $this->selection->connectorFor($model) ?? throw new \InvalidArgumentException(\sprintf('No model "%s" in the catalog.', $model));

        $messages = new MessageBag(
            Message::forSystem($this->translator->trans('agent.summarizer.system', domain: 'prompts')),
            Message::ofUser($prompt),
        );

        if ('' === $model) {
            throw new \InvalidArgumentException('No model to summarise with.');
        }
        // Same providers as the agent's calls (ConnectorInputProcessor): the summary must not come from another one.
        $providers = $current ? $this->selection->providers() : $this->catalog->providersOf($name);
        $options = [] === $providers ? [] : ['provider' => ['order' => $providers, 'allow_fallbacks' => false]];

        return $this->catalog->platformOf($name)->invoke($model, $messages, $options)->asText();
    }
}
