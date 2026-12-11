<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Context\ConversationPreferences;
use App\Entity\Conversation;
use App\Entity\User;
use App\Tests\UsesConnectors;
use App\User\UserManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\AI\Agent\MessageStore\MessageStoreInterface;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * The search field of the conversations' panel, as the browser uses it: typing sets the
 * Live "query" model, the panel shows the conversations found, each opening on the bubble where the words are.
 */
final class ConversationListSearchTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use UsesConnectors;

    private KernelBrowser $client;
    private User $owner;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->owner = $this->user('panel@example.test');
        $this->client->loginUser($this->owner);
    }

    public function testTheFieldIsLabelledAndEscapeGoesBackToTheList(): void
    {
        $this->conversationOf($this->owner, 'Volcans', [Message::ofUser('Les volcans'), Message::ofAssistant('Ils crachent de la lave.')]);

        $crawler = $this->panel()->render()->crawler();

        $field = $crawler->filter('search input[type="search"]#conversation-search');
        self::assertCount(1, $field);
        self::assertSame('Search my conversations', $crawler->filter('label[for="conversation-search"]')->text());
        self::assertSame('debounce(300)|query', $field->attr('data-model'));
        // On <search>, not on the field: Live would skip the model's next renders after an action from its element.
        $search = $crawler->filter('search');
        self::assertSame('keydown.esc->live#action:prevent', $search->attr('data-action'), 'Not the page\'s Escape → Stop.');
        self::assertSame('clear', $search->attr('data-live-action-param'));
        self::assertNull($field->attr('data-action'));
        self::assertSame('', $crawler->filter('#conversation-search-status[role="status"]')->text(), 'Present and silent outside a search.');
        self::assertCount(1, $crawler->filter('#conversation-row-'.$this->firstConversationId()), 'The list.');
    }

    public function testTypingShowsTheConversationsFoundWithTheirExcerptEscaped(): void
    {
        $answer = Message::ofAssistant('Oui : 1 < 2 & la grenouille saute très haut.');
        $found = $this->conversationOf($this->owner, 'Mares', [Message::ofUser('Les grenouilles sautent-elles ?'), $answer]);
        $this->conversationOf($this->owner, 'Volcans', [Message::ofUser('Les volcans'), Message::ofAssistant('Ils crachent de la lave.')]);
        $this->conversationOf($this->user('other@example.test'), 'Grenouilles aussi', [Message::ofUser('grenouille'), Message::ofAssistant('grenouille')]);

        $panel = $this->panel()->set('query', 'grenouille');
        $html = (string) $panel->render();
        $crawler = $panel->render()->crawler();

        self::assertSame('1 conversation found.', $crawler->filter('#conversation-search-status')->text());
        $hit = $crawler->filter('nav[aria-label="Conversations found"] a.conversation-hit');
        self::assertCount(1, $hit, 'Only the account\'s own conversations, and only those holding the word.');
        self::assertSame('/conversations/'.$found->getId()->toRfc4122().'#message-'.$answer->getId()->toRfc4122(), $hit->attr('href'));
        self::assertSame('Mares', $hit->filter('.fw-semibold')->text());
        self::assertSame('grenouille', $hit->filter('.conversation-hit-excerpt mark')->text());
        self::assertStringContainsString('1 &lt; 2 &amp; la <mark>grenouille</mark>', $html, 'The excerpt is escaped text; only the marks are HTML.');
        self::assertCount(0, $crawler->filter('[id^="conversation-row-"]'), 'The list makes room for the results.');

        $none = $this->panel()->set('query', 'licorne')->render()->crawler();
        self::assertSame('No conversation found.', $none->filter('#conversation-search-status')->text());

        $cleared = $panel->call('clear')->render()->crawler();
        self::assertCount(2, $cleared->filter('[id^="conversation-row-"]'), 'Escape: back to the list.');
    }

    public function testTheLinkOpensTheConversationOnTheBubbleFound(): void
    {
        $answer = Message::ofAssistant('La grenouille saute.');
        $question = Message::ofUser('Et le crapaud ?');
        $conversation = $this->conversationOf($this->owner, 'Mares', [Message::ofUser('Que fait la grenouille ?'), $answer, $question, Message::ofAssistant('Il marche.')]);

        $href = $this->panel()->set('query', 'crapaud')->render()->crawler()->filter('a.conversation-hit')->attr('href');
        self::assertSame('/conversations/'.$conversation->getId()->toRfc4122().'#message-'.$question->getId()->toRfc4122(), $href, 'A question is a bubble to open on too.');

        $page = $this->client->request('GET', '/conversations/'.$conversation->getId()->toRfc4122());
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('#message-'.$question->getId()->toRfc4122().'.chat-user'));
        self::assertCount(1, $page->filter('#message-'.$answer->getId()->toRfc4122().'.chat-text'));
    }

    private function panel(): TestLiveComponent
    {
        return $this->createLiveComponent('ConversationList', [], $this->client);
    }

    private function firstConversationId(): string
    {
        $conversation = self::getContainer()->get(EntityManagerInterface::class)->getRepository(Conversation::class)->findOneBy(['owner' => $this->owner]);
        \assert($conversation instanceof Conversation);

        return $conversation->getId()->toRfc4122();
    }

    /**
     * @param list<MessageInterface> $messages
     */
    private function conversationOf(User $owner, string $title, array $messages): Conversation
    {
        $conversation = new Conversation(Uuid::v7(), $owner, $title, self::ollama());
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($conversation);
        $entityManager->flush();
        self::getContainer()->get(MessageStoreInterface::class)->save(
            ConversationPreferences::apply(MessageBag::forId($conversation->getId(), ...$messages), 'fr', 'Europe/Paris'),
        );

        return $conversation;
    }

    private function user(string $email): User
    {
        $user = new User();
        $user->setEmail($email);
        $user->setLocale('en');
        $users = self::getContainer()->get(UserManager::class);
        $users->changePassword($user, 'a-strong-password');
        $users->save($user);

        return $user;
    }
}
