<?php

declare(strict_types=1);

namespace App\Tests\Tool;

use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * An internal error is not a missing file: what the model reads when its command cannot run because the sandbox
 * breaks, through the agent's real toolbox (symfony/ai's fault tolerant one), in the turn's language.
 */
final class InternalFailureNoteTest extends KernelTestCase
{
    public function testTheModelReadsTheHarnessNoteInsteadOfAGenericError(): void
    {
        $container = self::getContainer();
        $container->set('sandbox.client', new MockHttpClient(
            static fn (): JsonMockResponse => new JsonMockResponse(['error' => 'Erreur interne de la sandbox.'], ['http_code' => 500]),
            'http://sandbox:8080',
        ));
        $toolbox = $container->get('ai.toolbox.open_router');
        $switcher = $container->get(LocaleSwitcher::class);

        $call = new ToolCall('call-1', 'run_command', ['command' => 'ls scratch']);
        $fr = $switcher->runWithLocale('fr', static fn (): mixed => $toolbox->execute($call)->getResult());
        $en = $switcher->runWithLocale('en', static fn (): mixed => $toolbox->execute($call)->getResult());

        self::assertIsString($fr);
        self::assertStringStartsWith('[Note du harness : cette commande n\'a pas pu s\'exécuter à cause d\'une erreur interne du harness', $fr);
        self::assertStringContainsString('Cela ne prouve pas qu\'un fichier ou un dossier manque.', $fr);
        self::assertIsString($en);
        self::assertStringStartsWith('[Harness note: this command could not run because of an internal error of the harness', $en);
        self::assertStringNotContainsString('An error occurred', $fr.$en);
    }
}
