<?php

declare(strict_types=1);

namespace App\Tests\Attachment;

use App\Attachment\Attachment;
use App\Chat\TurnMarker;
use App\Model\ModelChoice;
use App\Tests\MockOllama;
use App\Tests\UsesConnectors;
use App\Workspace\Workspace;
use App\Workspace\WorkspaceScope;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Uid\Uuid;

/**
 * The photos and PDFs joined to the questions go into the OpenRouter request when the model reads them: after their
 * question's text, the latest one with a cache point, never into the stored history.
 */
final class AttachmentsInputProcessorTest extends KernelTestCase
{
    use UsesConnectors;

    private const string PHOTO = "\xFF\xD8\xFF photo du cours";
    private const string PDF = '%PDF-1.4 exercices';

    private ModelChoice $choice;
    private WorkspaceScope $scope;
    private Uuid $conversation;
    private string $scratch;

    protected function setUp(): void
    {
        self::bootKernel();
        MockOllama::reset();
        MockOllama::$openRouterModels = [...MockOllama::OPEN_ROUTER_MODELS, [
            'id' => 'example/eyes', 'name' => 'Example: Eyes', 'created' => 1795000000, 'context_length' => 200000,
            'architecture' => ['input_modalities' => ['text', 'image', 'file'], 'output_modalities' => ['text']],
            'pricing' => ['prompt' => '0.000001', 'completion' => '0.000005'],
            'supported_parameters' => ['tools'],
        ]];
        $this->choice = self::getContainer()->get(ModelChoice::class);
        $this->scope = self::getContainer()->get(WorkspaceScope::class);
        $this->conversation = Uuid::v7();
        $this->scope->enter(null, $this->conversation);
        $this->scratch = self::getContainer()->get(Workspace::class)->conversationDirectoryOf(null, $this->conversation);
        new Filesystem()->dumpFile($this->scratch.'/cours.jpg', self::PHOTO);
        new Filesystem()->dumpFile($this->scratch.'/exercices.pdf', self::PDF);
    }

    protected function tearDown(): void
    {
        $this->choice->reset();
        $this->scope->reset();
        MockOllama::reset();
        parent::tearDown();
    }

    public function testAModelThatReadsThemGetsThePhotoAndThePdfAfterTheQuestion(): void
    {
        $this->choice->choose(self::openRouter('example/eyes', ['example-cloud']));
        $bag = new MessageBag($this->question('Explique ce cours', $this->photo(), $this->pdf(2)));

        $user = $this->lastUserMessageSent($bag);

        [$text, $photo, $pdf] = [$this->block($user, 0), $this->block($user, 1), $this->block($user, 2)];
        self::assertSame('text', $text['type'] ?? null);
        self::assertSame('Explique ce cours', $text['text'] ?? null, 'The question first.');
        self::assertSame(['type' => 'image_url', 'image_url' => ['url' => 'data:image/jpeg;base64,'.base64_encode(self::PHOTO)]], $photo);
        self::assertSame(['type' => 'file', 'file' => ['filename' => 'exercices.pdf', 'file_data' => 'data:application/pdf;base64,'.base64_encode(self::PDF)], 'cache_control' => ['type' => 'ephemeral']], $pdf, 'The latest attachment carries the cache point.');

        $stored = self::getContainer()->get(MessageStoreInterface::class)->load($bag->getId())->getMessages()[0];
        self::assertInstanceOf(UserMessage::class, $stored);
        self::assertCount(1, $stored->getContent(), 'The history keeps the text: the files are read again at each call.');
        self::assertCount(2, Attachment::of($stored));
    }

    public function testOnlyTheLatestAttachmentOfTheConversationCarriesTheCachePoint(): void
    {
        $this->choice->choose(self::openRouter('example/eyes', ['example-cloud']));
        $bag = new MessageBag($this->question('Lis ce cours', $this->photo()), Message::ofAssistant('Lu.'), $this->question('Et ces exercices ?', $this->pdf(1)));

        $messages = $this->messagesSent($bag);

        $first = $this->block($messages[1] ?? null, 1);
        self::assertSame('image_url', $first['type'] ?? null, 'Sent again with its own question...');
        self::assertArrayNotHasKey('cache_control', $first, '...without a cache point: the latest one covers it.');
        self::assertSame(['type' => 'ephemeral'], $this->block($messages[3] ?? null, 1)['cache_control'] ?? null);
    }

    public function testAModelThatReadsNoImageOnlyGetsTheirNames(): void
    {
        $this->choice->choose(self::openRouter('example/small-coder', ['example-cloud']));

        $user = $this->lastUserMessageSent(new MessageBag($this->question('Explique ce cours', $this->photo())));

        self::assertIsArray($user['content'] ?? null);
        foreach ($user['content'] as $block) {
            self::assertIsArray($block);
            self::assertSame('text', $block['type'] ?? null);
        }
    }

    public function testAFileChangedOrGoneSinceItWasSentIsNotSentAgain(): void
    {
        $this->choice->choose(self::openRouter('example/eyes', ['example-cloud']));
        $bag = new MessageBag($this->question('Explique', $this->photo(), $this->pdf(2)));
        new Filesystem()->dumpFile($this->scratch.'/cours.jpg', 'retouchée par le modèle');
        new Filesystem()->remove($this->scratch.'/exercices.pdf');

        $user = $this->lastUserMessageSent($bag);

        self::assertIsArray($user['content'] ?? null);
        foreach (array_keys($user['content']) as $index) {
            self::assertSame('text', $this->block($user, (int) $index)['type'] ?? null);
        }
    }

    private function question(string $text, Attachment ...$attachments): UserMessage
    {
        return TurnMarker::question($text, '0193d1a0-0000-7000-8000-000000000001', null, array_values($attachments));
    }

    private function photo(): Attachment
    {
        return new Attachment('scratch/cours.jpg', 'image/jpeg', hash('sha256', self::PHOTO));
    }

    private function pdf(int $pages): Attachment
    {
        return new Attachment('scratch/exercices.pdf', 'application/pdf', hash('sha256', self::PDF), $pages);
    }

    /**
     * The block at $index of a message's content.
     *
     * @return array<mixed>
     */
    private function block(mixed $message, int $index): array
    {
        self::assertIsArray($message);
        self::assertIsArray($message['content'] ?? null);
        $block = $message['content'][$index] ?? null;
        self::assertIsArray($block);

        return $block;
    }

    /**
     * @return array<mixed>
     */
    private function lastUserMessageSent(MessageBag $bag): array
    {
        $users = array_values(array_filter($this->messagesSent($bag), static fn (mixed $message): bool => \is_array($message) && 'user' === ($message['role'] ?? null)));
        $last = end($users);
        self::assertIsArray($last);

        return $last;
    }

    /**
     * @return array<mixed>
     */
    private function messagesSent(MessageBag $bag): array
    {
        MockOllama::$openRouterChat = [MockOllama::openRouterAnswer('Voici.', 0.001)];
        self::getContainer()->get('ai.agent.open_router')->call($bag)->getResult();

        $calls = array_values(array_filter(MockOllama::$requests, static fn (array $request): bool => str_ends_with($request['url'], '/chat/completions')));
        self::assertCount(1, $calls);
        $body = json_decode($calls[0]['body'], true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['messages'] ?? null);

        return $body['messages'];
    }
}
