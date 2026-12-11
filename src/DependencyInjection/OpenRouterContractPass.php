<?php

declare(strict_types=1);

namespace App\DependencyInjection;

use App\Attachment\AttachmentNormalizer;
use App\OpenRouter\CachedSystemMessageNormalizer;
use Symfony\AI\Platform\Contract;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * Gives the OpenRouter platform symfony/ai's default contract plus CachedSystemMessageNormalizer and
 * AttachmentNormalizer (debt M2).
 *
 * The bundle builds that platform with a null contract (OpenRouter\Factory then uses Contract::create()) and has no
 * option to name one: its factory's argument is set here, before the platform is decorated (OpenRouterPlatform).
 * Normalizers given to Contract::create() come before the default ones, so ours is asked first.
 */
#[Exclude]
final class OpenRouterContractPass implements CompilerPassInterface
{
    public const string PLATFORM = 'ai.platform.openrouter';

    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(self::PLATFORM)) {
            return;
        }

        $contract = new Definition(Contract::class)
            ->setFactory([Contract::class, 'create'])
            ->setArguments([[new Definition(CachedSystemMessageNormalizer::class), new Definition(AttachmentNormalizer::class)]]);

        // Argument 3 of OpenRouter\Factory::createPlatform(): ?Contract $contract.
        $container->getDefinition(self::PLATFORM)->replaceArgument(3, $contract);
    }
}
