<?php

declare(strict_types=1);

namespace App\Tests\Tool;

use Symfony\AI\Agent\Toolbox\ToolboxInterface;
use Symfony\AI\Platform\Tool\Tool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * Checks what the model "sees": the list of tools and their schema, generated from the PHP attributes.
 */
final class ToolboxWiringTest extends KernelTestCase
{
    public function testEveryAgentExposesOnlyTheTerminal(): void
    {
        foreach (['ollama', 'open_router'] as $agent) {
            $toolbox = self::getContainer()->get('ai.toolbox.'.$agent);
            self::assertInstanceOf(ToolboxInterface::class, $toolbox);

            $tools = [];
            foreach ($toolbox->getTools() as $tool) {
                $tools[$tool->getName()] = $tool;
            }

            // One tool: the model types its commands, files and dates included.
            self::assertSame(['run_command'], array_keys($tools), $agent);
            // Honest hint (rm works in scratch/); nothing asks for approval (the jail is the boundary, D2).
            self::assertTrue($tools['run_command']->isDestructive(), $agent);
        }
    }

    public function testRunCommandTakesABashCommandLine(): void
    {
        $runCommand = array_first(array_filter(
            self::getContainer()->get('ai.toolbox.ollama')->getTools(),
            static fn (Tool $tool): bool => 'run_command' === $tool->getName(),
        ));
        self::assertInstanceOf(Tool::class, $runCommand);

        $schema = $runCommand->getParameters();
        self::assertNotNull($schema);
        // Commands are described, not enumerated in the schema: an enum made qwen3 invent one tool per command.
        self::assertArrayNotHasKey('enum', $schema['properties']['command'] ?? []);
        self::assertSame(['command'], array_keys($schema['properties']));
        // The tool name hammered in and a complete call example (measured on qwen3), in the turn's language.
        self::assertStringContainsString('THIS tool, run_command', $runCommand->getDescription());
        self::assertStringContainsString('run_command with {"command": "bsdtar -xf scratch/archive.zip', $runCommand->getDescription());
        $french = self::getContainer()->get(LocaleSwitcher::class)->runWithLocale('fr', self::getContainer()->get('ai.toolbox.open_router')->getTools(...));
        $frenchRunCommand = array_first($french);
        self::assertInstanceOf(Tool::class, $frenchRunCommand);
        self::assertStringContainsString('CET outil, run_command', $frenchRunCommand->getDescription());
    }

    public function testParameterSchemaComesFromTheDocblock(): void
    {
        $runCommand = array_first(self::getContainer()->get('ai.toolbox.open_router')->getTools());
        self::assertInstanceOf(Tool::class, $runCommand);

        $schema = $runCommand->getParameters();
        self::assertNotNull($schema);
        self::assertSame(['command'], $schema['required']);
        self::assertStringStartsWith('Bash command line', $schema['properties']['command']['description']);
    }
}
