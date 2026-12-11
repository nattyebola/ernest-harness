<?php

declare(strict_types=1);

namespace App\Tests\Terminal;

use App\Model\ModelChoice;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use App\Workspace\WorkspaceScope;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * The whole path with the real agent, toolbox and listeners: Ollama (mocked) answers with a ```shell block, the toolbox
 * runs run_command (sandbox mocked), and the model gets the output back before it answers.
 */
final class TerminalProtocolTest extends KernelTestCase
{
    use UsesConnectors;

    protected function tearDown(): void
    {
        self::getContainer()->get(WorkspaceScope::class)->reset();
        MockOllama::reset();
        parent::tearDown();
    }

    private function chat(string $content): string
    {
        return json_encode(['model' => 'qwen3:14b', 'message' => ['role' => 'assistant', 'content' => $content], 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 10, 'eval_count' => 5], \JSON_THROW_ON_ERROR);
    }

    /**
     * @return array{AgentInterface, UuidV7}
     */
    private function agent(): array
    {
        MockOllama::reset();
        $container = self::getContainer();
        $id = Uuid::v7();
        $container->get(WorkspaceScope::class)->enter(null, $id);
        /** @var AgentInterface $agent */
        $agent = $container->get('ai.agent.ollama');
        // The agent calls the model of the chosen connector (ConnectorInputProcessor); reset with the kernel.
        $container->get(ModelChoice::class)->choose(self::ollama());

        return [$agent, $id];
    }

    /**
     * @return array<mixed>
     */
    private function decode(string $body): array
    {
        $decoded = json_decode($body, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    public function testACommandTypedInABashBlockRunsThroughTheToolbox(): void
    {
        [$agent, $id] = $this->agent();
        MockOllama::$chat = [
            $this->chat("Je compte.\n```shell\nls scratch | wc -l\n```\n3 (sortie imaginée)"),
            $this->chat('Il y a 3 fichiers.'),
        ];
        MockOllama::$bash = [json_encode(['exit_code' => 0, 'stdout' => "3\n", 'stderr' => '', 'truncated' => false, 'timed_out' => false], \JSON_THROW_ON_ERROR)];

        $answer = $agent->call(MessageBag::forId($id, Message::ofUser('Combien de fichiers ?')))->asText();

        self::assertSame('Il y a 3 fichiers.', $answer);
        $bash = array_values(array_filter(MockOllama::$requests, static fn (array $request): bool => str_ends_with($request['url'], '/bash')));
        self::assertCount(1, $bash);
        self::assertSame('ls scratch | wc -l', $this->decode($bash[0]['body'])['command']);

        $chats = array_values(array_filter(MockOllama::$requests, static fn (array $request): bool => str_ends_with($request['url'], '/api/chat')));
        self::assertCount(2, $chats);
        $first = $this->decode($chats[0]['body']);
        $second = $this->decode($chats[1]['body']);
        self::assertStringContainsString('```shell', json_encode($first['messages'], \JSON_THROW_ON_ERROR), 'The model was told how to type commands.');
        $replayed = json_encode($second['messages'], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('```shell\nls scratch | wc -l\n```', $replayed, 'The model sees what it typed…');
        self::assertStringContainsString('[exit code 0]', $replayed, '…and the output.');
        self::assertStringNotContainsString('sortie imaginée', $replayed);
    }
}
