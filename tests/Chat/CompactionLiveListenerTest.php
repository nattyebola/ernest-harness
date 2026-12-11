<?php

declare(strict_types=1);

namespace App\Tests\Chat;

use App\Chat\CompactionLiveListener;
use App\Chat\CurrentConversation;
use App\Chat\LivePublisher;
use App\Context\Compaction;
use App\Context\ConversationCompacted;
use App\Entity\Conversation;
use App\Entity\User;
use App\Tests\UsesConnectors;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mercure\Jwt\StaticTokenProvider;
use Symfony\Component\Mercure\MockHub;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Uid\Uuid;
use Symfony\UX\Turbo\Helper\TurboStream;

final class CompactionLiveListenerTest extends KernelTestCase
{
    use UsesConnectors;

    /** @var list<Update> */
    private array $published = [];

    private function listener(CurrentConversation $current): CompactionLiveListener
    {
        $hub = new MockHub('http://hub', new StaticTokenProvider('jwt'), function (Update $update): string {
            $this->published[] = $update;

            return 'id';
        });

        return new CompactionLiveListener($current, new LivePublisher($hub, new NullLogger()));
    }

    /**
     * The separator is rendered from the store by TranscriptBuilder, in the thread or in the turn depending on
     * where it falls: both re-render.
     */
    /**
     * An account as loaded from the database: its id names its Mercure topics (ConversationTopic).
     */
    private function owner(): User
    {
        $owner = new User();
        new \ReflectionProperty(User::class, 'id')->setValue($owner, 1);

        return $owner;
    }

    public function testACompactionDuringATurnRefreshesTheThreadAndTheTurn(): void
    {
        $conversation = new Conversation(Uuid::v7(), $this->owner(), 'Test', self::ollama());
        $current = new CurrentConversation();
        $current->set($conversation, '0193d1a0-0000-7000-8000-000000000001');

        $this->listener($current)(new ConversationCompacted($conversation->getId(), new Compaction(5, 3, '- résumé', 'Dernière réponse')));

        self::assertCount(1, $this->published);
        self::assertSame(TurboStream::action('live_render', '#conversation, #turn-0193d1a0-0000-7000-8000-000000000001', ''), $this->published[0]->getData());
        self::assertTrue($this->published[0]->isPrivate());
    }

    public function testNothingIsPublishedOutsideATurnOrForAnotherConversation(): void
    {
        $compaction = new Compaction(5, 3, '- résumé', null);
        $this->listener(new CurrentConversation())(new ConversationCompacted(Uuid::v7(), $compaction));

        $conversation = new Conversation(Uuid::v7(), $this->owner(), 'Test', self::ollama());
        $current = new CurrentConversation();
        $current->set($conversation, '0193d1a0-0000-7000-8000-000000000001');
        $this->listener($current)(new ConversationCompacted(Uuid::v7(), $compaction));

        self::assertSame([], $this->published);
    }
}
