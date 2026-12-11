<?php

declare(strict_types=1);

namespace App\OpenRouter;

use App\Model\ConnectorType;
use Symfony\AI\Platform\Bridge\Generic\Completions\ResultConverter;
use Symfony\AI\Platform\Bridge\OpenRouter\Speech\ResultConverter as SpeechResultConverter;
use Symfony\AI\Platform\Event\ResultEvent;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Result\RawHttpResult;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

/**
 * Reads OpenRouter's cost of each call: swaps the converter of the OpenRouter platform before the answer is converted.
 *  - chat completions: OpenRouterResultConverter, the exact cost from the answer (usage.cost);
 *  - speech: OpenRouterSpeechResultConverter, an estimate (price × characters) and the generation id, whose exact cost
 *    GenerationCostHandler reads later (OpenRouter has it about two minutes after the call).
 *
 * ResultEvent is symfony/ai's hook for this: it fires right after the HTTP call, and a listener "may swap
 * [the deferred result] out via setDeferredResult()" (Provider::invoke()). No change to the bridge.
 */
#[AsEventListener]
final readonly class OpenRouterBillingListener
{
    private const string BASE_URL = 'https://openrouter.ai/';

    public function __construct(
        private OpenRouterVoiceModels $voices,
        private OpenRouterPayloads $payloads,
    ) {
    }

    public function __invoke(ResultEvent $event): void
    {
        $deferred = $event->getDeferredResult();
        $raw = $deferred->getRawResult();

        // Only calls sent to OpenRouter: the generic converter serves other platforms.
        $url = $raw instanceof RawHttpResult ? $raw->getObject()->getInfo('url') : null;
        if (!$raw instanceof RawHttpResult || !\is_string($url) || !str_starts_with($url, self::BASE_URL)) {
            return;
        }

        $converter = match ($deferred->getResultConverter()::class) {
            // Exactly these classes: a subclass is someone else's choice.
            ResultConverter::class => new OpenRouterResultConverter($this->payloads),
            SpeechResultConverter::class => $this->speechConverter($event),
            default => null,
        };
        if (null !== $converter) {
            $event->setDeferredResult(new DeferredResult($converter, $raw, $event->getOptions()));
        }
    }

    private function speechConverter(ResultEvent $event): OpenRouterSpeechResultConverter
    {
        $options = $event->getOptions();
        $input = $event->getInput();
        $text = \is_string($input) ? $input : (\is_array($input) && \is_string($input['text'] ?? null) ? $input['text'] : '');
        $only = \is_array($options['provider'] ?? null) && \is_array($options['provider']['only'] ?? null) ? $options['provider']['only'] : [];
        $provider = \is_string($only[0] ?? null) ? $only[0] : null;

        // The pinned provider's price, else the model's (OpenRouter publishes none for some providers).
        $model = $event->getModel()->getName();
        $price = null === $provider ? null : $this->voices->providerPrices(ConnectorType::Speech, $model)[$provider] ?? null;
        try {
            $price ??= $this->voices->find(ConnectorType::Speech, $model)?->price;
        } catch (ExceptionInterface) {
            // No price: the estimate is 0 until the exact cost comes.
        }
        // Only a price per character gives an estimate; otherwise 0 until the exact cost comes.
        $estimate = VoicePrice::CHARACTER === $price?->unit ? $price->prompt * mb_strlen($text) : 0.0;

        return new OpenRouterSpeechResultConverter($estimate, $provider);
    }
}
