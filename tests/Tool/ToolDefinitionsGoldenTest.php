<?php

declare(strict_types=1);

namespace App\Tests\Tool;

use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * Freezes the tool definitions the model actually receives (name, description, JSON schema), per language and agent:
 * the texts come from the `prompts` translation domain (TranslatedToolbox).
 *
 * A description is a prompt: rewording it changes what the model does (real case: the run_command description
 * made qwen3 call a non-existent "extract" tool, 1 useful turn out of 5). Any change must be measured with the
 * exact definitions on at least 10 runs (docs/evals.md) before this snapshot is regenerated:
 *
 *     UPDATE_GOLDEN=1 php bin/phpunit tests/Tool/ToolDefinitionsGoldenTest.php
 *
 * and committed together with the measurement in the commit message.
 */
final class ToolDefinitionsGoldenTest extends KernelTestCase
{
    private const string GOLDEN = __DIR__.'/golden/tool-definitions.json';

    public function testToolDefinitionsSentToTheModelAreUnchanged(): void
    {
        $definitions = [];
        foreach (['en', 'fr'] as $locale) {
            foreach (['ollama', 'open_router'] as $agent) {
                $toolbox = self::getContainer()->get('ai.toolbox.'.$agent);
                self::assertInstanceOf(ToolboxInterface::class, $toolbox);
                $tools = self::getContainer()->get(LocaleSwitcher::class)->runWithLocale($locale, $toolbox->getTools(...));
                foreach ($tools as $tool) {
                    $definitions[$locale][$agent][] = [
                        'name' => $tool->getName(),
                        'description' => $tool->getDescription(),
                        'parameters' => $tool->getParameters(),
                    ];
                }
            }
        }
        $json = json_encode($definitions, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR)."\n";

        if ('1' === getenv('UPDATE_GOLDEN')) {
            new Filesystem()->dumpFile(self::GOLDEN, $json);
            self::markTestSkipped('Snapshot regenerated: commit it with the measurement that justifies the change.');
        }

        self::assertFileExists(self::GOLDEN, 'No snapshot yet: run once with UPDATE_GOLDEN=1.');
        self::assertSame(
            new Filesystem()->readFile(self::GOLDEN),
            $json,
            'The tool definitions sent to the model changed. Measure the change first (exact definitions, >= 10 runs, '
            .'docs/evals.md), then regenerate the snapshot with UPDATE_GOLDEN=1 and commit both.',
        );
    }
}
