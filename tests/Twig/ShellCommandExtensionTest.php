<?php

declare(strict_types=1);

namespace App\Tests\Twig;

use Symfony\AI\Platform\Result\ToolCall;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

/**
 * A run_command call is shown as the bash command line it is, in the thread.
 */
final class ShellCommandExtensionTest extends KernelTestCase
{
    public function testARunCommandRowShowsTheToolThenItsCommandAsBash(): void
    {
        $row = $this->render('chat/_tool.html.twig', new ToolCall('call_1', 'run_command', ['command' => "cd scratch\nls -la | head -5"]));

        self::assertSame('run_command', $row->filter('.chat-tool-head code')->text(), 'The tool, then its command below.');
        self::assertStringNotContainsString('{"command"', $row->text(), 'No JSON.');
        self::assertCount(0, $row->filter('details'), 'Shown whole, inside its folded group: no folding of its own.');
        $block = $row->filter('.markdown pre');
        self::assertSame('bash', $block->attr('data-lang'));
        self::assertSame("cd scratch\nls -la | head -5", trim($block->text(null, false)));
    }

    public function testBackticksInTheCommandCannotCloseItsBlock(): void
    {
        $command = "echo '```' && echo `date` && echo fin";
        $row = $this->render('chat/_tool.html.twig', new ToolCall('call_1', 'run_command', ['command' => $command]));

        self::assertCount(1, $row->filter('.markdown pre'));
        self::assertSame($command, trim($row->filter('.markdown pre')->text(null, false)));
    }

    public function testOtherArgumentsKeepTheirJson(): void
    {
        // Arguments of the old argv sandbox, still in some histories.
        $row = $this->render('chat/_tool.html.twig', new ToolCall('call_1', 'run_command', ['command' => 'grep', 'args' => ['-rn', 'brut']]));

        self::assertSame('run_command', $row->filter('.chat-tool-head code')->text());
        self::assertSame('json', $row->filter('.markdown pre')->attr('data-lang'));
    }

    public function testABlocksCodeShownAgainKeepsItsOwnFences(): void
    {
        // A figure opened with four backticks holds a line of three (valid SVG text): "Show the code" shows it all.
        $code = "<svg xmlns=\"http://www.w3.org/2000/svg\"><text>\n```\n# not a heading</text></svg>\n";
        $html = new Crawler(self::getContainer()->get(Environment::class)->createTemplate("{{ code|fenced_code('svg')|markdown_to_html }}")->render(['code' => $code]));

        self::assertCount(0, $html->filter('h1'));
        self::assertStringContainsString('# not a heading', $html->filter('pre')->text());
        self::assertSame("```svg\na\n```", new \App\Twig\ShellCommandExtension()->fencedCode("a\n\n", 'svg'));
    }

    private function render(string $template, ToolCall $call): Crawler
    {
        return new Crawler(self::getContainer()->get(Environment::class)->render($template, ['toolCall' => $call]));
    }
}
